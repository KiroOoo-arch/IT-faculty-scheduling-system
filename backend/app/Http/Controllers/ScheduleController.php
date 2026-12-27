<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsTimes;
use App\Models\Schedule;
use App\Models\ScheduleSession;
use App\Models\Section;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\Faculty;
use App\Models\FacultyAvailability;
use App\Models\Room;
use App\Models\ScheduleGenerationLog;
use App\Models\Setting;
use App\Models\Subject;
use App\Exceptions\SchedulingInputLockUnavailable;
use App\Exceptions\StaleScheduleStateException;
use App\Exceptions\UnsafeAiEngineUrl;
use App\Services\AiEngineClient;
use App\Services\AiEngineRetryAfter;
use App\Support\SchedulingInputLock;

class ScheduleController extends Controller
{
    use FormatsTimes;

    /**
     * The lock protocol shared with every mutating endpoint.
     *
     * Generation holds the global solver-input lock and this term's lock
     * from before the engine is called until the persistence transaction
     * has committed, so no cooperating write can change an input between
     * the solve and the write. A writer outside this application (direct
     * SQL, another process) does not participate and is not protected
     * against.
     */
    public function __construct(private readonly SchedulingInputLock $locks)
    {
    }

    /** Statuses that make a schedule a live timetable for its section. */
    private const LIVE_SCHEDULE_STATUSES = ['draft', 'approved', 'published'];

    public function generate(Section $section)
    {
        // Pre-scheduling data-integrity gate: every subject assigned to the
        // section must match the section's year level and semester, and must be
        // either a shared / minor subject or a major of the section's own
        // department. Blocks legacy/invalid assignments before the AI engine is
        // ever called.
        $section->loadMissing(['subjects.department']);

        $mismatches = [];
        foreach ($section->subjects as $subject) {
            if ((int) $subject->year_level !== (int) $section->year_level
                || $subject->semester_name !== $section->semester_name) {
                $problems = [];
                if ((int) $subject->year_level !== (int) $section->year_level) {
                    $problems[] = "belongs to Year {$subject->year_level}";
                }
                if ($subject->semester_name !== $section->semester_name) {
                    $problems[] = "belongs to {$subject->semester_name}";
                }
                $mismatches[] = sprintf(
                    '%s %s; this section is Year %d, %s.',
                    $subject->code,
                    implode(' and ', $problems),
                    $section->year_level,
                    $section->semester_name
                );
            } elseif (($reason = $subject->assignmentConflictReason($section)) !== null) {
                // Same rule the section editor and the session validator apply —
                // a legacy or hand-edited assignment must not reach the engine
                // either. The reason comes from the model, so an unclassified
                // subject is refused as unclassified rather than described as
                // someone's major.
                $mismatches[] = $reason;
            }
        }

        if (!empty($mismatches)) {
            return response()->json([
                'message' => 'Schedule generation blocked: some assigned subjects do not match this section\'s year level, semester or department. Fix the section\'s subject assignments first. ' . implode(' ', $mismatches),
                'errors' => ['subject_ids' => $mismatches],
            ], 422);
        }

        // Serialize generation per academic term. The engine reads its
        // cross-section constraints from the database at the start of the run
        // and the draft is only written at the end of it, so two sections
        // generated for one term at the same time would each read the database
        // before the other's draft existed — and could both be handed the same
        // faculty member or room. Holding this lock across the engine call, the
        // conflict check and the write makes each run see the drafts written by
        // the runs before it.
        //
        // The global solver-input lock is taken as well (see
        // App\Support\SchedulingInputLock), so a faculty, room, subject or
        // settings edit cannot change an input while the engine is reading it.
        //
        // The wait is not optional: if the lock cannot be acquired the request
        // is refused with a 409 rather than quietly proceeding, because a run
        // that ignored the lock could still race the one holding it and persist
        // a conflicting draft. `block()` releases the lock in a `finally`, so
        // it is freed on success, on every handled failure, and on an uncaught
        // exception alike.
        try {
            return $this->locks->runGeneration(
                [[$section->academic_year, $section->semester_name]],
                (int) config('scheduling.generation_lock.ttl', 180),
                (int) config('scheduling.generation_lock.wait', 30),
                fn () => $this->generateWithEngine($section)
            );
        } catch (LockTimeoutException $e) {
            return response()->json([
                'error' => 'Another schedule generation is already running for this term.',
                'details' => 'Wait for the current run to finish, then try again.',
            ], 409);
        } catch (SchedulingInputLockUnavailable) {
            return response()->json([
                'error' => 'Scheduling coordination is temporarily unavailable.',
                'details' => 'The scheduling lock backend could not be reached, so nothing was generated or saved. Try again shortly.',
            ], 503)->header('Retry-After', '5');
        }
    }

