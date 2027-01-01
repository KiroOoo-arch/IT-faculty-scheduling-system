<?php

namespace Tests\Feature;

use App\Models\Faculty;
use App\Models\FacultyAvailability;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\ScheduleSession;
use App\Models\Section;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\EnrollsMfa;
use Tests\TestCase;

/**
 * The admin session editor can only show a useful reason if the API actually
 * returns one, and it must not silently render an empty page when a token has
 * expired. These tests pin that contract:
 *  - a rejected edit returns HTTP 422 with the specific reasons in `conflicts`
 *  - a missing/invalid token returns HTTP 401 (normal unauthenticated behavior)
 */
class ScheduleSessionConflictTest extends TestCase
{
    use EnrollsMfa;
    use RefreshDatabase;

    private User $admin;
    private Faculty $faculty;
    private ScheduleSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->enrollInMfa(User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]));

        $room = Room::create([
            'name' => 'R101',
            'type' => 'lecture',
            'capacity' => 40,
            'status' => 'available',
        ]);

        $subject = Subject::create([
            'code' => 'PROG1',
            'classification' => 'minor',
            'title' => 'Programming 1',
            'year_level' => 1,
            'semester_name' => '1st Semester',
            'lecture_hours' => 2,
            'lab_hours' => 0,
            'is_active' => true,
        ]);

        $this->faculty = Faculty::create([
            'name' => 'Prof. Availability',
            'employee_no' => 'EMP-001',
            'faculty_type' => 'full_time',
            'max_teaching_load' => 24,
            'is_active' => true,
        ]);

        // Declared availability: 07:00-17:00, Monday-Friday.
        foreach ([1, 2, 3, 4, 5] as $day) {
            FacultyAvailability::create([
                'faculty_id' => $this->faculty->id,
                'day_of_week' => $day,
                'start_time' => '07:00:00',
                'end_time' => '17:00:00',
            ]);
        }

        $section = Section::create([
            'name' => 'BSIT 1A',
            'year_level' => 1,
            'academic_year' => '2026-2027',
            'semester_name' => '1st Semester',
            'preferred_days' => [1, 2, 3],
            'preferred_start_time' => '07:00:00',
            'preferred_end_time' => '21:00:00',
            'student_count' => 30,
        ]);

        $schedule = Schedule::create(['section_id' => $section->id, 'status' => 'draft']);

        $this->session = ScheduleSession::create([
            'schedule_id' => $schedule->id,
            'subject_id' => $subject->id,
            'faculty_id' => $this->faculty->id,
            'room_id' => $room->id,
            'session_type' => 'lecture',
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);
    }

    #[Test]
    public function request_without_a_token_is_rejected_with_401(): void
    {
        $this->getJson('/api/schedules')->assertStatus(401);
    }

    #[Test]
    public function request_with_an_invalid_token_is_rejected_with_401_json(): void
    {
        $this->withHeaders([
            'Authorization' => 'Bearer not-a-real-token',
            'Accept' => 'application/json',
        ])->getJson('/api/schedules')->assertStatus(401);
    }

    #[Test]
    public function in_window_session_edit_is_accepted(): void
    {
        $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'day_of_week' => 1,
                'start_time' => '09:00',
                'end_time' => '11:00',
            ])
            ->assertOk();
    }

    #[Test]
    public function out_of_window_edit_returns_specific_conflict_reasons(): void
    {
        $response = $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'day_of_week' => 1,
                'start_time' => '18:00',
                'end_time' => '20:00',
            ]);

        $response->assertStatus(422);
        $response->assertJsonStructure(['message', 'conflicts']);

        $conflicts = $response->json('conflicts');
        $this->assertIsArray($conflicts);
        $this->assertNotEmpty($conflicts);

        // The detail must name the faculty and the rejected hours, not just say
        // "conflict" — this is exactly what the admin needs to read. Hours are
        // written on a 12-hour clock, because this string is shown verbatim in
        // the admin UI (and must not carry the stored `:00` seconds).
        $joined = implode(' ', $conflicts);
        $this->assertStringContainsString('Prof. Availability', $joined);
        $this->assertStringContainsString('6:00 PM', $joined);
        $this->assertStringContainsString('8:00 PM', $joined);
        $this->assertStringNotContainsString('18:00', $joined);
        $this->assertStringNotContainsString(':00:00', $joined);
    }

    #[Test]
    public function edit_onto_the_midday_break_returns_422(): void
    {
        $response = $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'day_of_week' => 1,
                'start_time' => '12:00',
                'end_time' => '14:00',
            ]);

        $response->assertStatus(422);

        // The reason must name the break, so the admin knows what to move it off.
        $conflicts = $response->json('conflicts');
        $this->assertIsArray($conflicts);
        $this->assertStringContainsString('break', strtolower(implode(' ', $conflicts)));

        // A rejected edit must leave the session untouched.
        $this->session->refresh();
        $this->assertSame('09:00:00', $this->session->start_time);
        $this->assertSame('11:00:00', $this->session->end_time);
    }

    private function expectedStoredTime(string $hhmm): string
    {
        return \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'sqlite'
            ? $hhmm
            : $hhmm.':00';
    }

    #[Test]
    public function edit_onto_the_break_is_allowed_when_the_break_is_disabled(): void
    {
        Setting::put(Setting::LUNCH_ENABLED_KEY, 'false');

        $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'day_of_week' => 1,
                'start_time' => '12:00',
                'end_time' => '14:00',
            ])
            ->assertOk();

        $this->session->refresh();
        $this->assertSame($this->expectedStoredTime('12:00'), $this->session->start_time);
    }

    #[Test]
    public function the_configured_break_interval_is_enforced_rather_than_a_hard_coded_one(): void
    {
        // Move the break to the afternoon. Every assertion in the two tests
        // above would also pass against a controller that hard-coded
        // 12:00-1:00 PM, so the configured interval needs its own proof: only
        // this test fails if `lunch_start`/`lunch_end` are never read.
        Setting::put(Setting::LUNCH_START_KEY, '14:00');
        Setting::put(Setting::LUNCH_END_KEY, '15:00');

        $response = $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'day_of_week' => 1,
                'start_time' => '14:00',
                'end_time' => '16:00',
            ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('2:00 PM', implode(' ', $response->json('conflicts')));

        // And the old midday window is no longer special, so this edit — the
        // one the enabled-break test above rejects — now goes through.
        $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'day_of_week' => 1,
                'start_time' => '12:00',
                'end_time' => '14:00',
            ])
            ->assertOk();

        $this->session->refresh();
        $this->assertSame($this->expectedStoredTime('12:00'), $this->session->start_time);
    }

    #[Test]
    public function a_session_spanning_the_whole_break_is_rejected(): void
    {
        // The break sitting wholly inside the proposed session is a different
        // shape of overlap from starting on the break, and must be caught too.
        $response = $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'day_of_week' => 1,
                'start_time' => '11:00',
                'end_time' => '14:00',
            ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('break', strtolower(implode(' ', $response->json('conflicts'))));

        $this->session->refresh();
        $this->assertSame('09:00:00', $this->session->start_time);
    }

    #[Test]
    public function a_session_ending_exactly_when_the_break_starts_is_allowed(): void
    {
        // 11:00-12:00 abuts the 12:00-1:00 PM break without overlapping it, so
        // widening the rule to treat touching the break as a conflict would be
        // a regression, not a fix.
        $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'day_of_week' => 1,
                'start_time' => '11:00',
                'end_time' => '12:00',
            ])
            ->assertOk();

        $this->session->refresh();
        $this->assertSame($this->expectedStoredTime('12:00'), $this->session->end_time);
    }

    #[Test]
    public function moving_a_session_into_a_room_too_small_for_the_section_is_rejected(): void
    {
        // The solver only ever places a session in a room that seats the whole
        // section (scheduler.py: capacity >= student_count). This section has
        // 30 students, so a 20-seat room must be refused by the manual path too —
        // otherwise an admin could hand-build a timetable the generator itself
        // would never produce.
        $small = Room::create([
            'name' => 'R-SMALL',
            'type' => 'lecture',
            'capacity' => 20,
            'status' => 'available',
        ]);

        $response = $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'room_id' => $small->id,
            ]);

        $response->assertStatus(422);

        // The reason must name the room and both numbers, so the admin can tell
        // "too small" apart from "wrong type".
        $conflicts = implode(' ', $response->json('conflicts'));
        $this->assertStringContainsString('R-SMALL', $conflicts);
        $this->assertStringContainsString('20', $conflicts);
        $this->assertStringContainsString('30', $conflicts);

        // A rejected edit must leave the session where it was.
        $this->session->refresh();
        $this->assertNotSame($small->id, $this->session->room_id);
    }

    #[Test]
    public function a_room_that_exactly_seats_the_section_is_accepted(): void
    {
        // The boundary is >=, matching the solver. A room with exactly the
        // section's headcount is eligible; an off-by-one here would reject rooms
        // the generator happily uses.
        $exact = Room::create([
            'name' => 'R-EXACT',
            'type' => 'lecture',
            'capacity' => 30,
            'status' => 'available',
        ]);

        $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'room_id' => $exact->id,
            ])
            ->assertOk();

        $this->session->refresh();
        $this->assertSame($exact->id, $this->session->room_id);
    }

    #[Test]
    public function rejected_edit_does_not_change_the_session(): void
    {
        $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'day_of_week' => 1,
                'start_time' => '18:00',
                'end_time' => '20:00',
            ])
            ->assertStatus(422);

        $this->session->refresh();
        $this->assertSame('09:00:00', $this->session->start_time);
        $this->assertSame('11:00:00', $this->session->end_time);
    }

    // -----------------------------------------------------------------------
    // Conflicts with OTHER sections' draft/approved/published schedules
    //
    // The manual editor used to compare only against approved/published
    // schedules, so it could hand-place a session onto a slot a sibling section
    // had already claimed in its DRAFT — the very clash generation refuses to
    // create. These tests pin the draft-aware, same-term rule. Term scoping is
    // asserted too, so a timetable for another academic year or semester is not
    // mistaken for a clash.
    // -----------------------------------------------------------------------

    private function makeRoom(string $name): Room
    {
        return Room::create([
            'name' => $name,
            'type' => 'lecture',
            'capacity' => 40,
            'status' => 'available',
        ]);
    }

    private function makeFaculty(string $name): Faculty
    {
        return Faculty::create([
            'name' => $name,
            'faculty_type' => 'full_time',
            'max_teaching_load' => 24,
            'is_active' => true,
        ]);
    }

    /**
     * Another section with one session, so a clash can be constructed in its
     * own term. The editing section is Year 1 / 2026-2027 / 1st Semester.
     */
    private function makeSiblingSession(
        string $status,
        Faculty $faculty,
        Room $room,
        int $day,
        string $start,
        string $end,
        string $academicYear = '2026-2027',
        string $semester = '1st Semester'
    ): Schedule {
        static $count = 0;
        $count++;

        $section = Section::create([
            'name' => "Sibling {$count}",
            'year_level' => 1,
            'academic_year' => $academicYear,
            'semester_name' => $semester,
            'preferred_days' => [1, 2, 3, 4, 5],
            'preferred_start_time' => '07:00',
            'preferred_end_time' => '18:00',
            'student_count' => 30,
        ]);

        $schedule = Schedule::create(['section_id' => $section->id, 'status' => $status]);

        ScheduleSession::create([
            'schedule_id' => $schedule->id,
            'subject_id' => $this->session->subject_id,
            'faculty_id' => $faculty->id,
            'room_id' => $room->id,
            'session_type' => 'lecture',
            'day_of_week' => $day,
            'start_time' => $start,
            'end_time' => $end,
        ]);

        return $schedule;
    }

    #[Test]
    public function editing_a_session_into_another_sections_draft_slot_is_rejected(): void
    {
        // A sibling section in the SAME term already holds this faculty member
        // 1:00-3:00 PM in its draft (its own room, so only the faculty overlaps).
        $this->makeSiblingSession('draft', $this->faculty, $this->makeRoom('SIB-R1'), 1, '13:00:00', '15:00:00');

        $response = $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'day_of_week' => 1,
                'start_time' => '13:00',
                'end_time' => '15:00',
            ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('Faculty', implode(' ', $response->json('conflicts')));

        // The edit was refused, so the session stays where it was.
        $this->session->refresh();
        $this->assertSame('09:00:00', $this->session->start_time);
        $this->assertSame('11:00:00', $this->session->end_time);
    }

    #[Test]
    public function conflicts_with_approved_and_published_sessions_are_still_rejected(): void
    {
        $otherFaculty = $this->makeFaculty('Prof. Other');

        // Approved: shares this room with a different faculty -> room clash.
        $this->makeSiblingSession('approved', $otherFaculty, $this->session->room, 2, '13:00:00', '15:00:00');
        // Published: shares this faculty in another room -> faculty clash.
        $this->makeSiblingSession('published', $this->faculty, $this->makeRoom('SIB-R2'), 2, '13:00:00', '15:00:00');

        $response = $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'day_of_week' => 2,
                'start_time' => '13:00',
                'end_time' => '15:00',
            ]);

        $response->assertStatus(422);
        $conflicts = implode(' ', $response->json('conflicts'));
        $this->assertStringContainsString('Room', $conflicts);
        $this->assertStringContainsString('Faculty', $conflicts);
    }

    #[Test]
    public function a_non_overlapping_edit_beside_a_draft_succeeds(): void
    {
        // Same faculty, but the draft holds Monday; Tuesday is genuinely free.
        $this->makeSiblingSession('draft', $this->faculty, $this->makeRoom('SIB-R3'), 1, '13:00:00', '15:00:00');

        $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'day_of_week' => 2,
                'start_time' => '09:00',
                'end_time' => '11:00',
            ])
            ->assertOk();

        $this->session->refresh();
        $this->assertSame(2, $this->session->day_of_week);
        $this->assertSame($this->expectedStoredTime('09:00'), $this->session->start_time);
    }

    #[Test]
    public function a_schedule_from_another_term_does_not_cause_a_false_conflict(): void
    {
        // Same faculty/room/slot, but a different academic year...
        $this->makeSiblingSession(
            'draft', $this->faculty, $this->session->room, 1, '13:00:00', '15:00:00',
            academicYear: '2025-2026'
        );
        // ...and the same year but a different semester.
        $this->makeSiblingSession(
            'draft', $this->faculty, $this->makeRoom('SIB-R4'), 1, '13:00:00', '15:00:00',
            semester: '2nd Semester'
        );

        $this->actingAs($this->admin)
            ->putJson("/api/schedules/sessions/{$this->session->id}", [
                'day_of_week' => 1,
                'start_time' => '13:00',
                'end_time' => '15:00',
            ])
            ->assertOk();

        $this->session->refresh();
        $this->assertSame($this->expectedStoredTime('13:00'), $this->session->start_time);
    }
}
