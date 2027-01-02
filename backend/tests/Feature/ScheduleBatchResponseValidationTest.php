<?php

namespace Tests\Feature;

use App\Models\Faculty;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\ScheduleSession;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\EnrollsMfa;
use Tests\TestCase;

/**
 * D-05: HTTP-boundary Feature tests verifying that invalid generated wall-clock
 * times in batch responses take the controlled HTTP 502 upstream-failure path
 * without reaching persistence (preventing uncontrolled HTTP 500 errors), and
 * that conflict messages returned by both batch and single-section generation
 * include the separating space before `in section`.
 */
class ScheduleBatchResponseValidationTest extends TestCase
{
    use EnrollsMfa;
    use RefreshDatabase;

    private User $admin;
    private Subject $subject;
    private Faculty $faculty;
    private Room $room;
    private Section $section;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'scheduling.ai_engine.url' => 'http://127.0.0.1:8001',
            'scheduling.ai_engine.token' => 'test-ai-engine-bearer-placeholder',
        ]);

        $this->admin = $this->enrollInMfa(User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]));

        $this->subject = Subject::create([
            'code' => 'IT101',
            'classification' => 'minor',
            'title' => 'Introduction to Computing',
            'year_level' => 1,
            'semester_name' => '1st Semester',
            'lecture_hours' => 2,
            'lab_hours' => 0,
        ]);

        $this->faculty = Faculty::create([
            'name' => 'Prof. Alpha',
            'faculty_type' => 'full_time',
            'max_teaching_load' => 24,
            'is_active' => true,
        ]);

        $this->room = Room::create([
            'name' => 'R-A',
            'type' => 'lecture',
            'capacity' => 40,
            'status' => 'available',
        ]);

        $this->section = $this->makeSection('BSIT-1A');
    }

    private function makeSection(string $name): Section
    {
        $section = Section::create([
            'name' => $name,
            'year_level' => 1,
            'academic_year' => '2026-2027',
            'semester_name' => '1st Semester',
            'preferred_days' => [1, 2, 3, 4, 5],
            'preferred_start_time' => '07:00',
            'preferred_end_time' => '18:00',
            'student_count' => 30,
        ]);

        $section->subjects()->attach($this->subject->id);

        return $section;
    }

    /**
     * @param  array<string, mixed>  $sessionOverrides
     * @param  list<string>  $unsetKeys
     * @return array<string, mixed>
     */
    private function batchBody(int $sectionId, array $sessionOverrides = [], array $unsetKeys = []): array
    {
        $session = array_merge([
            'subject_id' => $this->subject->id,
            'faculty_id' => $this->faculty->id,
            'room_id' => $this->room->id,
            'session_type' => 'lecture',
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
        ], $sessionOverrides);

        foreach ($unsetKeys as $key) {
            unset($session[$key]);
        }

        return [
            'ok' => true,
            'term' => [
                'academic_year' => '2026-2027',
                'semester_name' => '1st Semester',
            ],
            'sections' => [
                ['section_id' => $sectionId, 'status' => 'generated'],
            ],
            'generated' => [
                [
                    'section_id' => $sectionId,
                    'sessions' => [$session],
                ],
            ],
            'preserved' => [],
            'order' => [$sectionId],
            'validation' => ['passed' => true],
            'diagnostics' => [],
            'fairness_note' => null,
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function invalidBatchSessionTimes(): array
    {
        return [
            'invalid start_time 25:99' => [['start_time' => '25:99'], []],
            'invalid end_time 25:99' => [['end_time' => '25:99'], []],
            'invalid hour 24:00' => [['start_time' => '24:00'], []],
            'invalid minute 12:60' => [['end_time' => '12:60'], []],
            'malformed single-digit hour' => [['start_time' => '8:00'], []],
            'malformed trailing newline' => [['start_time' => "08:00\n"], []],
            'null start_time' => [['start_time' => null], []],
            'non-string end_time' => [['end_time' => 1000], []],
            'missing start_time key' => [[], ['start_time']],
            'missing end_time key' => [[], ['end_time']],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  list<string>  $unsetKeys
     */
    #[Test]
    #[DataProvider('invalidBatchSessionTimes')]
    public function invalid_wall_clock_time_in_batch_response_returns_controlled_502_and_persists_nothing(
        array $overrides,
        array $unsetKeys,
    ): void {
        Log::spy();

        Http::fake([
            '127.0.0.1:8001/generate-schedule-batch' => Http::response(
                $this->batchBody($this->section->id, $overrides, $unsetKeys),
                200,
            ),
        ]);

        $response = $this->actingAs($this->admin)->postJson('/api/schedules/generate-batch', [
            'academic_year' => '2026-2027',
            'semester_name' => '1st Semester',
        ]);

        $response->assertStatus(502)
            ->assertExactJson([
                'error' => 'AI engine request failed',
                'details' => 'The AI engine could not complete the request.',
                'persisted' => false,
            ]);

        $this->assertSame(0, Schedule::count());
        $this->assertSame(0, ScheduleSession::count());

        Log::shouldHaveReceived('warning')
            ->once()
            ->with('AI engine batch response validation failed.', [
                'failure_type' => 'invalid_response',
                'status_code' => 200,
            ]);
        Log::shouldNotHaveReceived('error');
    }

    #[Test]
    public function valid_boundary_wall_clock_times_in_batch_response_are_accepted_and_persisted(): void
    {
        $body = $this->batchBody($this->section->id, [
            'start_time' => '00:00',
            'end_time' => '08:00',
        ]);
        $body['generated'][0]['sessions'][] = [
            'subject_id' => $this->subject->id,
            'faculty_id' => $this->faculty->id,
            'room_id' => $this->room->id,
            'session_type' => 'lecture',
            'day_of_week' => 2,
            'start_time' => '12:30',
            'end_time' => '23:59',
        ];

        Http::fake([
            '127.0.0.1:8001/generate-schedule-batch' => Http::response($body, 200),
        ]);

        $this->actingAs($this->admin)
            ->postJson('/api/schedules/generate-batch', [
                'academic_year' => '2026-2027',
                'semester_name' => '1st Semester',
            ])
            ->assertStatus(201)
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('persisted', true);

        $this->assertSame(1, Schedule::count());
        $this->assertSame(2, ScheduleSession::count());
    }

    #[Test]
    public function batch_conflict_messages_include_space_before_in_section_for_faculty_and_room(): void
    {
        // Existing sibling draft in BSIT-1A holds both Prof. Alpha and room R-A at 08:00–10:00.
        $siblingDraft = Schedule::create([
            'section_id' => $this->section->id,
            'status' => 'draft',
        ]);
        ScheduleSession::create([
            'schedule_id' => $siblingDraft->id,
            'subject_id' => $this->subject->id,
            'faculty_id' => $this->faculty->id,
            'room_id' => $this->room->id,
            'session_type' => 'lecture',
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
        ]);

        $targetSection = $this->makeSection('BSIT-1B');

        Http::fake([
            '127.0.0.1:8001/generate-schedule-batch' => Http::response(
                $this->batchBody($targetSection->id, [
                    'start_time' => '09:00',
                    'end_time' => '11:00',
                ]),
                200,
            ),
        ]);

        $response = $this->actingAs($this->admin)->postJson('/api/schedules/generate-batch', [
            'academic_year' => '2026-2027',
            'semester_name' => '1st Semester',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('persisted', false)
            ->assertJsonPath('conflicts', [
                "Faculty is already teaching day 1 8:00 AM–10:00 AM in section BSIT-1A (schedule #{$siblingDraft->id}).",
                "Room 'R-A' is already booked day 1 8:00 AM–10:00 AM in section BSIT-1A (schedule #{$siblingDraft->id}).",
            ]);

        $this->assertSame(0, Schedule::where('section_id', $targetSection->id)->count());
    }

    #[Test]
    public function single_section_conflict_messages_include_space_before_in_section_for_faculty_and_room(): void
    {
        $siblingDraft = Schedule::create([
            'section_id' => $this->section->id,
            'status' => 'draft',
        ]);
        ScheduleSession::create([
            'schedule_id' => $siblingDraft->id,
            'subject_id' => $this->subject->id,
            'faculty_id' => $this->faculty->id,
            'room_id' => $this->room->id,
            'session_type' => 'lecture',
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
        ]);

        $targetSection = $this->makeSection('BSIT-1B');

        Http::fake([
            '127.0.0.1:8001/generate-schedule/*' => Http::response([
                'status' => 'OPTIMAL',
                'message' => null,
                'sessions' => [
                    [
                        'subject_id' => $this->subject->id,
                        'faculty_id' => $this->faculty->id,
                        'room_id' => $this->room->id,
                        'session_type' => 'lecture',
                        'day_of_week' => 1,
                        'start_time' => '09:00',
                        'end_time' => '11:00',
                        'is_scheduled' => true,
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->admin)
            ->postJson("/api/schedules/generate/{$targetSection->id}");

        $response->assertStatus(422)
            ->assertJsonPath('conflicts', [
                "Faculty is already teaching day 1 8:00 AM–10:00 AM in section BSIT-1A (schedule #{$siblingDraft->id}).",
                "Room 'R-A' is already booked day 1 8:00 AM–10:00 AM in section BSIT-1A (schedule #{$siblingDraft->id}).",
            ]);

        $this->assertSame(0, Schedule::where('section_id', $targetSection->id)->count());
    }
}
