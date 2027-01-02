<?php

namespace Tests\Feature;

use App\Models\Faculty;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\ScheduleGenerationLog;
use App\Models\ScheduleSession;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use App\Support\SchedulingInputLock;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\EnrollsMfa;
use Tests\TestCase;

/**
 * R-001 — PARTIAL or incomplete results must never be approved or published as
 * complete schedules.
 *
 * These tests exercise the real server-side transition routes
 * (PATCH /api/schedules/{id}/approve and /publish) and the real generation
 * route. Required meetings come from the section's own subject assignments:
 * one lecture when lecture_hours > 0 and one laboratory when lab_hours > 0.
 */
class SchedulePublicationCompletenessTest extends TestCase
{
    use EnrollsMfa;
    use RefreshDatabase;

    private User $admin;

    private Section $section;

    private Subject $subject;

    private Faculty $faculty;

    private Room $lectureRoom;

    private Room $labRoom;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'scheduling.ai_engine.url' => 'http://127.0.0.1:8001',
            'scheduling.ai_engine.token' => 'test-engine-token',
        ]);

        $this->admin = $this->enrollInMfa(User::create([
            'name' => 'Department Head',
            'email' => 'admin@r001.test',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]));

        $this->section = Section::create([
            'name' => 'BSIT R001',
            'year_level' => 1,
            'academic_year' => '2026-2027',
            'semester_name' => '1st Semester',
            'preferred_days' => [1, 2, 3, 4, 5],
            'preferred_start_time' => '07:00',
            'preferred_end_time' => '18:00',
            'student_count' => 30,
        ]);

        // Required meetings: lecture 2h and laboratory 1h.
        $this->subject = Subject::create([
            'code' => 'R001',
            'classification' => 'minor',
            'title' => 'R001 Subject',
            'year_level' => 1,
            'semester_name' => '1st Semester',
            'lecture_hours' => 2,
            'lab_hours' => 1,
            'lab_room_type' => 'laboratory',
            'is_active' => true,
        ]);

        $this->faculty = Faculty::create([
            'name' => 'Prof. R001',
            'faculty_type' => 'full_time',
            'max_teaching_load' => 24,
            'is_active' => true,
        ]);

        $this->faculty->subjects()->attach($this->subject->id);

        $this->lectureRoom = Room::create([
            'name' => 'R001-L',
            'type' => 'lecture',
            'capacity' => 40,
            'status' => 'available',
        ]);

        $this->labRoom = Room::create([
            'name' => 'R001-LAB',
            'type' => 'laboratory',
            'capacity' => 40,
            'status' => 'available',
        ]);

        $this->section->subjects()->attach($this->subject->id);
    }

    private function engineLecture(bool $scheduled = true, ?array $overrides = null): array
    {
        $base = [
            'subject_id' => $this->subject->id,
            'faculty_id' => $this->faculty->id,
            'room_id' => $this->lectureRoom->id,
            'session_type' => 'lecture',
            'day_of_week' => 1,
            'is_scheduled' => $scheduled,
        ];

        if ($scheduled) {
            $base += ['start_time' => '08:00', 'end_time' => '10:00'];
        } else {
            $base += ['reason' => 'No available lecture room.'];
        }

        return $overrides === null ? $base : array_replace($base, $overrides);
    }

    private function engineLab(bool $scheduled = true): array
    {
        $base = [
            'subject_id' => $this->subject->id,
            'faculty_id' => $this->faculty->id,
            'room_id' => $this->labRoom->id,
            'session_type' => 'laboratory',
            'day_of_week' => 1,
            'is_scheduled' => $scheduled,
        ];

        if ($scheduled) {
            $base += ['start_time' => '10:00', 'end_time' => '11:00'];
        } else {
            $base += ['reason' => 'No available laboratory room.'];
        }

        return $base;
    }

    private function fakeEngine(string $status, array $sessions): void
    {
        Http::fake([
            '127.0.0.1:8001/generate-schedule/*' => Http::response([
                'status' => $status,
                'message' => $status === 'OPTIMAL' ? null : 'Engine status '.$status.'.',
                'sessions' => $sessions,
            ], 200),
        ]);
    }

    private function generateFromEngine(string $status, array $sessions)
    {
        $this->fakeEngine($status, $sessions);

        return $this->actingAs($this->admin)
            ->postJson("/api/schedules/generate/{$this->section->id}");
    }

    private function addSession(
        Schedule $schedule,
        string $type,
        int $day,
        string $start,
        string $end,
        ?Subject $subject = null
    ): ScheduleSession {
        $subject = $subject ?? $this->subject;

        return ScheduleSession::create([
            'schedule_id' => $schedule->id,
            'subject_id' => $subject->id,
            'faculty_id' => $this->faculty->id,
            'room_id' => $type === 'laboratory' ? $this->labRoom->id : $this->lectureRoom->id,
            'session_type' => $type,
            'day_of_week' => $day,
            'start_time' => $start,
            'end_time' => $end,
        ]);
    }

    private function addCompleteMeetings(Schedule $schedule): void
    {
        $this->addSession($schedule, 'lecture', 1, '08:00:00', '10:00:00');
        $this->addSession($schedule, 'laboratory', 1, '10:00:00', '11:00:00');
    }

    private function approvedSchedule(bool $complete = true): Schedule
    {
        $schedule = Schedule::create([
            'section_id' => $this->section->id,
            'status' => 'approved',
        ]);

        if ($complete) {
            $this->addCompleteMeetings($schedule);
        } else {
            // Only the lecture is placed; the required laboratory is missing.
            $this->addSession($schedule, 'lecture', 1, '08:00:00', '10:00:00');
        }

        return $schedule;
    }

    // -----------------------------------------------------------------------
    // 1, 2, 15 — complete results stay publishable
    // -----------------------------------------------------------------------

    #[Test]
    public function complete_optimal_result_can_be_approved_and_published(): void
    {
        $generate = $this->generateFromEngine('OPTIMAL', [$this->engineLecture(), $this->engineLab()]);

        $generate->assertOk()->assertJsonPath('status', 'OPTIMAL');
        $scheduleId = $generate->json('schedule_id');

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$scheduleId}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$scheduleId}/publish")
            ->assertOk()
            ->assertJsonPath('status', 'published');

        $this->assertDatabaseHas('schedules', ['id' => $scheduleId, 'status' => 'published']);
    }

    #[Test]
    public function complete_feasible_result_can_be_approved_and_published(): void
    {
        $generate = $this->generateFromEngine('FEASIBLE', [$this->engineLecture(), $this->engineLab()]);

        $generate->assertOk()->assertJsonPath('status', 'FEASIBLE');
        $scheduleId = $generate->json('schedule_id');

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$scheduleId}/approve")
            ->assertOk();

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$scheduleId}/publish")
            ->assertOk()
            ->assertJsonPath('status', 'published');
    }

    #[Test]
    public function an_existing_complete_schedule_with_a_split_lecture_remains_publishable(): void
    {
        $schedule = Schedule::create([
            'section_id' => $this->section->id,
            'status' => 'approved',
        ]);

        // The editor splits a 2h lecture into two 1h meetings.
        $this->addSession($schedule, 'lecture', 1, '08:00:00', '09:00:00');
        $this->addSession($schedule, 'lecture', 1, '09:00:00', '10:00:00');
        $this->addSession($schedule, 'laboratory', 1, '10:00:00', '11:00:00');

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish")
            ->assertOk()
            ->assertJsonPath('status', 'published');
    }

    // -----------------------------------------------------------------------
    // 3, 4, 5 — PARTIAL results: draft yes, approval/publication no
    // -----------------------------------------------------------------------

    #[Test]
    public function partial_result_is_kept_as_a_draft_and_cannot_be_approved_or_published(): void
    {
        $generate = $this->generateFromEngine('PARTIAL', [$this->engineLecture(), $this->engineLab(false)]);

        $generate->assertOk()
            ->assertJsonPath('status', 'PARTIAL')
            ->assertJsonPath('is_partial', true);

        $scheduleId = $generate->json('schedule_id');

        $this->assertDatabaseHas('schedules', ['id' => $scheduleId, 'status' => 'draft']);
        $this->assertSame(1, ScheduleSession::where('schedule_id', $scheduleId)->count());

        $approve = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$scheduleId}/approve");

        $approve->assertStatus(422);
        $this->assertStringContainsString('incomplete', $approve->json('message'));
        $this->assertDatabaseHas('schedules', ['id' => $scheduleId, 'status' => 'draft']);

        $publish = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$scheduleId}/publish");

        $publish->assertStatus(422);
        $this->assertDatabaseHas('schedules', ['id' => $scheduleId, 'status' => 'draft']);
    }

    #[Test]
    public function partial_draft_preserves_scheduled_and_unscheduled_meetings_with_reasons(): void
    {
        $generate = $this->generateFromEngine('PARTIAL', [$this->engineLecture(), $this->engineLab(false)]);

        $generate->assertOk();

        $scheduleId = $generate->json('schedule_id');
        $unscheduled = $generate->json('unscheduled');

        $this->assertCount(1, $unscheduled);
        $this->assertSame('laboratory', $unscheduled[0]['session_type']);
        $this->assertSame('No available laboratory room.', $unscheduled[0]['reason']);

        $stored = ScheduleSession::where('schedule_id', $scheduleId)->firstOrFail();
        $this->assertSame('lecture', $stored->session_type);

        $log = ScheduleGenerationLog::where('section_id', $this->section->id)->latest('id')->firstOrFail();
        $this->assertSame('partial', $log->status);
        $this->assertCount(1, $log->unscheduled_sessions);
        $this->assertSame('laboratory', $log->unscheduled_sessions[0]['session_type']);
        $this->assertSame('No available laboratory room.', $log->unscheduled_sessions[0]['reason']);
    }

    // -----------------------------------------------------------------------
    // 6, 7 — incomplete OPTIMAL / FEASIBLE
    // -----------------------------------------------------------------------

    #[Test]
    public function incomplete_optimal_result_is_rejected_for_approval_and_publication(): void
    {
        $generate = $this->generateFromEngine('OPTIMAL', [$this->engineLecture()]);

        $generate->assertOk()->assertJsonPath('status', 'OPTIMAL');
        $scheduleId = $generate->json('schedule_id');

        $approve = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$scheduleId}/approve");

        $approve->assertStatus(422);
        $this->assertDatabaseHas('schedules', ['id' => $scheduleId, 'status' => 'draft']);

        // Even an already-approved copy must be refused at the publish gate.
        $approved = $this->approvedSchedule(false);

        $publish = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$approved->id}/publish");

        $publish->assertStatus(422);
        $this->assertStringContainsString('Missing required laboratory meeting', implode(' ', $publish->json('completeness.problems')));
        $this->assertDatabaseHas('schedules', ['id' => $approved->id, 'status' => 'approved']);
    }

    #[Test]
    public function incomplete_feasible_result_is_rejected_for_approval_and_publication(): void
    {
        $generate = $this->generateFromEngine('FEASIBLE', [$this->engineLecture()]);

        $generate->assertOk()->assertJsonPath('status', 'FEASIBLE');
        $scheduleId = $generate->json('schedule_id');

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$scheduleId}/approve")
            ->assertStatus(422);

        $this->assertDatabaseHas('schedules', ['id' => $scheduleId, 'status' => 'draft']);
    }

    // -----------------------------------------------------------------------
    // 8, 9, 10 — duplicate, missing, unexpected
    // -----------------------------------------------------------------------

    #[Test]
    public function duplicate_required_meeting_assignment_is_rejected_for_publication(): void
    {
        $schedule = $this->approvedSchedule(true);

        // A second full 2h lecture for the same required lecture meeting.
        $this->addSession($schedule, 'lecture', 2, '08:00:00', '10:00:00');

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish");

        $response->assertStatus(422);
        $this->assertStringContainsString('duplicated or over-scheduled', implode(' ', $response->json('completeness.problems')));
        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'approved']);
    }

    #[Test]
    public function missing_required_meeting_is_rejected_for_publication(): void
    {
        $schedule = $this->approvedSchedule(false);

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish");

        $response->assertStatus(422);
        $this->assertStringContainsString('Missing required laboratory meeting', implode(' ', $response->json('completeness.problems')));
        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'approved']);
    }

    #[Test]
    public function unexpected_assignment_is_rejected_for_publication(): void
    {
        $schedule = $this->approvedSchedule(true);

        $extraSubject = Subject::create([
            'code' => 'R001X',
            'classification' => 'minor',
            'title' => 'Unassigned Subject',
            'year_level' => 1,
            'semester_name' => '1st Semester',
            'lecture_hours' => 2,
            'lab_hours' => 0,
            'is_active' => true,
        ]);

        // Subject is never attached to the section.
        $this->addSession($schedule, 'lecture', 2, '08:00:00', '10:00:00', $extraSubject);

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish");

        $response->assertStatus(422);
        $this->assertStringContainsString('unexpected assignment', implode(' ', $response->json('completeness.problems')));
        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'approved']);
    }

    // -----------------------------------------------------------------------
    // 11, 12, 13 — UNKNOWN / INFEASIBLE / MODEL_INVALID
    // -----------------------------------------------------------------------

    #[Test]
    public function unknown_result_is_rejected_and_stays_distinct_from_infeasible(): void
    {
        $unknown = $this->generateFromEngine('UNKNOWN', []);

        $unknown->assertStatus(422)
            ->assertJsonPath('status', 'UNKNOWN')
            ->assertJsonPath('message', 'Engine status UNKNOWN.');
        $this->assertStringNotContainsString('INFEASIBLE', (string) $unknown->json('status'));
        $this->assertSame(0, Schedule::count());
    }

    #[Test]
    public function infeasible_result_is_rejected_without_persisting_a_schedule(): void
    {
        $response = $this->generateFromEngine('INFEASIBLE', [$this->engineLecture(false), $this->engineLab(false)]);

        $response->assertStatus(422)->assertJsonPath('status', 'INFEASIBLE');
        $this->assertSame(0, Schedule::count());
    }

    #[Test]
    public function model_invalid_result_is_rejected_without_persisting_a_schedule(): void
    {
        $response = $this->generateFromEngine('MODEL_INVALID', []);

        $response->assertStatus(422)
            ->assertJsonPath('status', 'MODEL_INVALID')
            ->assertJsonPath('message', 'Engine status MODEL_INVALID.');
        $this->assertSame(0, Schedule::count());
    }

    // -----------------------------------------------------------------------
    // 14, 16 — alternate routes and client tampering
    // -----------------------------------------------------------------------

    #[Test]
    public function alternate_approval_transition_rejects_an_incomplete_schedule(): void
    {
        $schedule = Schedule::create([
            'section_id' => $this->section->id,
            'status' => 'draft',
        ]);

        $this->addSession($schedule, 'lecture', 1, '08:00:00', '10:00:00');

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/approve")
            ->assertStatus(422);

        // Direct publish of a draft is refused even when the body claims a state.
        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish", [
                'status' => 'published',
                'is_complete' => true,
                'is_published' => true,
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'draft']);
    }

    #[Test]
    public function client_supplied_status_and_completeness_fields_do_not_bypass_validation(): void
    {
        $schedule = $this->approvedSchedule(false);

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish", [
                'status' => 'published',
                'is_published' => true,
                'is_complete' => true,
                'completion_percentage' => 100,
                'scheduled_count' => 2,
                'unscheduled_count' => 0,
            ]);

        $response->assertStatus(422);
        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'approved']);

        $draft = Schedule::create([
            'section_id' => $this->section->id,
            'status' => 'draft',
        ]);
        $this->addSession($draft, 'lecture', 1, '08:00:00', '10:00:00');

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$draft->id}/approve", [
                'status' => 'approved',
                'is_complete' => true,
                'approved_by' => $this->admin->id,
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('schedules', ['id' => $draft->id, 'status' => 'draft']);
    }

    // -----------------------------------------------------------------------
    // Publication risk from an edit made after approval, and fail-closed
    // -----------------------------------------------------------------------

    #[Test]
    public function an_approved_schedule_shortened_by_a_legacy_edit_is_rejected_at_publish(): void
    {
        $schedule = $this->approvedSchedule(true);
        $lecture = ScheduleSession::where('schedule_id', $schedule->id)
            ->where('session_type', 'lecture')
            ->firstOrFail();

        // Legacy single-session edit can still touch an approved schedule.
        $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$lecture->id}", ['end_time' => '09:00'])
            ->assertOk();

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish");

        $response->assertStatus(422);
        $this->assertStringContainsString('incomplete', implode(' ', $response->json('completeness.problems')));
        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'approved']);
    }

    #[Test]
    public function unverifiable_required_meeting_fails_closed(): void
    {
        $section = Section::create([
            'name' => 'BSIT R001-B',
            'year_level' => 1,
            'academic_year' => '2026-2027',
            'semester_name' => '1st Semester',
            'preferred_days' => [1, 2, 3, 4, 5],
            'preferred_start_time' => '07:00',
            'preferred_end_time' => '18:00',
            'student_count' => 30,
        ]);

        // Requires a laboratory meeting but declares no laboratory room type.
        $subject = Subject::create([
            'code' => 'R001L',
            'classification' => 'minor',
            'title' => 'R001 Lab Without Type',
            'year_level' => 1,
            'semester_name' => '1st Semester',
            'lecture_hours' => 0,
            'lab_hours' => 1,
            'lab_room_type' => null,
            'is_active' => true,
        ]);

        $section->subjects()->attach($subject->id);

        $schedule = Schedule::create([
            'section_id' => $section->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish");

        $response->assertStatus(422);
        $this->assertStringContainsString('cannot be verified', implode(' ', $response->json('completeness.problems')));
        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'approved']);
    }

    #[Test]
    public function malformed_assignment_is_rejected_for_publication(): void
    {
        $schedule = Schedule::create([
            'section_id' => $this->section->id,
            'status' => 'approved',
        ]);

        // day_of_week 8 is outside the valid 1..7 domain.
        $this->addSession($schedule, 'lecture', 8, '08:00:00', '10:00:00');
        $this->addSession($schedule, 'laboratory', 1, '10:00:00', '11:00:00');

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish");

        $response->assertStatus(422);
        $this->assertStringContainsString('invalid day or time values', implode(' ', $response->json('completeness.problems')));
        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'approved']);
    }

    #[Test]
    public function approved_schedule_cannot_be_changed_by_session_mutation_routes(): void
    {
        $schedule = $this->approvedSchedule(true);
        $lecture = ScheduleSession::where('schedule_id', $schedule->id)
            ->where('session_type', 'lecture')
            ->firstOrFail();

        // Bulk edit
        $this->actingAs($this->admin)
            ->putJson("/api/schedules/{$schedule->id}/sessions", [
                'sessions' => [['id' => $lecture->id, 'start_time' => '08:00', 'end_time' => '09:00']],
            ])
            ->assertStatus(422);

        // Delete
        $this->actingAs($this->admin)
            ->deleteJson("/api/schedules/{$schedule->id}/sessions", [
                'session_ids' => [$lecture->id],
            ])
            ->assertStatus(422);

        // Create
        $this->actingAs($this->admin)
            ->postJson("/api/schedules/{$schedule->id}/sessions", [
                'sessions' => [[
                    'subject_id' => $this->subject->id,
                    'session_type' => 'lecture',
                    'day_of_week' => 2,
                    'start_time' => '08:00',
                    'end_time' => '10:00',
                    'room_id' => $this->lectureRoom->id,
                    'faculty_id' => $this->faculty->id,
                ]],
            ])
            ->assertStatus(422);

        $this->assertDatabaseCount('schedule_sessions', 2);
        $this->assertDatabaseHas('schedule_sessions', ['id' => $lecture->id, 'end_time' => '10:00:00']);
    }

    // -----------------------------------------------------------------------
    // R-001 concurrency hardening — GLOBAL_KEY before termKey
    // -----------------------------------------------------------------------

    #[Test]
    public function approve_and_publish_acquire_global_then_term_lock_and_release_on_success_and_failure(): void
    {
        config(['scheduling.input_lock.wait' => 0]);

        $events = [];
        $store = new class($events) extends ArrayStore {
            /** @var list<string> */
            public array $events;

            public function __construct(array &$events)
            {
                parent::__construct();
                $this->events = &$events;
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                $events = &$this->events;

                return new class($this, $name, $seconds, $owner, $events) extends ArrayLock {
                    /** @var list<string> */
                    private array $events;

                    public function __construct($store, $name, $seconds, $owner, array &$events)
                    {
                        parent::__construct($store, $name, $seconds, $owner);
                        $this->events = &$events;
                    }

                    public function acquire()
                    {
                        $this->events[] = 'acquire:'.$this->name;

                        return parent::acquire();
                    }

                    public function release()
                    {
                        $this->events[] = 'release:'.$this->name;

                        return parent::release();
                    }
                };
            }
        };

        Cache::swap(new CacheRepository($store));

        $termKey = SchedulingInputLock::termKey($this->section->academic_year, $this->section->semester_name);

        // 1. Incomplete draft approval -> 422, both locks acquired in order and released in reverse.
        $incompleteDraft = Schedule::create(['section_id' => $this->section->id, 'status' => 'draft']);
        $this->addSession($incompleteDraft, 'lecture', 1, '08:00:00', '10:00:00');

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$incompleteDraft->id}/approve")
            ->assertStatus(422);

        $this->assertSame([
            'acquire:'.SchedulingInputLock::GLOBAL_KEY,
            'acquire:'.$termKey,
            'release:'.$termKey,
            'release:'.SchedulingInputLock::GLOBAL_KEY,
        ], $events);

        // 2. Complete draft approve -> 200, then publish -> 200.
        $events = [];
        $completeDraft = Schedule::create(['section_id' => $this->section->id, 'status' => 'draft']);
        $this->addCompleteMeetings($completeDraft);

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$completeDraft->id}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        $this->assertSame([
            'acquire:'.SchedulingInputLock::GLOBAL_KEY,
            'acquire:'.$termKey,
            'release:'.$termKey,
            'release:'.SchedulingInputLock::GLOBAL_KEY,
        ], $events);

        $events = [];
        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$completeDraft->id}/publish")
            ->assertOk()
            ->assertJsonPath('status', 'published');

        $this->assertSame([
            'acquire:'.SchedulingInputLock::GLOBAL_KEY,
            'acquire:'.$termKey,
            'release:'.$termKey,
            'release:'.SchedulingInputLock::GLOBAL_KEY,
        ], $events);

        // 3. Incomplete approved publish -> 422, both locks acquired in order and released in reverse.
        $events = [];
        $incompleteApproved = $this->approvedSchedule(false);

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$incompleteApproved->id}/publish")
            ->assertStatus(422);

        $this->assertSame([
            'acquire:'.SchedulingInputLock::GLOBAL_KEY,
            'acquire:'.$termKey,
            'release:'.$termKey,
            'release:'.SchedulingInputLock::GLOBAL_KEY,
        ], $events);
    }

    #[Test]
    public function approve_and_publish_are_blocked_when_global_lock_is_held_by_config_update(): void
    {
        config(['scheduling.input_lock.wait' => 0]);

        $draft = Schedule::create(['section_id' => $this->section->id, 'status' => 'draft']);
        $this->addCompleteMeetings($draft);

        $approved = $this->approvedSchedule(true);

        $globalLock = Cache::lock(SchedulingInputLock::GLOBAL_KEY, 30);
        $this->assertTrue($globalLock->get());

        try {
            $this->actingAs($this->admin)
                ->patchJson("/api/schedules/{$draft->id}/approve")
                ->assertStatus(409)
                ->assertJsonPath('status', 'locked')
                ->assertJsonPath('persisted', false);

            $this->actingAs($this->admin)
                ->patchJson("/api/schedules/{$approved->id}/publish")
                ->assertStatus(409)
                ->assertJsonPath('status', 'locked')
                ->assertJsonPath('persisted', false);
        } finally {
            $globalLock->release();
        }

        $this->assertDatabaseHas('schedules', ['id' => $draft->id, 'status' => 'draft']);
        $this->assertDatabaseHas('schedules', ['id' => $approved->id, 'status' => 'approved']);
    }

    #[Test]
    public function approve_and_publish_release_global_lock_when_term_lock_is_contended(): void
    {
        config(['scheduling.input_lock.wait' => 0]);

        $termKey = SchedulingInputLock::termKey($this->section->academic_year, $this->section->semester_name);
        $draft = Schedule::create(['section_id' => $this->section->id, 'status' => 'draft']);
        $this->addCompleteMeetings($draft);

        $termLock = Cache::lock($termKey, 30);
        $this->assertTrue($termLock->get());

        try {
            $this->actingAs($this->admin)
                ->patchJson("/api/schedules/{$draft->id}/approve")
                ->assertStatus(409)
                ->assertJsonPath('status', 'locked')
                ->assertJsonPath('persisted', false);

            // GLOBAL_KEY must have been released when termKey timed out.
            $probe = Cache::lock(SchedulingInputLock::GLOBAL_KEY, 5);
            $this->assertTrue($probe->get());
            $probe->release();
        } finally {
            $termLock->release();
        }

        $this->assertDatabaseHas('schedules', ['id' => $draft->id, 'status' => 'draft']);
    }

    #[Test]
    public function approve_and_publish_fail_closed_when_lock_backend_throws(): void
    {
        config(['scheduling.input_lock.wait' => 0]);

        $brokenStore = new class extends ArrayStore {
            public function lock($name, $seconds = 0, $owner = null)
            {
                throw new RuntimeException('Simulated cache lock outage');
            }
        };

        Cache::swap(new CacheRepository($brokenStore));

        $draft = Schedule::create(['section_id' => $this->section->id, 'status' => 'draft']);
        $this->addCompleteMeetings($draft);

        $approved = $this->approvedSchedule(true);

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$draft->id}/approve")
            ->assertStatus(503)
            ->assertJsonPath('status', 'lock_unavailable')
            ->assertJsonPath('persisted', false);

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$approved->id}/publish")
            ->assertStatus(503)
            ->assertJsonPath('status', 'lock_unavailable')
            ->assertJsonPath('persisted', false);

        $this->assertDatabaseHas('schedules', ['id' => $draft->id, 'status' => 'draft']);
        $this->assertDatabaseHas('schedules', ['id' => $approved->id, 'status' => 'approved']);
    }

    #[Test]
    public function unauthenticated_and_non_admin_users_cannot_approve_or_publish_complete_schedules(): void
    {
        $draft = Schedule::create(['section_id' => $this->section->id, 'status' => 'draft']);
        $this->addCompleteMeetings($draft);

        $approved = $this->approvedSchedule(true);

        $this->patchJson("/api/schedules/{$draft->id}/approve")
            ->assertStatus(401);

        $this->patchJson("/api/schedules/{$approved->id}/publish")
            ->assertStatus(401);

        $nonAdmin = User::create([
            'name' => 'Non Admin User',
            'email' => 'nonadmin@r001.test',
            'password' => bcrypt('password'),
            'role' => 'faculty',
        ]);

        $this->actingAs($nonAdmin)
            ->patchJson("/api/schedules/{$draft->id}/approve")
            ->assertStatus(403);

        $this->actingAs($nonAdmin)
            ->patchJson("/api/schedules/{$approved->id}/publish")
            ->assertStatus(403);

        $this->assertDatabaseHas('schedules', ['id' => $draft->id, 'status' => 'draft']);
        $this->assertDatabaseHas('schedules', ['id' => $approved->id, 'status' => 'approved']);
    }
}