    /** 
     * Coordinated term-level batch generation — SEC-SCHED-BATCH-01.
     * 
     * POST /api/schedules/generate-batch
     * 
     * Plans every section in one academic term that has no live timetable yet,
     * in a deterministic most-constrained-first order, and saves the whole set as
     * drafts in ONE transaction — or saves nothing at all. Sections that already
     * have a draft, approved or published schedule are preserved untouched and
     * reported as such; their sessions stay part of the term's constraints.
     * 
     * The term — not a list of section ids — is the whole input, so a caller can
     * never pull another term's section into the run. Generation still proceeds
     * one section at a time: this reduces arbitrary ordering, it does not
     * guarantee globally optimal fairness.
     */
    public function generateBatch(Request $request)
    {
        $validated = $request->validate([
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_name' => ['required', 'string', 'max:50'],
        ]);

        $year = $validated['academic_year'];
        $semester = $validated['semester_name'];

        $sectionIds = Section::query()
            ->where('academic_year', $year)
            ->where('semester_name', $semester)
            ->pluck('id')
            ->all();

        if ($sectionIds === []) {
            return response()->json([
                'message' => 'No sections are registered for that academic year and semester.',
                'persisted' => false,
            ], 422);
        }

        // A section with more than one live schedule has no authoritative
        // canonical version, so there is nothing safe to treat as a reservation
        // and nothing safe to generate around. Abort before anything is sent.
        $ambiguous = [];

        foreach ($this->liveScheduleIdsBySection($sectionIds) as $sectionId => $scheduleIds) {
            if (count($scheduleIds) > 1) {
                $ambiguous[] = [
                    'section_id' => (int) $sectionId,
                    'schedule_ids' => array_values($scheduleIds),
                ];
            }
        }

        if ($ambiguous !== []) {
            return response()->json([
                'message' => 'Batch generation aborted: a section has more than one live schedule, so no canonical timetable can be chosen. Nothing was generated or saved.',
                'ambiguous_sections' => $ambiguous,
                'persisted' => false,
            ], 422);
        }

        // Refuse a term that cannot finish inside one bounded request instead of
        // letting the web server kill it halfway. A larger term needs a queued
        // architecture, which is a separate decision.
        $maxSections = (int) config('scheduling.batch.max_sections', 25);

        if (count($sectionIds) > $maxSections) {
            return response()->json([
                'message' => "This term has " . count($sectionIds) . " sections, which exceeds the {$maxSections}-section bound for a synchronous batch. A queued batch architecture is required for a term this size.",
                'persisted' => false,
            ], 422);
        }

        $batchTimeout = (int) config('scheduling.batch.timeout', 300);

        // The same lock key the single-section path uses, so the two can never
        // generate against incompatible snapshots. Its TTL has to outlive the
        // batch call, otherwise the lock would expire mid-run and let a second
        // generation start against a snapshot that is about to change.
        $lockTtl = max((int) config('scheduling.generation_lock.ttl', 180), $batchTimeout + 60);

        try {
            return $this->locks->runGeneration(
                [[$year, $semester]],
                $lockTtl,
                (int) config('scheduling.generation_lock.wait', 30),
                fn () => $this->generateBatchWithEngine($year, $semester, $sectionIds, $batchTimeout)
            );
        } catch (LockTimeoutException $e) {
            return response()->json([
                'error' => 'Another schedule generation is already running for this term.',
                'details' => 'Wait for the current run to finish, then try again.',
                'persisted' => false,
            ], 409);
        } catch (SchedulingInputLockUnavailable) {
            return response()->json([
                'error' => 'Scheduling coordination is temporarily unavailable.',
                'details' => 'The scheduling lock backend could not be reached, so nothing was generated or saved. Try again shortly.',
                'persisted' => false,
            ], 503)->header('Retry-After', '5');
        }
    }

