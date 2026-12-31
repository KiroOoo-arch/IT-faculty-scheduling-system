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
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\EnrollsMfa;
use Tests\TestCase;

/**
 * The Faculty Teaching Load report and the publish-time load guard read the
 * same quantity — a faculty member's weekly teaching hours in a term — so they
 * are pinned together here.
 *
 * Two defects motivated these tests: the report merged intervals with
 * `$merged[array_pop($merged)][1]`, which indexes an array by an array and
 * throws a TypeError as soon as one faculty has two sessions on the same
 * weekday, and the publish guard referenced `Faculty` without importing it,
 * which surfaced as "Class App\Http\Controllers\Faculty not found". Both bugs
 * only appear once real sessions exist, so the fixtures always include them.
 */
class FacultyWorkloadReportTest extends TestCase
{
    use EnrollsMfa;
    use RefreshDatabase;

    private User $admin;

    private Faculty $faculty;

    private Room $room;

    private Subject $subject;

    private Section $section;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->enrollInMfa(User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]));

        $this->faculty = Faculty::create([
            'name' => 'Prof. Load',
            'employee_no' => 'EMP-500',
            'faculty_type' => 'full_time',
            'max_teaching_load' => 24,
            'is_active' => true,
        ]);

        $this->room = Room::create([
            'name' => 'R301',
            'type' => 'lecture',
            'capacity' => 40,
            'status' => 'available',
        ]);

        $this->subject = Subject::create([
            'code' => 'NET1',
            'title' => 'Networking 1',
            'year_level' => 1,
            'classification' => 'minor',
            'semester_name' => '1st Semester',
            'lecture_hours' => 2,
            'lab_hours' => 0,
            'is_active' => true,
        ]);

        $this->section = $this->makeSection('BSIT 1A');

        // The report lists the subject codes a faculty member is qualified for.
        $this->faculty->subjects()->attach($this->subject->id);
    }

    private function makeSubject(string $code, int $lectureHours = 2): Subject
    {
        return Subject::create([
            'code' => $code,
            'title' => "Subject {$code}",
            'year_level' => 1,
            'classification' => 'minor',
            'semester_name' => '1st Semester',
            'lecture_hours' => $lectureHours,
            'lab_hours' => 0,
            'is_active' => true,
        ]);
    }

    private function makeSection(
        string $name,
        string $academicYear = '2026-2027',
        string $semesterName = '1st Semester',
        int $yearLevel = 1,
        ?array $subjects = null,
    ): Section {
        $section = Section::create([
            'name' => $name,
            'year_level' => $yearLevel,
            'academic_year' => $academicYear,
            'semester_name' => $semesterName,
            'preferred_days' => [1, 2, 3, 4, 5],
            'preferred_start_time' => '07:00:00',
            'preferred_end_time' => '21:00:00',
            'student_count' => 30,
        ]);

        $attachSubjects = $subjects ?? [$this->subject];
        if ($attachSubjects !== []) {
            $section->subjects()->sync(array_map(fn (Subject $s) => $s->id, $attachSubjects));
        }

        return $section;
    }

    /**
     * A schedule at the given status, optionally with one Monday 09:00–11:00
     * meeting.
     */
    private function makeSchedule(string $status, ?Section $section = null, bool $withSession = true): Schedule
    {
        $schedule = Schedule::create([
            'section_id' => ($section ?? $this->section)->id,
            'status' => $status,
        ]);

        if ($withSession) {
            $this->makeSession($schedule, 1, '09:00:00', '11:00:00');
        }

        return $schedule;
    }

    private function makeSession(
        Schedule $schedule,
        int $day,
        string $start,
        string $end,
        ?Faculty $faculty = null,
        ?Room $room = null,
        ?Subject $subject = null,
    ): ScheduleSession {
        return ScheduleSession::create([
            'schedule_id' => $schedule->id,
            'subject_id' => ($subject ?? $this->subject)->id,
            'faculty_id' => ($faculty ?? $this->faculty)->id,
            'room_id' => ($room ?? $this->room)->id,
            'session_type' => 'lecture',
            'day_of_week' => $day,
            'start_time' => $start,
            'end_time' => $end,
        ]);
    }

    /** Build the faculty-workload URI using genuine query-string parameters. */
    private function workloadUri(?string $academicYear = null, ?string $semesterName = null): string
    {
        $query = array_filter([
            'academic_year' => $academicYear,
            'semester_name' => $semesterName,
        ], fn ($value) => $value !== null);

        return $query === []
            ? '/api/reports/faculty-workload'
            : '/api/reports/faculty-workload?'.http_build_query($query);
    }

    /** All report rows returned for a faculty member across represented terms. */
    private function reportRowsFor(Faculty $faculty, ?string $academicYear = null, ?string $semesterName = null): array
    {
        $response = $this->actingAs($this->admin)->getJson($this->workloadUri($academicYear, $semesterName));
        $response->assertOk();

        return collect($response->json())
            ->where('faculty_id', $faculty->id)
            ->values()
            ->all();
    }

    /** The single report row for a faculty member, or null when they are absent. */
    private function reportRowFor(Faculty $faculty, ?string $academicYear = null, ?string $semesterName = null): ?array
    {
        $rows = $this->reportRowsFor($faculty, $academicYear, $semesterName);

        return $rows[0] ?? null;
    }

    #[Test]
    public function faculty_workload_reports_published_hours_maximum_load_and_utilization(): void
    {
        $this->makeSchedule('published');

        $row = $this->reportRowFor($this->faculty);

        $this->assertNotNull($row, 'The report must include a faculty member with published work.');
        $this->assertSame('Prof. Load', $row['name']);
        $this->assertSame('full_time', $row['faculty_type']);

        // A two-hour Monday meeting is two hours per week, not 120 or 7200.
        $this->assertEqualsWithDelta(2.0, $row['assigned_hours'], 0.05);
        $this->assertSame(24, $row['max_teaching_load']);
        $this->assertEqualsWithDelta(8.3, $row['utilization_percent'], 0.05);
        $this->assertContains('NET1', $row['subjects']);
    }

    #[Test]
    public function faculty_workload_ignores_draft_and_approved_schedules(): void
    {
        $this->makeSchedule('published');
        $this->makeSchedule('draft', $this->makeSection('BSIT 1B'));
        $this->makeSchedule('approved', $this->makeSection('BSIT 1C'));

        $row = $this->reportRowFor($this->faculty);

        $this->assertEqualsWithDelta(
            2.0,
            $row['assigned_hours'],
            0.05,
            'Only published schedules may contribute to assigned hours.'
        );
    }

    #[Test]
    public function faculty_workload_counts_overlapping_sessions_on_the_same_day_once(): void
    {
        $schedule = $this->makeSchedule('published', null, false);

        // Two meetings that overlap by an hour: 09:00–11:00 and 10:00–12:00.
        $this->makeSession($schedule, 1, '09:00:00', '11:00:00');
        $this->makeSession($schedule, 1, '10:00:00', '12:00:00');

        $row = $this->reportRowFor($this->faculty);

        // Occupied time is 09:00–12:00 — three hours, not the four the two
        // durations add up to.
        $this->assertEqualsWithDelta(3.0, $row['assigned_hours'], 0.05);
    }

    #[Test]
    public function faculty_workload_keeps_different_weekdays_separate(): void
    {
        $schedule = $this->makeSchedule('published', null, false);

        $this->makeSession($schedule, 1, '09:00:00', '11:00:00');
        $this->makeSession($schedule, 2, '09:00:00', '11:00:00');

        $row = $this->reportRowFor($this->faculty);

        $this->assertEqualsWithDelta(4.0, $row['assigned_hours'], 0.05);
    }

    #[Test]
    public function publish_does_not_raise_a_missing_faculty_class_error(): void
    {
        $schedule = $this->makeSchedule('approved');

        // Before the import was added this threw
        // "Class App\\Http\\Controllers\\Faculty not found" and returned 500.
        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish")
            ->assertOk()
            ->assertJsonPath('status', 'published');

        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'published']);
    }

    #[Test]
    public function publish_is_refused_when_the_schedule_would_exceed_the_faculty_maximum_load(): void
    {
        $this->faculty->update(['max_teaching_load' => 2]);

        // Already-published two-hour load in another section of the same term.
        $this->makeSchedule('published', $this->makeSection('BSIT 1B'));

        // Publishing this approved two-hour meeting would reach four hours.
        $schedule = $this->makeSchedule('approved', $this->makeSection('BSIT 1C'));

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish");

        $response->assertStatus(422);

        $message = $response->json('message');
        $this->assertStringContainsString('would exceed teaching load', $message);
        $this->assertStringContainsString('Maximum: 2h', $message);

        // The old message interpolated the expression literally; it must carry
        // the calculated values instead.
        $this->assertStringNotContainsString('round(', $message);
        $this->assertStringNotContainsString('{', $message);

        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'approved']);
    }

    #[Test]
    public function publish_is_allowed_when_the_faculty_member_is_within_their_maximum_load(): void
    {
        // 2h published + 2h proposed = 4h, well inside the 24h maximum. The
        // existing load sits on Tuesday so it is a load figure, not a clash.
        $blocker = $this->makeSchedule('published', $this->makeSection('BSIT 1B'), false);
        $this->makeSession($blocker, 2, '09:00:00', '11:00:00');

        $schedule = $this->makeSchedule('approved', $this->makeSection('BSIT 1C'));

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish")
            ->assertOk()
            ->assertJsonPath('status', 'published');
    }

    #[Test]
    public function faculty_without_published_work_is_reported_with_zero_hours(): void
    {
        // No published schedules at all: the roster is still reported, each with
        // zero assigned hours, rather than fabricated rows or a missing entry.
        $response = $this->actingAs($this->admin)->getJson('/api/reports/faculty-workload');

        $response->assertOk();

        $row = collect($response->json())->firstWhere('faculty_id', $this->faculty->id);

        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(0.0, $row['assigned_hours'], 0.05);
        $this->assertEqualsWithDelta(0.0, $row['utilization_percent'], 0.05);
    }

    #[Test]
    public function publish_replaces_existing_approved_schedule_without_violating_load(): void
    {
        // Replace an approved schedule with a new one for the SAME section.
        // publish() archives the old schedule, so the guard must not count its
        // workload: 2h existing + 2h proposed would be 4h against a 4h maximum
        // only if both were live, but they never are at the same time.
        $existing = $this->makeSchedule('approved', $this->section, false);
        $this->makeSession($existing, 1, '09:00:00', '11:00:00');

        // The replacement carries 2 hours on Monday in the same section.
        $schedule = $this->makeSchedule('approved', $this->section, false);
        $this->makeSession($schedule, 1, '09:00:00', '11:00:00');

        $this->faculty->update(['max_teaching_load' => 4]);  // very low limit

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish");

        // Should succeed because the existing approved schedule is archived.
        $response->assertOk()
            ->assertJsonPath('status', 'published');

        // The existing schedule should now be archived.
        $this->assertDatabaseHas('schedules', ['id' => $existing->id, 'status' => 'archived']);
        // The new schedule should be published.
        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'published']);
    }

    #[Test]
    public function publish_merges_overlapping_proposed_sessions_so_hours_are_not_double_counted(): void
    {
        // Two overlapping Monday meetings in the PROPOSED schedule: 09:00–11:00
        // and 10:00–12:00. Occupied time is 09:00–12:00 — three hours, not the
        // four the durations add up to. With a 3h maximum, a naive sum would
        // refuse this; merged intervals must allow it.
        $this->faculty->update(['max_teaching_load' => 3]);
        $secondSubject = $this->makeSubject('NET2', 2);
        $section = $this->makeSection('BSIT 1-OVL', '2026-2027', '1st Semester', 1, [$this->subject, $secondSubject]);

        $schedule = $this->makeSchedule('approved', $section, false);
        $this->makeSession($schedule, 1, '09:00:00', '11:00:00', null, null, $this->subject);
        $this->makeSession($schedule, 1, '10:00:00', '12:00:00', null, null, $secondSubject);

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish")
            ->assertOk()
            ->assertJsonPath('status', 'published');
    }

    #[Test]
    public function publish_merges_adjacent_proposed_sessions_on_the_same_weekday(): void
    {
        // Two back-to-back Monday meetings: 09:00–11:00 and 11:00–13:00. They
        // touch but do not overlap, so together they occupy 09:00–13:00 — four
        // hours. With a 4h maximum this is within the limit; the guard must
        // count them as four hours, not refuse on a double-counted total.
        $this->faculty->update(['max_teaching_load' => 4]);
        $secondSubject = $this->makeSubject('NET2', 2);
        $section = $this->makeSection('BSIT 1-ADJ', '2026-2027', '1st Semester', 1, [$this->subject, $secondSubject]);

        $schedule = $this->makeSchedule('approved', $section, false);
        $this->makeSession($schedule, 1, '09:00:00', '11:00:00', null, null, $this->subject);
        $this->makeSession($schedule, 1, '11:00:00', '13:00:00', null, null, $secondSubject);

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish")
            ->assertOk()
            ->assertJsonPath('status', 'published');
    }

    #[Test]
    public function publish_refuses_proposed_sessions_that_exceed_the_limit_after_merging(): void
    {
        // Merged occupied time on Monday is 09:00–13:00 — four hours, against a
        // 3h maximum. The refusal message must carry the merged total (4h), not
        // the five hours the three sessions would sum to without merging.
        $this->faculty->update(['max_teaching_load' => 3]);
        $subject2 = $this->makeSubject('NET2', 1);
        $subject3 = $this->makeSubject('NET3', 1);
        $section = $this->makeSection('BSIT 1-EXC', '2026-2027', '1st Semester', 1, [$this->subject, $subject2, $subject3]);

        $schedule = $this->makeSchedule('approved', $section, false);
        $this->makeSession($schedule, 1, '09:00:00', '11:00:00', null, null, $this->subject);
        $this->makeSession($schedule, 1, '11:00:00', '12:00:00', null, null, $subject2);
        $this->makeSession($schedule, 1, '12:00:00', '13:00:00', null, null, $subject3);

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish");

        $response->assertStatus(422);

        $message = $response->json('message');
        $this->assertStringContainsString('Proposed: 4h', $message);
        $this->assertStringContainsString('Total: 4h', $message);

        // The schedule must remain approved — not published, not archived.
        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'approved']);
    }

    #[Test]
    public function publish_keeps_proposed_sessions_on_different_weekdays_separate(): void
    {
        // A two-hour Monday meeting plus a two-hour Tuesday meeting occupy four
        // hours per week in total. Weekdays must not be merged into one another:
        // against a 3h maximum this is a refusal of 4h, not an allowance of 2h.
        $this->faculty->update(['max_teaching_load' => 3]);
        $secondSubject = $this->makeSubject('NET2', 2);
        $section = $this->makeSection('BSIT 1-DAYS', '2026-2027', '1st Semester', 1, [$this->subject, $secondSubject]);

        $schedule = $this->makeSchedule('approved', $section, false);
        $this->makeSession($schedule, 1, '09:00:00', '11:00:00', null, null, $this->subject);
        $this->makeSession($schedule, 2, '09:00:00', '11:00:00', null, null, $secondSubject);

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish");

        $response->assertStatus(422);

        $message = $response->json('message');
        $this->assertStringContainsString('Total: 4h', $message);

        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'approved']);
    }

    #[Test]
    public function publish_workload_guard_keeps_other_terms_separate(): void
    {
        // Faculty is already at maximum load (2h) in 1st Semester 2026-2027.
        // Publishing a complete 2h schedule in 2nd Semester 2026-2027 must
        // succeed because publish-time workload enforcement is strictly per term.
        $this->faculty->update(['max_teaching_load' => 2]);

        $this->makeSchedule('published', $this->section);

        $secondSemSection = $this->makeSection('BSIT 2-TERM', '2026-2027', '2nd Semester', 2);
        $secondSemSchedule = $this->makeSchedule('approved', $secondSemSection);

        $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$secondSemSchedule->id}/publish")
            ->assertOk()
            ->assertJsonPath('status', 'published');
    }

    #[Test]
    public function publish_is_refused_when_the_section_has_no_academic_year(): void
    {
        // The sections table stores academic_year as a non-nullable string and
        // SectionController validates it as required, so publishing a schedule
        // whose section lacks term data is invalid. The guard must reject it
        // with a clear message rather than silently skipping the term filter
        // (which would compare against schedules from unrelated terms).
        $section = $this->makeSection('BSIT 1D');
        $section->forceFill(['academic_year' => ''])->save();

        $schedule = $this->makeSchedule('approved', $section);

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish");

        $response->assertStatus(422);
        $this->assertStringContainsString('academic-year or semester', $response->json('message'));

        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'approved']);
    }

    #[Test]
    public function publish_is_refused_when_the_section_has_no_semester(): void
    {
        $section = $this->makeSection('BSIT 1E');
        $section->forceFill(['semester_name' => ''])->save();

        $schedule = $this->makeSchedule('approved', $section);

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish");

        $response->assertStatus(422);
        $this->assertStringContainsString('academic-year or semester', $response->json('message'));

        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'approved']);
    }

    #[Test]
    public function publish_failure_leaves_the_superseded_schedule_untouched(): void
    {
        // The archive-and-publish pair runs in one transaction. When the load
        // guard refuses, nothing is archived and the old schedule stays live —
        // a failure cannot leave the section with two live schedules or none.
        $this->faculty->update(['max_teaching_load' => 2]);

        $existing = $this->makeSchedule('published', $this->section, false);
        $this->makeSession($existing, 1, '09:00:00', '11:00:00');

        // The replacement is over the limit once the other section's load is
        // included, so publish must fail and leave both schedules as they were.
        $otherSection = $this->makeSection('BSIT 1F');
        $this->makeSession($this->makeSchedule('approved', $otherSection, false), 2, '09:00:00', '11:00:00');

        $schedule = $this->makeSchedule('approved', $this->section, false);
        $this->makeSession($schedule, 1, '09:00:00', '11:00:00');

        $response = $this->actingAs($this->admin)
            ->patchJson("/api/schedules/{$schedule->id}/publish");

        $response->assertStatus(422);
        $this->assertStringContainsString('would exceed teaching load', $response->json('message'));

        // Neither the superseded schedule nor the rejected one changed state.
        $this->assertDatabaseHas('schedules', ['id' => $existing->id, 'status' => 'published']);
        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'status' => 'approved']);
    }

    #[Test]
    public function unfiltered_faculty_workload_separates_overlapping_monday_intervals_across_terms(): void
    {
        // Critical regression test for the previously defective unfiltered path:
        // identical Monday 09:00–12:00 intervals in two different terms MUST NOT
        // merge when GET /api/reports/faculty-workload is called without filters.
        $secondSemSection = $this->makeSection('BSIT 2A', '2026-2027', '2nd Semester', 2);

        $firstSemSchedule = $this->makeSchedule('published', $this->section, false);
        $this->makeSession($firstSemSchedule, 1, '09:00:00', '12:00:00');

        $secondSemSchedule = $this->makeSchedule('published', $secondSemSection, false);
        $this->makeSession($secondSemSchedule, 1, '09:00:00', '12:00:00');
        $this->makeSession($secondSemSchedule, 3, '09:00:00', '11:00:00');

        $rows = $this->reportRowsFor($this->faculty);

        $this->assertCount(2, $rows, 'Unfiltered Faculty Load must return one row per represented faculty-term.');

        $this->assertSame('2026-2027', $rows[0]['academic_year']);
        $this->assertSame('1st Semester', $rows[0]['semester_name']);
        $this->assertEqualsWithDelta(3.0, $rows[0]['assigned_hours'], 0.05);
        $this->assertSame(24, $rows[0]['max_teaching_load']);
        $this->assertEqualsWithDelta(12.5, $rows[0]['utilization_percent'], 0.05);

        $this->assertSame('2026-2027', $rows[1]['academic_year']);
        $this->assertSame('2nd Semester', $rows[1]['semester_name']);
        $this->assertEqualsWithDelta(5.0, $rows[1]['assigned_hours'], 0.05);
        $this->assertSame(24, $rows[1]['max_teaching_load']);
        $this->assertEqualsWithDelta(20.8, $rows[1]['utilization_percent'], 0.05);
    }

    #[Test]
    public function unfiltered_and_filtered_workload_reconciles_multi_term_schedule_and_matches_printable_report(): void
    {
        // Mirrors the historical Faculty ID 1 schedule where cross-term weekday
        // merging collapsed 32h (19h + 13h) into 25h (losing 4h Mon, 1h Wed, 2h Thu).
        $sem1Sections = [
            'BIT-1D' => $this->makeSection('BIT-1D', '2026-2027', '1st Semester', 1),
            'BIT-1C' => $this->makeSection('BIT-1C', '2026-2027', '1st Semester', 1),
            'ELEC-1CE' => $this->makeSection('ELEC-1CE', '2026-2027', '1st Semester', 1),
            'ELEC-1DE' => $this->makeSection('ELEC-1DE', '2026-2027', '1st Semester', 1),
            'BIT-1B' => $this->makeSection('BIT-1B', '2026-2027', '1st Semester', 1),
            'ELEC-1BE' => $this->makeSection('ELEC-1BE', '2026-2027', '1st Semester', 1),
            'BIT-1A' => $this->makeSection('BIT-1A', '2026-2027', '1st Semester', 1),
        ];

        $sem2Sections = [
            'ELEC-2CE' => $this->makeSection('ELEC-2CE', '2026-2027', '2nd Semester', 2),
            'BIT-2C' => $this->makeSection('BIT-2C', '2026-2027', '2nd Semester', 2),
            'ELEC-2AE' => $this->makeSection('ELEC-2AE', '2026-2027', '2nd Semester', 2),
            'ELEC-2DE' => $this->makeSection('ELEC-2DE', '2026-2027', '2nd Semester', 2),
        ];

        // 1st Semester: 8 sessions across 7 published schedules = 19.0h
        $bit1d = $this->makeSchedule('published', $sem1Sections['BIT-1D'], false);
        $this->makeSession($bit1d, 1, '07:00:00', '09:00:00');
        $this->makeSession($bit1d, 3, '07:00:00', '10:00:00');
        $this->makeSession($this->makeSchedule('published', $sem1Sections['BIT-1C'], false), 1, '10:00:00', '12:00:00');
        $this->makeSession($this->makeSchedule('published', $sem1Sections['ELEC-1CE'], false), 1, '14:00:00', '16:00:00');
        $this->makeSession($this->makeSchedule('published', $sem1Sections['ELEC-1DE'], false), 1, '16:00:00', '19:00:00');
        $this->makeSession($this->makeSchedule('published', $sem1Sections['BIT-1B'], false), 2, '10:00:00', '12:00:00');
        $this->makeSession($this->makeSchedule('published', $sem1Sections['ELEC-1BE'], false), 4, '09:00:00', '12:00:00');
        $this->makeSession($this->makeSchedule('published', $sem1Sections['BIT-1A'], false), 5, '10:00:00', '12:00:00');

        // 2nd Semester: 5 sessions across 4 published schedules = 13.0h
        $this->makeSession($this->makeSchedule('published', $sem2Sections['ELEC-2CE'], false), 1, '07:00:00', '09:00:00');
        $this->makeSession($this->makeSchedule('published', $sem2Sections['BIT-2C'], false), 1, '09:00:00', '12:00:00');
        $elec2ae = $this->makeSchedule('published', $sem2Sections['ELEC-2AE'], false);
        $this->makeSession($elec2ae, 3, '09:00:00', '12:00:00');
        $this->makeSession($elec2ae, 4, '10:00:00', '12:00:00');
        $this->makeSession($this->makeSchedule('published', $sem2Sections['ELEC-2DE'], false), 4, '13:00:00', '16:00:00');

        // Archived schedules must never contribute to reported workload.
        $archived = $this->makeSchedule('archived', $sem1Sections['BIT-1A'], false);
        $this->makeSession($archived, 6, '08:00:00', '12:00:00');

        // 1. Unfiltered endpoint returns both terms separately (19h and 13h, never 25h or 32h).
        $unfilteredRows = $this->reportRowsFor($this->faculty);
        $this->assertCount(2, $unfilteredRows);

        $this->assertSame('2026-2027', $unfilteredRows[0]['academic_year']);
        $this->assertSame('1st Semester', $unfilteredRows[0]['semester_name']);
        $this->assertEqualsWithDelta(19.0, $unfilteredRows[0]['assigned_hours'], 0.05);
        $this->assertEqualsWithDelta(79.2, $unfilteredRows[0]['utilization_percent'], 0.05);

        $this->assertSame('2026-2027', $unfilteredRows[1]['academic_year']);
        $this->assertSame('2nd Semester', $unfilteredRows[1]['semester_name']);
        $this->assertEqualsWithDelta(13.0, $unfilteredRows[1]['assigned_hours'], 0.05);
        $this->assertEqualsWithDelta(54.2, $unfilteredRows[1]['utilization_percent'], 0.05);

        // 2. Explicit 1st Semester filter.
        $firstSemRows = $this->reportRowsFor($this->faculty, '2026-2027', '1st Semester');
        $this->assertCount(1, $firstSemRows);
        $this->assertSame('1st Semester', $firstSemRows[0]['semester_name']);
        $this->assertEqualsWithDelta(19.0, $firstSemRows[0]['assigned_hours'], 0.05);
        $this->assertEqualsWithDelta(79.2, $firstSemRows[0]['utilization_percent'], 0.05);

        // 3. Explicit 2nd Semester filter.
        $secondSemRows = $this->reportRowsFor($this->faculty, '2026-2027', '2nd Semester');
        $this->assertCount(1, $secondSemRows);
        $this->assertSame('2nd Semester', $secondSemRows[0]['semester_name']);
        $this->assertEqualsWithDelta(13.0, $secondSemRows[0]['assigned_hours'], 0.05);
        $this->assertEqualsWithDelta(54.2, $secondSemRows[0]['utilization_percent'], 0.05);

        // 4. Printable schedule endpoint returns matching per-term sections and hours.
        $printable = $this->actingAs($this->admin)
            ->getJson("/api/reports/faculty/{$this->faculty->id}/schedule")
            ->assertOk()
            ->json();

        $this->assertCount(2, $printable['terms']);
        $this->assertSame('2026-2027', $printable['terms'][0]['academic_year']);
        $this->assertSame('1st Semester', $printable['terms'][0]['semester_name']);
        $this->assertEqualsWithDelta(19.0, $printable['terms'][0]['assigned_hours'], 0.05);
        $this->assertEqualsWithDelta(79.2, $printable['terms'][0]['utilization_percent'], 0.05);
        $this->assertCount(8, $printable['terms'][0]['sessions']);
        foreach ($printable['terms'][0]['sessions'] as $session) {
            $this->assertSame('2026-2027', $session['academic_year']);
            $this->assertSame('1st Semester', $session['semester_name']);
        }

        $this->assertSame('2026-2027', $printable['terms'][1]['academic_year']);
        $this->assertSame('2nd Semester', $printable['terms'][1]['semester_name']);
        $this->assertEqualsWithDelta(13.0, $printable['terms'][1]['assigned_hours'], 0.05);
        $this->assertEqualsWithDelta(54.2, $printable['terms'][1]['utilization_percent'], 0.05);
        $this->assertCount(5, $printable['terms'][1]['sessions']);
        foreach ($printable['terms'][1]['sessions'] as $session) {
            $this->assertSame('2026-2027', $session['academic_year']);
            $this->assertSame('2nd Semester', $session['semester_name']);
        }
    }

    #[Test]
    public function faculty_workload_distinguishes_same_semester_across_different_academic_years(): void
    {
        // Complete term identity requires BOTH academic_year and semester_name.
        $prevYearSection = $this->makeSection('BSIT 1A-OLD', '2025-2026', '1st Semester', 1);

        $prevSchedule = $this->makeSchedule('published', $prevYearSection, false);
        $this->makeSession($prevSchedule, 1, '09:00:00', '12:00:00');

        $currSchedule = $this->makeSchedule('published', $this->section, false);
        $this->makeSession($currSchedule, 1, '09:00:00', '11:00:00');

        $rows = $this->reportRowsFor($this->faculty);

        $this->assertCount(2, $rows);
        $this->assertSame('2025-2026', $rows[0]['academic_year']);
        $this->assertSame('1st Semester', $rows[0]['semester_name']);
        $this->assertEqualsWithDelta(3.0, $rows[0]['assigned_hours'], 0.05);

        $this->assertSame('2026-2027', $rows[1]['academic_year']);
        $this->assertSame('1st Semester', $rows[1]['semester_name']);
        $this->assertEqualsWithDelta(2.0, $rows[1]['assigned_hours'], 0.05);
    }

    #[Test]
    public function faculty_workload_and_printable_report_agree_on_within_term_overlaps_and_adjacency(): void
    {
        $secondSemSection = $this->makeSection('BSIT 2B', '2026-2027', '2nd Semester', 2);

        // 1st Semester:
        //   Monday 09:00–11:00 + 10:00–12:00 (overlap -> 09:00–12:00)
        //   Monday 12:00–14:00 (adjacent -> 09:00–14:00 = 5.0h merged, 6.0h raw)
        //   Tuesday 09:00–11:00 (separate weekday -> +2.0h)
        //   Total merged = 7.0h (29.2% of 24h)
        $s1 = $this->makeSchedule('published', $this->section, false);
        $this->makeSession($s1, 1, '09:00:00', '11:00:00');
        $this->makeSession($s1, 1, '10:00:00', '12:00:00');
        $this->makeSession($s1, 1, '12:00:00', '14:00:00');
        $this->makeSession($s1, 2, '09:00:00', '11:00:00');

        // 2nd Semester:
        //   Monday 09:00–12:00 + 12:00–14:00 (adjacent -> 5.0h, overlaps 1st Sem Mon!)
        //   Total merged = 5.0h (20.8% of 24h)
        $s2 = $this->makeSchedule('published', $secondSemSection, false);
        $this->makeSession($s2, 1, '09:00:00', '12:00:00');
        $this->makeSession($s2, 1, '12:00:00', '14:00:00');

        $workloadRows = $this->reportRowsFor($this->faculty);
        $printable = $this->actingAs($this->admin)
            ->getJson("/api/reports/faculty/{$this->faculty->id}/schedule")
            ->assertOk()
            ->json();

        $this->assertCount(2, $workloadRows);
        $this->assertCount(2, $printable['terms']);

        foreach ([0, 1] as $idx) {
            $this->assertSame($workloadRows[$idx]['academic_year'], $printable['terms'][$idx]['academic_year']);
            $this->assertSame($workloadRows[$idx]['semester_name'], $printable['terms'][$idx]['semester_name']);
            $this->assertEqualsWithDelta(
                $workloadRows[$idx]['assigned_hours'],
                $printable['terms'][$idx]['assigned_hours'],
                0.05
            );
            $this->assertEqualsWithDelta(
                $workloadRows[$idx]['utilization_percent'],
                $printable['terms'][$idx]['utilization_percent'],
                0.05
            );
        }

        $this->assertEqualsWithDelta(7.0, $workloadRows[0]['assigned_hours'], 0.05);
        $this->assertEqualsWithDelta(29.2, $workloadRows[0]['utilization_percent'], 0.05);
        $this->assertEqualsWithDelta(5.0, $workloadRows[1]['assigned_hours'], 0.05);
        $this->assertEqualsWithDelta(20.8, $workloadRows[1]['utilization_percent'], 0.05);
    }

    #[Test]
    public function faculty_workload_filtered_to_empty_term_reports_zero_hours_with_term_identity(): void
    {
        // Faculty has published work in 1st Semester, none in Summer.
        $this->makeSchedule('published', $this->section);

        $rows = $this->reportRowsFor($this->faculty, '2026-2027', 'Summer');

        $this->assertCount(1, $rows);
        $this->assertSame('2026-2027', $rows[0]['academic_year']);
        $this->assertSame('Summer', $rows[0]['semester_name']);
        $this->assertEqualsWithDelta(0.0, $rows[0]['assigned_hours'], 0.05);
        $this->assertEqualsWithDelta(0.0, $rows[0]['utilization_percent'], 0.05);
    }

    #[Test]
    public function faculty_workload_and_schedule_reject_incomplete_term_filters(): void
    {
        $this->makeSchedule('published', $this->section);

        $invalidQueries = [
            'academic_year=2026-2027',
            'semester_name=1st+Semester',
            'academic_year=2026-2027&semester_name=',
            'academic_year=&semester_name=1st+Semester',
            'academic_year=&semester_name=',
        ];

        foreach ($invalidQueries as $query) {
            $this->actingAs($this->admin)
                ->getJson("/api/reports/faculty-workload?{$query}")
                ->assertStatus(422);

            $this->actingAs($this->admin)
                ->getJson("/api/reports/faculty/{$this->faculty->id}/schedule?{$query}")
                ->assertStatus(422);
        }
    }

    #[Test]
    public function faculty_schedule_filters_by_explicit_term_without_leaking_other_terms(): void
    {
        $secondSemSection = $this->makeSection('BSIT 2C', '2026-2027', '2nd Semester', 2);

        $this->makeSession($this->makeSchedule('published', $this->section, false), 1, '09:00:00', '11:00:00');
        $this->makeSession($this->makeSchedule('published', $secondSemSection, false), 1, '09:00:00', '12:00:00');

        $response = $this->actingAs($this->admin)
            ->getJson("/api/reports/faculty/{$this->faculty->id}/schedule?".http_build_query([
                'academic_year' => '2026-2027',
                'semester_name' => '2nd Semester',
            ]))
            ->assertOk()
            ->json();

        $this->assertSame('2026-2027', $response['academic_year']);
        $this->assertSame('2nd Semester', $response['semester_name']);
        $this->assertCount(1, $response['sessions']);
        $this->assertSame('BSIT 2C', $response['sessions'][0]['section']);
        $this->assertSame('2nd Semester', $response['sessions'][0]['semester_name']);
        $this->assertCount(1, $response['terms']);
        $this->assertEqualsWithDelta(3.0, $response['terms'][0]['assigned_hours'], 0.05);
    }

    #[Test]
    public function workload_merging_rejects_blank_partial_and_mismatched_term_keys(): void
    {
        $harness = new class
        {
            use \App\Http\Controllers\Concerns\WorkloadMerging;

            public function merge(iterable $sessions, string $termKey): int
            {
                return $this->mergedMinutesByDay($sessions, $termKey);
            }
        };

        $session = (object) [
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'academic_year' => '2026-2027',
            'semester_name' => '1st Semester',
        ];

        foreach (['', '   ', '2026-2027', '2026-2027::', '::1st Semester'] as $badKey) {
            try {
                $harness->merge([$session], $badKey);
                $this->fail("Expected InvalidArgumentException for term key '{$badKey}'.");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $harness->merge([$session], '2026-2027::2nd Semester');
    }
}