    /** 
     * Run the batch on the engine and persist it while the term lock is held.
     * 
     * @param  array<int, int>  $sectionIds  Every section of the term.
     */
    private function generateBatchWithEngine(string $year, string $semester, array $sectionIds, int $timeout)
    {
        // The exact solver inputs the engine is about to read, fingerprinted
        // over the fields the solver consumes (see solverInputFingerprint()).
        // A difference between this snapshot and the one taken inside the
        // transaction means the candidate was planned against different
        // inputs, so it must not be saved.
        //
        // This comparison is defensive. The primary guarantee is the lock pair
        // held by generateBatch(): the global solver-input lock and this
        // term's lock are taken before this read and released only after the
        // persistence transaction has committed, so a cooperating writer
        // cannot commit between the check and the write at all.
        //
        // The schedule ids are kept separately as well: they are what the
        // generated-set check below compares the engine's answer against.
        $snapshotIds = $this->liveScheduleIdsBySection($sectionIds);
        $snapshot = $this->solverInputFingerprint($year, $semester);

        try {
            $response = AiEngineClient::postWithTimeout('/generate-schedule-batch', [
                'academic_year' => $year,
                'semester_name' => $semester,
            ], $timeout);
        } catch (UnsafeAiEngineUrl $e) {
            return response()->json([
                'error' => 'AI engine endpoint is not securely configured',
                'persisted' => false,
            ], 502);
        } catch (\RuntimeException $e) {
            return response()->json([
                'error' => 'AI engine authentication is not configured',
                'persisted' => false,
            ], 502);
        } catch (ConnectionException $e) {
            Log::warning('AI engine transport failed (batch).', [
                'failure_type' => 'connection',
                'exception_class' => $e::class,
            ]);

            return response()->json([
                'error' => 'AI engine unreachable',
                'details' => 'The AI engine could not be reached.',
                'persisted' => false,
            ], 502);
        }

        if ($response->failed()) {
            $engineDetail = $response->json('detail');
            $engineMessage = is_string($engineDetail) && $engineDetail !== ''
                ? $engineDetail
                : 'The AI engine refused this request.';

            if (! $response->serverError()) {
                return response()->json([
                    'message' => $engineMessage,
                    'error' => $engineMessage,
                    'persisted' => false,
                ], 422);
            }

            Log::warning('AI engine upstream failure (batch).', [
                'failure_type' => 'upstream_server_error',
                'status_code' => $response->status(),
            ]);

            return response()->json([
                'error' => 'AI engine request failed',
                'details' => 'The AI engine could not complete the request.',
                'persisted' => false,
            ], 502);
        }

        $result = $response->json();

        if (! $this->batchResponseIsValid($result, $year, $semester, $sectionIds)) {
            Log::warning('AI engine batch response validation failed.', [
                'failure_type' => 'invalid_response',
                'status_code' => $response->status(),
            ]);

            return response()->json([
                'error' => 'AI engine request failed',
                'details' => 'The AI engine could not complete the request.',
                'persisted' => false,
            ], 502);
        }

        if (($result['ok'] ?? false) !== true) {
            // Nothing was written and the engine never writes, so the term is
            // exactly as it was. The per-section diagnostics say why.
            return response()->json([
                'message' => 'The batch could not be generated. No new schedules were saved.',
                'status' => 'aborted',
                'term' => $result['term'],
                'failure_category' => $result['failure_category'] ?? 'incomplete_batch',
                'sections' => $result['sections'] ?? [],
                'preserved' => $result['preserved'] ?? [],
                'order' => $result['order'] ?? [],
                'validation' => $result['validation'] ?? null,
                'diagnostics' => $result['diagnostics'] ?? null,
                'generated' => $result['generated'] ?? [],
                'persisted' => false,
            ], 422);
        }

        // Independent check of the `generated` set against the live state this
        // batch was planned from. The engine's contract
        // (ai-engine/api/batch_generation.py) generates only sections that have
        // no live schedule, and reports `ok` only after generating every one of
        // them, so a body that breaks either half describes a different term
        // than the one this request planned for. It is refused here, before any
        // schedule or session is created.
        if (($problem = $this->generatedSetProblem($result['generated'], $sectionIds, $snapshotIds)) !== null) {
            Log::warning('AI engine batch generated-set mismatch.', [
                'failure_type' => 'generated_set_mismatch',
                'reason' => $problem,
            ]);

            return response()->json([
                'error' => 'AI engine request failed',
                'details' => 'The AI engine could not complete the request.',
                'persisted' => false,
            ], 502);
        }

        $candidates = collect($result['generated'])->keyBy('section_id');

        // Independent clash check, the same one the single-section path applies:
        // a candidate may not collide with another section's live timetable.
        $conflicts = [];

        foreach ($candidates as $sectionId => $candidate) {
            $section = Section::find($sectionId);

            if ($section === null) {
                $conflicts[] = "Section #{$sectionId} is not part of this term.";
                continue;
            }

            $conflicts = array_merge($conflicts, $this->findGeneratedConflicts($section, $candidate['sessions']));
        }

        if ($conflicts !== []) {
            return response()->json([
                'message' => 'The generated batch conflicts with another section in this term. No new schedules were saved.',
                'conflicts' => array_values(array_unique($conflicts)),
                'persisted' => false,
            ], 422);
        }

        // One transaction for the whole batch: a failure at any section (a
        // constraint, a connection, an unexpected exception) leaves the term
        // exactly as it was, so a failed batch can never become a half-written
        // timetable.
        //
        // Stale-input protection: the fingerprint comparison is the first
        // executable operation inside the transaction, before any schedule or
        // session write. A mismatch throws rather than returning, because a
        // return value - null included - commits the transaction. The refusal
        // has to leave the callback by exception so DB::transaction() rolls the
        // transaction back and rethrows, and the handler below answers 409.
        try {
            $created = DB::transaction(function () use ($candidates, $sectionIds, $snapshot, $year, $semester) {
                if ($this->solverInputFingerprint($year, $semester) !== $snapshot) {
                    throw new StaleScheduleStateException(
                        'The live timetable changed while the batch was being generated.'
                    );
                }

                $created = [];

                foreach ($candidates as $sectionId => $candidate) {
                    $schedule = Schedule::create([
                        'section_id' => (int) $sectionId,
                        'status' => 'draft',
                        'generated_at' => now(),
                    ]);

                    foreach ($candidate['sessions'] as $session) {
                        ScheduleSession::create([
                            'schedule_id' => $schedule->id,
                            'subject_id' => $session['subject_id'],
                            'faculty_id' => $session['faculty_id'],
                            'room_id' => $session['room_id'],
                            'session_type' => $session['session_type'],
                            'day_of_week' => $session['day_of_week'],
                            'start_time' => $session['start_time'],
                            'end_time' => $session['end_time'],
                        ]);
                    }

                    $created[] = [
                        'section_id' => (int) $sectionId,
                        'schedule_id' => $schedule->id,
                        'sessions' => count($candidate['sessions']),
                    ];
                }

                return $created;
            });
        } catch (StaleScheduleStateException $e) {
            // The transaction's own first check threw, so DB::transaction() has
            // already rolled the transaction back before this handler runs: no
            // schedule or session this batch wrote survives. The fingerprint is
            // not logged, because it is timetable content.
            Log::notice('Batch generation refused: the live timetable changed during generation.', [
                'failure_type' => 'stale_schedule_state',
                'section_count' => count($sectionIds),
            ]);

            return response()->json([
                'error' => 'Schedule state changed during generation. The operation should be retried.',
                'status' => 'stale',
                'term' => ['academic_year' => $year, 'semester_name' => $semester],
                'persisted' => false,
                'failure_category' => 'stale_schedule_state',
            ], 409);
        } catch (\Throwable $e) {
            Log::error('Batch schedule persistence failed; the transaction was rolled back.', [
                'failure_type' => 'persistence',
                'exception_class' => $e::class,
            ]);

            return response()->json([
                'error' => 'The batch could not be saved',
                'details' => 'No new schedules were created.',
                'persisted' => false,
            ], 500);
        }

        return response()->json([
            'term' => $result['term'],
            'status' => 'completed',
            'generated' => $created,
            'preserved' => $result['preserved'] ?? [],
            'order' => $result['order'] ?? [],
            'sections' => $result['sections'] ?? [],
            'validation' => $result['validation'] ?? null,
            'diagnostics' => $result['diagnostics'] ?? null,
            'fairness_note' => $result['fairness_note'] ?? null,
            'persisted' => true,
        ], 201);
    }

    /** 
     * Live schedule ids per section in a term, sorted for a stable comparison.
     * 
     * @param  array<int, int>  $sectionIds
     * @return array<int, array<int, int>>
     */
    private function liveScheduleIdsBySection(array $sectionIds): array
    {
        $result = [];

        $rows = Schedule::query()
            ->whereIn('section_id', $sectionIds)
            ->whereIn('status', self::LIVE_SCHEDULE_STATUSES)
            ->orderBy('id')
            ->get(['id', 'section_id']);

        foreach ($rows as $row) {
            $result[(int) $row->section_id][] = (int) $row->id;
        }

        ksort($result);

        return $result;
    }

    /**
     * Canonical fingerprint of the solver-effective scheduling inputs.
     *
     * The field list is derived from ai-engine/api/batch_generation.py::
     * load_term_data(): it covers what the batch solver consumes, not everything
     * that query loads. A section's `year_level`/`department_id`, a subject's
     * `code`/`classification`/`department_id`, a faculty member's `name`, a
     * room's `name` and the whole `subject_department_access` table are read or
     * reported by that module but never reach the solver, so changing one of
     * them cannot change the timetable and is deliberately not covered here.
     *
     * Covered: the term roster (so a section added, removed or moved between
     * terms changes it), each section's day domain, window and class size, the
     * section-subject assignments, the assigned subjects' hours and lab room
     * type, every eligible instructor with their qualifications, availability
     * windows and load limit, every available room's type and capacity, the
     * configured break, and the term's live schedules/sessions (the reservations
     * the solver must avoid).
     *
     * Rooms and the break are institutional rather than term-scoped, so an edit
     * to either changes the fingerprint of every term. That is what the solver
     * reads, so that is what is compared.
     *
     * This is a defensive check. The correctness guarantee is the lock protocol
     * in App\Support\SchedulingInputLock, which generation and the mutating
     * endpoints both respect; a writer outside the application can still commit
     * between this comparison and the transaction's commit.
     */
    private function solverInputFingerprint(string $year, string $semester): string
    {
        $sections = Section::query()
            ->where('academic_year', $year)
            ->where('semester_name', $semester)
            ->orderBy('id')
            ->get([
                'id',
                'name',
                'preferred_days',
                'preferred_start_time',
                'preferred_end_time',
                'student_count',
            ]);

        $sectionIds = $sections->pluck('id')->map(static fn ($id) => (int) $id)->all();

        $roster = [];

        foreach ($sections as $section) {
            $roster[] = [
                'id' => (int) $section->id,
                // The batch order's last tie-break is the normalised section
                // name, so a rename can change which section is solved first.
                'name' => (string) $section->name,
                'preferred_days' => array_map('intval', (array) $section->preferred_days),
                'start_time' => substr((string) $section->preferred_start_time, 0, 5),
                'end_time' => substr((string) $section->preferred_end_time, 0, 5),
                'student_count' => $section->student_count === null
                    ? 30
                    : (int) $section->student_count,
            ];
        }

        $assignments = [];
        $subjectIds = [];

        if ($sectionIds !== []) {
            $assignments = DB::table('section_subjects')
                ->whereIn('section_id', $sectionIds)
                ->orderBy('section_id')
                ->orderBy('subject_id')
                ->get(['section_id', 'subject_id'])
                ->map(static fn ($row) => [(int) $row->section_id, (int) $row->subject_id])
                ->all();

            $subjectIds = array_values(array_unique(array_map(
                static fn (array $row) => $row[1],
                $assignments
            )));

            sort($subjectIds);
        }

        $subjects = [];

        if ($subjectIds !== []) {
            $subjects = Subject::query()
                ->whereIn('id', $subjectIds)
                ->orderBy('id')
                ->get(['id', 'lecture_hours', 'lab_hours', 'lab_room_type'])
                ->map(static fn (Subject $subject) => [
                    'id' => (int) $subject->id,
                    'lecture_hours' => (int) $subject->lecture_hours,
                    'lab_hours' => (int) $subject->lab_hours,
                    'lab_room_type' => $subject->lab_room_type === null
                        ? null
                        : (string) $subject->lab_room_type,
                ])
                ->all();
        }

        $faculty = [];

        if ($subjectIds !== []) {
            $members = Faculty::query()
                ->where('is_active', true)
                ->whereNotNull('name')
                ->whereHas('subjects', fn ($query) => $query->whereIn('subjects.id', $subjectIds))
                ->orderBy('id')
                ->get(['id', 'max_teaching_load']);

            foreach ($members as $member) {
                $qualifications = $member->subjects()
                    ->orderBy('subjects.id')
                    ->pluck('subjects.id')
                    ->map(static fn ($id) => (int) $id)
                    ->all();

                $windows = $member->availabilities()
                    ->orderBy('day_of_week')
                    ->orderBy('start_time')
                    ->orderBy('end_time')
                    ->get(['day_of_week', 'start_time', 'end_time'])
                    ->map(static fn (FacultyAvailability $window) => [
                        (int) $window->day_of_week,
                        substr((string) $window->start_time, 0, 5),
                        substr((string) $window->end_time, 0, 5),
                    ])
                    ->all();

                $faculty[] = [
                    'id' => (int) $member->id,
                    // load_term_data() falls back to 24 when the column is empty.
                    'max_teaching_load' => $member->max_teaching_load
                        ? (int) $member->max_teaching_load
                        : 24,
                    'qualifications' => $qualifications,
                    'windows' => $windows,
                ];
            }
        }

        $rooms = Room::query()
            ->where('status', 'available')
            ->orderBy('id')
            ->get(['id', 'type', 'capacity'])
            ->map(static fn (Room $room) => [
                'id' => (int) $room->id,
                'type' => (string) $room->type,
                'capacity' => (int) ($room->capacity ?? 0),
            ])
            ->all();

        $lunch = Setting::lunch();

        $schedules = Schedule::query()
            ->whereIn('section_id', $sectionIds)
            ->whereIn('status', self::LIVE_SCHEDULE_STATUSES)
            ->orderBy('id')
            ->get(['id', 'section_id', 'status']);

        $sessionsBySchedule = [];

        if ($schedules->isNotEmpty()) {
            $sessions = ScheduleSession::query()
                ->whereIn('schedule_id', $schedules->pluck('id')->all())
                ->orderBy('id')
                ->get([
                    'id',
                    'schedule_id',
                    'subject_id',
                    'session_type',
                    'day_of_week',
                    'start_time',
                    'end_time',
                    'faculty_id',
                    'room_id',
                ]);

            foreach ($sessions as $session) {
                $sessionsBySchedule[(int) $session->schedule_id][] = [
                    'subject_id' => (int) $session->subject_id,
                    'session_type' => (string) $session->session_type,
                    'day_of_week' => (int) $session->day_of_week,
                    // Reduced to HH:MM so a stored 'HH:MM:SS' and the engine's
                    // 'HH:MM' describe the same booking, exactly as the clash
                    // check reduces them.
                    'start_time' => substr((string) $session->start_time, 0, 5),
                    'end_time' => substr((string) $session->end_time, 0, 5),
                    'faculty_id' => $session->faculty_id === null ? null : (int) $session->faculty_id,
                    'room_id' => $session->room_id === null ? null : (int) $session->room_id,
                ];
            }
        }

        $bySection = [];

        foreach ($schedules as $schedule) {
            $bySection[(int) $schedule->section_id][] = [
                'schedule_id' => (int) $schedule->id,
                'status' => (string) $schedule->status,
                'sessions' => $sessionsBySchedule[(int) $schedule->id] ?? [],
            ];
        }

        ksort($bySection);

        // Invalid UTF-8 is substituted rather than allowed to fail: the
        // fingerprint has to be computable for whatever is stored, and the
        // substitution is deterministic.
        return hash('sha256', json_encode([
            'term' => ['academic_year' => $year, 'semester_name' => $semester],
            'sections' => $roster,
            'assignments' => $assignments,
            'subjects' => $subjects,
            'faculty' => $faculty,
            'rooms' => $rooms,
            'break' => [
                'enabled' => (bool) $lunch['enabled'],
                'start' => substr((string) $lunch['start'], 0, 5),
                'end' => substr((string) $lunch['end'], 0, 5),
            ],
            'schedules' => $bySection,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Why the engine's `generated` set cannot be trusted, or null when it can.
     *
     * Two halves of the engine contract are checked against the live state the
     * batch was planned from: a section that already held a live schedule was
     * preserved, so it must never be generated again, and an `ok` batch
     * generates every section that held none. Both hold for
     * ai-engine/api/batch_generation.py: `plan_batch()` builds `generated` from
     * `to_generate`, which excludes a section that has a live schedule, and
     * `run_batch()` only reports `ok` after every section in that order was
     * solved completely. A body that breaks either half describes a different
     * term than the one this request planned for.
     *
     * The returned reason is a fixed, log-safe identifier.
     *
     * @param  array<int, array<string, mixed>>  $generated
     * @param  array<int, int>  $sectionIds
     * @param  array<int, array<int, int>>  $snapshotIds
     */
    private function generatedSetProblem(array $generated, array $sectionIds, array $snapshotIds): ?string
    {
        $generatedIds = array_map(
            static fn ($entry) => (int) $entry['section_id'],
            $generated,
        );

        foreach ($generatedIds as $sectionId) {
            if (isset($snapshotIds[$sectionId])) {
                return 'generated_section_already_preserved';
            }
        }

        $covered = array_fill_keys($generatedIds, true);

        foreach ($sectionIds as $sectionId) {
            if (! isset($snapshotIds[(int) $sectionId]) && ! isset($covered[(int) $sectionId])) {
                return 'eligible_section_not_generated';
            }
        }

        return null;
    }

    /** 
     * Whether a decoded batch body matches the engine's documented contract and
     * only mentions sections of the requested term. Anything else is an upstream
     * fault: dereferencing it could persist invented schedule data.
     * 
     * @param  array<int, int>  $sectionIds
     */
    private function batchResponseIsValid(mixed $result, string $year, string $semester, array $sectionIds): bool
    {
        if (! is_array($result) || array_is_list($result)) {
            return false;
        }

        if (! is_bool($result['ok'] ?? null)) {
            return false;
        }

        $term = $result['term'] ?? null;

        if (! is_array($term)
            || ($term['academic_year'] ?? null) !== $year
            || ($term['semester_name'] ?? null) !== $semester) {
            return false;
        }

        $sections = $result['sections'] ?? null;

        if (! is_array($sections) || ! array_is_list($sections)) {
            return false;
        }

        if ($result['ok'] === true) {
            $validation = $result['validation'] ?? null;

            if (! is_array($validation) || ($validation['passed'] ?? null) !== true) {
                return false;
            }
        }

        $generated = $result['generated'] ?? [];

        if (! is_array($generated) || ! array_is_list($generated)) {
            return false;
        }

        $seen = [];

        foreach ($generated as $entry) {
            if (! is_array($entry) || ! is_int($entry['section_id'] ?? null)) {
                return false;
            }

            if (! in_array($entry['section_id'], $sectionIds, true) || isset($seen[$entry['section_id']])) {
                return false;
            }

            $seen[$entry['section_id']] = true;
            $sessions = $entry['sessions'] ?? null;

            if (! is_array($sessions) || ! array_is_list($sessions) || $sessions === []) {
                return false;
            }

            foreach ($sessions as $session) {
                if (! is_array($session) || array_is_list($session)) {
                    return false;
                }

                if (! is_int($session['subject_id'] ?? null)
                    || ! is_int($session['faculty_id'] ?? null)
                    || ! is_int($session['room_id'] ?? null)
                    || ! in_array($session['session_type'] ?? null, ['lecture', 'laboratory'], true)
                    || ! is_int($session['day_of_week'] ?? null)
                    || $session['day_of_week'] < 1
                    || $session['day_of_week'] > 7
                    || ! $this->isValidWallClockTime($session['start_time'] ?? null)
                    || ! $this->isValidWallClockTime($session['end_time'] ?? null)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** 
     * Run the engine and persist its result. Only ever called while this term's
     * generation lock is held (see `generate()`), so the constraint snapshot
     * the engine reads and the draft this method writes cannot interleave with
     * another section's generation for the same term.
     */
    private function generateWithEngine(Section $section)
    {
        // Call the Python AI engine. The section's existing draft is left
        // alone until we have a usable result: archiving up front meant a
        // failed or infeasible attempt replaced the draft with nothing, so a
        // failed or infeasible attempt replaced the draft with nothing, so a
        // transient engine outage silently destroyed the admin's work.
        //
        // A connection failure (engine not
        // running, port closed) throws instead of returning a response, so it
        // is handled explicitly: the attempt is logged and reported as 502.
        try {
            // Address, timeout and the bearer token come from the single AI
            // engine client, so no call can reach the engine unauthenticated.
            $response = AiEngineClient::post("/generate-schedule/{$section->id}");
        } catch (UnsafeAiEngineUrl $e) {
            // The configured endpoint is not one the token may travel to (a
            // remote plaintext URL, an unsupported scheme, embedded
            // credentials, ...). Nothing was sent. Report the misconfiguration
            // without repeating the value or the rule detail to the browser.
            return response()->json([
                'error' => 'AI engine endpoint is not securely configured',
            ], 502);
        } catch (\RuntimeException $e) {
            // The shared secret is missing or invalid on this deployment. The
            // engine is unreachable in effect; report that without repeating
            // anything about the credential.
            return response()->json([
                'error' => 'AI engine authentication is not configured',
            ], 502);
        } catch (ConnectionException $e) {
            // Server-side diagnostic only. A fixed message and non-sensitive
            // context preserve operability without repeating the transport
            // text, the endpoint URL or the request itself (SEC-P3-11A).
            Log::warning('AI engine transport failed.', [
                'section_id' => $section->id,
                'failure_type' => 'connection',
                'exception_class' => $e::class,
            ]);

            ScheduleGenerationLog::create([
                'section_id' => $section->id,
                'requested_by' => auth()->id(),
                'status' => 'failure',
                // A transport failure's message is not ours to repeat: cURL
                // text names the internal host, port and request URL, and this
                // row is rendered in Reports -> Generation Logs (SEC-P3-11).
                'message' => 'AI engine unreachable.',
                'unscheduled_sessions' => null,
            ]);

            return response()->json([
                'error' => 'AI engine unreachable',
                'details' => 'The AI engine could not be reached.',
            ], 502);
        }

        if ($response->failed()) {
            // The engine's 4xx responses are data problems the Department Head
            // can actually fix — a section with no subjects assigned, no
            // qualified faculty, no available room. Reporting those as 502
            // "AI engine request failed" claimed the server was broken and hid
            // the one sentence that said what to do, so the engine's own reason
            // is surfaced as 422. A genuine upstream fault still reads as 502.
            // Only the engine's own `detail` sentence is fit to forward. A
            // non-JSON 4xx (an intercepting proxy, say) would otherwise hand its
            // page to the admin, so anything else becomes a generic sentence.
            $engineDetail = $response->json('detail');
            $engineMessage = is_string($engineDetail) && $engineDetail !== ''
                ? $engineDetail
                : 'The AI engine refused this request.';
            $upstreamFault = $response->serverError();

            ScheduleGenerationLog::create([
                'section_id' => $section->id,
                'requested_by' => auth()->id(),
                'status' => 'failure',
                // An upstream fault's body can carry a proxy page, a stack
                // trace or connection detail, so the log keeps the fact and not
                // the text (SEC-P3-11). A 4xx reason is the engine's own
                // controlled sentence and stays useful, so it is kept.
                'message' => $upstreamFault
                    ? 'AI engine request failed.'
                    : $engineMessage,
                'unscheduled_sessions' => null,
            ]);

            if (!$upstreamFault) {
                $reply = response()->json([
                    'message' => $engineMessage,
                    'error' => $engineMessage,
                ], 422);

                // A rate-limited engine (H5) tells the caller how long to wait.
                // The status and body above are unchanged; only a valid value the
                // engine actually sent is forwarded, and never an invented one.
                $retryAfter = AiEngineRetryAfter::header($response);

                if ($retryAfter !== null) {
                    $reply->headers->set('Retry-After', $retryAfter);
                }

                return $reply;
            }

            Log::warning('AI engine upstream failure.', [
                'section_id' => $section->id,
                'failure_type' => 'upstream_server_error',
                'status_code' => $response->status(),
            ]);

            return response()->json([
                'error' => 'AI engine request failed',
                'details' => 'The AI engine could not complete the request.',
            ], 502);
        }

        $result = $response->json();

        // A 200 whose body does not match the engine's documented contract is
        // an upstream fault, not a data problem: dereferencing it would raise an
        // uncontrolled PHP error, and writing a partial draft from it would
        // persist invalid schedule data (SEC-P3-11A). Nothing about the body is
        // repeated to the caller or the generation log.
        if (! $this->engineResponseIsValid($result)) {
            Log::warning('AI engine response validation failed.', [
                'section_id' => $section->id,
                'failure_type' => 'invalid_response',
                'status_code' => $response->status(),
            ]);

            ScheduleGenerationLog::create([
                'section_id' => $section->id,
                'requested_by' => auth()->id(),
                'status' => 'failure',
                'message' => 'AI engine returned an invalid response.',
                'unscheduled_sessions' => null,
            ]);

            return response()->json([
                'error' => 'AI engine request failed',
                'details' => 'The AI engine could not complete the request.',
            ], 502);
        }

        // FEASIBLE means every session was placed but the solver hit its time
        // budget before proving optimality (scheduler.py returns StatusName() once
        // scheduled_count === total), so it is a successful result and must be
        // treated like OPTIMAL/PARTIAL rather than as a failure.
        if (!in_array($result['status'], ['OPTIMAL', 'FEASIBLE', 'PARTIAL'])) {
            // R-001 / R-006: UNKNOWN, INFEASIBLE, MODEL_INVALID and ERROR are
            // all nonpublishable, and each keeps its own status label. None is
            // relabelled as another or persisted as a schedule. When the engine
            // reports an allowlisted raw `solver_status`, preserve it alongside
            // `status` and `message`.
            $failureMessage = $result['message'] ?? match ($result['status']) {
                'INFEASIBLE' => 'No feasible schedule found.',
                'UNKNOWN' => 'The scheduling engine could not determine a schedule within its time budget.',
                'MODEL_INVALID' => 'The scheduling model was rejected as invalid by the solver.',
                default => 'No complete schedule was produced.',
            };

            ScheduleGenerationLog::create([
                'section_id' => $section->id,
                'requested_by' => auth()->id(),
                'status' => 'failure',
                'message' => $failureMessage,
                'unscheduled_sessions' => $result['sessions'] ?? [],
            ]);

            return response()->json(
                $this->buildGenerationFailurePayload($result, $failureMessage),
                422
            );
        }

        $scheduled = array_filter($result['sessions'], fn ($s) => $s['is_scheduled'] === true);
        $unscheduled = array_filter($result['sessions'], fn ($s) => $s['is_scheduled'] === false);

        // The engine is told (through the database) to avoid every other
        // section's live timetable in this term, drafts included. If it could
        // not — an infeasible-but-partial run, a stale engine, a section moved
        // into the term by hand — that shows up here, BEFORE anything is
        // written. A conflicting plan is refused and the section's existing
        // draft is left exactly as it was.
        $conflicts = $this->findGeneratedConflicts($section, $scheduled);
        if (!empty($conflicts)) {
            ScheduleGenerationLog::create([
                'section_id' => $section->id,
                'requested_by' => auth()->id(),
                'status' => 'failure',
                'message' => 'Generated schedule conflicts with another section in this term.',
                'unscheduled_sessions' => array_values($unscheduled),
            ]);

            return response()->json([
                'message' => 'Generated schedule conflicts with another section in this term.',
                'conflicts' => $conflicts,
            ], 422);
        }

        // Replace the draft atomically. Archiving the previous draft, creating
        // its replacement and inserting the replacement's sessions are one
        // unit: if any step fails the transaction rolls back, so a half-written
        // schedule can never be left behind and the previous draft survives.
        // The archive stays inside the transaction for the same reason —
        // archiving first and failing afterwards would destroy the admin's
        // draft with nothing to show for it.
        $schedule = DB::transaction(function () use ($section, $scheduled) {
            Schedule::where('section_id', $section->id)
                ->where('status', 'draft')
                ->update(['status' => 'archived']);

            $schedule = Schedule::create([
                'section_id' => $section->id,
                'status' => 'draft',
                // Stamped from the application clock rather than left to the
                // column's CURRENT_TIMESTAMP default, so generated_at records
                // the same instant as created_at whichever timezone the
                // database server is configured for.
                'generated_at' => now(),
            ]);

            foreach ($scheduled as $session) {
                ScheduleSession::create([
                    'schedule_id' => $schedule->id,
                    'subject_id' => $session['subject_id'],
                    'faculty_id' => $session['faculty_id'],
                    'room_id' => $session['room_id'],
                    'session_type' => $session['session_type'],
                    'day_of_week' => $session['day_of_week'],
                    // Canonical wall-clock HH:MM strings are required by engineResponseIsValid().
                    'start_time' => $session['start_time'],
                    'end_time' => $session['end_time'],
                ]);
            }

            return $schedule;
        });

        // Name the affected subjects in the message so the log reads as a
        // sentence ("GE 1, TPC 311") rather than an anonymous count. The
        // per-session reasons are stored alongside and shown in Reports.
        $message = 'All sessions scheduled successfully.';
        if (count($unscheduled) > 0) {
            $codes = collect($unscheduled)
                ->pluck('subject_id')
                ->filter()
                ->unique()
                ->values();
            $names = Subject::whereIn('id', $codes)->pluck('code', 'id');
            $labels = $codes
                ->map(fn ($id) => $names[$id] ?? "Subject #{$id}")
                ->unique()
                ->implode(', ');

            $message = count($unscheduled) . ' session(s) could not be scheduled: ' . $labels . '.';
        }

        ScheduleGenerationLog::create([
            'section_id' => $section->id,
            'requested_by' => auth()->id(),
            'status' => strtolower($result['status']),
            'message' => $message,
            'unscheduled_sessions' => array_values($unscheduled),
        ]);

        return response()->json([
            'schedule_id' => $schedule->id,
            'status' => $result['status'],
            'is_partial' => $result['status'] === 'PARTIAL',
            'sessions' => $schedule->sessions()->with(['subject', 'faculty', 'room'])->get(),
            'unscheduled' => array_values($unscheduled),
        ]);
    }

    /**
     * Explicit allowlist of raw CP-SAT solver_status values accepted from the
     * AI engine (R-006 Option A).
     *
     * @var list<string>
     */
    private const VALID_SOLVER_STATUSES = [
        'OPTIMAL',
        'FEASIBLE',
        'INFEASIBLE',
        'UNKNOWN',
        'MODEL_INVALID',
    ];

    /**
     * Whether a raw `solver_status` value matches the CP-SAT allowlist.
     */
    private function isValidSolverStatus(mixed $value): bool
    {
        return is_string($value) && in_array($value, self::VALID_SOLVER_STATUSES, true);
    }

    /**
     * Build the single-section 422 failure payload, preserving `solver_status`
     * only when present and allowlisted (omitted for older engine responses).
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function buildGenerationFailurePayload(array $result, string $failureMessage): array
    {
        $payload = [
            'status' => $result['status'],
            'message' => $failureMessage,
        ];

        $solverStatus = $result['solver_status'] ?? null;
        if ($this->isValidSolverStatus($solverStatus)) {
            $payload['solver_status'] = $solverStatus;
        }

        return $payload;
    }

    /** 
     * Whether a decoded 200 body matches the AI engine's documented contract.
     * 
     * `generate_schedule_for_section` returns:
     *   {"status": "OPTIMAL"|"FEASIBLE"|"PARTIAL"|"INFEASIBLE"|"UNKNOWN"|"MODEL_INVALID"|"ERROR",
     *    "message": string|null,
     *    "solver_status": "OPTIMAL"|"FEASIBLE"|"INFEASIBLE"|"UNKNOWN"|"MODEL_INVALID"|null (optional),
     *    "sessions": [ {"subject_id": int, "session_type": string,
     *                   "is_scheduled": bool, <placement or reason>}, ... ]}
     * 
     * A placed session also carries day_of_week, room_id, faculty_id and
     * canonical wall-clock start_time / end_time strings in HH:MM (00:00–23:59)
     * format; an unplaced one carries a reason. Extra keys (such as whole-hour
     * projections) are accepted, so a future additive field is not rejected,
     * and `message` and `solver_status` may be null or omitted. A non-JSON body,
     * `null`, a scalar, a missing field or a field of the wrong type or format
     * is refused here rather than dereferenced later.
     */
    private function engineResponseIsValid(mixed $result): bool
    {
        if (! is_array($result) || array_is_list($result)) {
            return false;
        }

        $status = $result['status'] ?? null;

        if (! is_string($status) || ! in_array(
            $status,
            ['OPTIMAL', 'FEASIBLE', 'PARTIAL', 'INFEASIBLE', 'ERROR', 'UNKNOWN', 'MODEL_INVALID'],
            true,
        )) {
            return false;
        }

        if (array_key_exists('solver_status', $result)
            && $result['solver_status'] !== null
            && ! $this->isValidSolverStatus($result['solver_status'])) {
            return false;
        }

        $message = $result['message'] ?? null;

        if ($message !== null && ! is_string($message)) {
            return false;
        }

        $sessions = $result['sessions'] ?? null;

        if (! is_array($sessions) || ! array_is_list($sessions)) {
            return false;
        }

        foreach ($sessions as $session) {
            if (! is_array($session) || array_is_list($session)) {
                return false;
            }

            if (! is_int($session['subject_id'] ?? null)
                || ! is_string($session['session_type'] ?? null)
                || ! is_bool($session['is_scheduled'] ?? null)) {
                return false;
            }

            if ($session['is_scheduled'] !== true) {
                continue;
            }

            // Placed sessions must provide canonical HH:MM strings so half-hour
            // boundaries and exact durations are preserved without fallback.
            if (! is_int($session['day_of_week'] ?? null)
                || ! is_int($session['room_id'] ?? null)
                || ! is_int($session['faculty_id'] ?? null)
                || ! $this->isValidWallClockTime($session['start_time'] ?? null)
                || ! $this->isValidWallClockTime($session['end_time'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate a canonical wall-clock time string in 24-hour HH:MM format (00:00–23:59).
     */
    private function isValidWallClockTime(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $value) === 1;
    }

    /** 
     * Whether a generated plan clashes with another section's live timetable
     * in the same academic term — draft, approved and published alike.
     * 
     * Drafts are deliberately included. A sibling draft is a booking someone is
     * actively planning, and it is exactly what the engine was just asked to
     * avoid; this is the check that notices if it did not. The target section
     * is excluded, so regenerating a section is never measured against the draft
     * it is about to replace.
     * 
     * @param  array  $scheduled  The engine's scheduled sessions (raw engine shape).
     * @return array<string>     Human-readable clash descriptions, or an empty array.
     */
    private function findGeneratedConflicts(Section $section, array $scheduled): array
    {
        $external = ScheduleSession::with(['schedule.section', 'room'])
            ->whereHas('schedule', function ($q) use ($section) {
                $q->where('section_id', '!=', $section->id)
                  ->whereIn('status', ['draft', 'approved', 'published'])
                  ->whereHas('section', function ($s) use ($section) {
                      $s->where('academic_year', $section->academic_year)
                        ->where('semester_name', $section->semester_name);
                  });
            })
            ->get();

        return $this->detectGeneratedConflicts($scheduled, $external);
    }

    /**
     * Compare generated candidate sessions against sibling live sessions and
     * build human-readable conflict descriptions.
     *
     * @param  array<int, array<string, mixed>>  $scheduled
     * @param  iterable<object>  $external
     * @return array<int, string>
     */
    private function detectGeneratedConflicts(array $scheduled, iterable $external): array
    {
        $conflicts = [];

        foreach ($scheduled as $candidate) {
            $cStart = substr($candidate['start_time'], 0, 5);
            $cEnd = substr($candidate['end_time'], 0, 5);

            foreach ($external as $other) {
                if ((int) $candidate['day_of_week'] !== (int) $other->day_of_week) {
                    continue;
                }

                // Both sides are reduced to HH:MM before comparing. Comparing a
                // stored 'HH:MM:SS' with an engine 'HH:MM' would make two
                // sessions that merely touch look like an overlap, because
                // '09:00' < '09:00:00' is true as a string.
                $oStart = substr($other->start_time, 0, 5);
                $oEnd = substr($other->end_time, 0, 5);
                if (!($cStart < $oEnd && $oStart < $cEnd)) {
                    continue;
                }

                $otherSection = $other->schedule?->section?->name ?? "schedule #{$other->schedule_id}";

                if ((int) $candidate['faculty_id'] === (int) $other->faculty_id) {
                    $conflicts[] = "Faculty is already teaching day {$other->day_of_week} "
                        . $this->twelveHourRange($oStart, $oEnd)
                        . " in section {$otherSection} (schedule #{$other->schedule_id}).";
                }

                if ((int) $candidate['room_id'] === (int) $other->room_id) {
                    $roomName = $other->room->name ?? "room #{$other->room_id}";
                    $conflicts[] = "Room '{$roomName}' is already booked day {$other->day_of_week} "
                        . $this->twelveHourRange($oStart, $oEnd) . " in section {$otherSection} (schedule #{$other->schedule_id}).";
                }
            }
        }

        return array_values(array_unique($conflicts));
    }
}