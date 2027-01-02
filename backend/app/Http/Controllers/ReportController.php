<?php

namespace App\Http\Controllers;

use App\Models\Faculty;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\ScheduleSession;
use App\Models\ScheduleGenerationLog;
use App\Models\Section;
use App\Models\Subject;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use App\Http\Controllers\Concerns\WorkloadMerging;

class ReportController extends Controller
{
    use WorkloadMerging;

    /**
     * Resolve optional (academic_year, semester_name) query filters.
     *
     * Accepts either neither parameter (unfiltered) or both non-empty strings
     * (single-term filter). Partial or blank combinations return HTTP 422
     * instead of silently falling back to cross-term aggregation.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveTermFilter(Request $request): array
    {
        $hasAcademicYear = $request->query->has('academic_year');
        $hasSemesterName = $request->query->has('semester_name');

        if (! $hasAcademicYear && ! $hasSemesterName) {
            return [null, null];
        }

        $validated = $request->validate([
            'academic_year' => ['required', 'string'],
            'semester_name' => ['required', 'string'],
        ]);

        $academicYear = trim($validated['academic_year']);
        $semesterName = trim($validated['semester_name']);

        $errors = [];
        if ($academicYear === '') {
            $errors['academic_year'] = ['The academic year field is required when filtering by term.'];
        }
        if ($semesterName === '') {
            $errors['semester_name'] = ['The semester name field is required when filtering by term.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$academicYear, $semesterName];
    }

    /**
     * Deterministic sort key for academic terms: academic year ascending, then
     * standard semester progression (1st -> 2nd -> 3rd -> Summer -> lexical).
     *
     * @return array{0: string, 1: int, 2: string}
     */
    private function termSortKey(string $academicYear, string $semesterName): array
    {
        $normalized = strtolower(trim($semesterName));
        $rank = match ($normalized) {
            '1st semester', 'first semester' => 1,
            '2nd semester', 'second semester' => 2,
            '3rd semester', 'third semester' => 3,
            'summer', 'summer term', 'midyear', 'midyear term' => 4,
            default => 5,
        };

        return [trim($academicYear), $rank, $normalized];
    }

    /**
     * Build one standardized faculty-term workload row.
     *
     * @return array<string, mixed>
     */
    private function buildWorkloadRow(
        Faculty $faculty,
        ?string $academicYear,
        ?string $semesterName,
        float $uniqueTotalHours
    ): array {
        $maxLoad = $faculty->max_teaching_load;

        return [
            'faculty_id' => $faculty->id,
            'name' => $faculty->display_name,
            'faculty_type' => $faculty->faculty_type,
            'assigned_hours' => round($uniqueTotalHours, 1),
            'max_teaching_load' => $maxLoad,
            'utilization_percent' => $maxLoad > 0
                ? round(($uniqueTotalHours / $maxLoad) * 100, 1)
                : null,
            'subjects' => $faculty->subjects->pluck('code')->values(),
            'academic_year' => $academicYear,
            'semester_name' => $semesterName,
        ];
    }

    public function facultyWorkload(Request $request)
    {
        [$academicYear, $semesterName] = $this->resolveTermFilter($request);

        // Fetch all applicable published sessions once with their section term
        // metadata eager-loaded so every faculty-term calculation is isolated
        // to its own (academic_year, semester_name) collection.
        $publishedSessionsByFaculty = ScheduleSession::with('schedule.section')
            ->whereHas('schedule', function ($q) use ($academicYear, $semesterName) {
                $q->where('status', 'published');

                if ($academicYear !== null && $semesterName !== null) {
                    $q->whereHas('section', function ($sectionQuery) use ($academicYear, $semesterName) {
                        $sectionQuery->where('academic_year', $academicYear)
                            ->where('semester_name', $semesterName);
                    });
                }
            })
            ->get()
            ->groupBy('faculty_id');

        // Eager-load subjects and user: without this, reading them per row
        // would fire one query per faculty member.
        $faculties = Faculty::with(['subjects', 'user'])
            ->orderBy('id')
            ->get()
            ->flatMap(function (Faculty $faculty) use ($publishedSessionsByFaculty, $academicYear, $semesterName) {
                $facultySessions = $publishedSessionsByFaculty
                    ->get($faculty->id, collect())
                    ->filter(function (ScheduleSession $session) {
                        $section = $session->schedule?->section;

                        return $section !== null
                            && trim((string) $section->academic_year) !== ''
                            && trim((string) $section->semester_name) !== '';
                    });

                // Filtered request: evaluate the requested term independently,
                // returning 0h for faculty with no published work in that term.
                if ($academicYear !== null && $semesterName !== null) {
                    $termKey = $this->formatWorkloadTermKey($academicYear, $semesterName);
                    $uniqueTotalMinutes = $this->mergedMinutesByDay($facultySessions, $termKey);

                    return [$this->buildWorkloadRow($faculty, $academicYear, $semesterName, $uniqueTotalMinutes / 60)];
                }

                // Unfiltered request: a faculty member with no published work in
                // any term still appears once on the roster with zero hours.
                if ($facultySessions->isEmpty()) {
                    return [$this->buildWorkloadRow($faculty, null, null, 0.0)];
                }

                // Group each faculty member's published sessions by complete
                // academic term identity so sessions from different terms are
                // never merged or combined against the 24-hour per-term cap.
                $termGroups = $facultySessions
                    ->groupBy(function (ScheduleSession $session) {
                        $section = $session->schedule->section;

                        return $this->formatWorkloadTermKey($section->academic_year, $section->semester_name);
                    })
                    ->sortKeysUsing(function (string $keyA, string $keyB) {
                        [$yearA, $semA] = explode('::', $keyA, 2);
                        [$yearB, $semB] = explode('::', $keyB, 2);

                        return $this->termSortKey($yearA, $semA) <=> $this->termSortKey($yearB, $semB);
                    });

                return $termGroups->map(function ($termSessions, string $termKey) use ($faculty) {
                    [$termAcademicYear, $termSemesterName] = explode('::', $termKey, 2);
                    $uniqueTotalMinutes = $this->mergedMinutesByDay($termSessions, $termKey);

                    return $this->buildWorkloadRow(
                        $faculty,
                        $termAcademicYear,
                        $termSemesterName,
                        $uniqueTotalMinutes / 60
                    );
                })->values()->all();
            })
            ->values();

        return response()->json($faculties);
    }

    public function roomUtilization()
    {
        $rooms = Room::all()->map(function ($room) {
            $hours = ScheduleSession::where('room_id', $room->id)
                ->whereHas('schedule', fn ($q) => $q->where('status', 'published'))
                ->get()
                ->sum(fn ($session) => (
                    strtotime($session->end_time) - strtotime($session->start_time)
                ) / 3600);

            return [
                'room_id' => $room->id,
                'name' => $room->name,
                'type' => $room->type,
                'capacity' => $room->capacity,
                'booked_hours_per_week' => round($hours, 1),
            ];
        });

        return response()->json($rooms);
    }

    public function conflicts(Request $request)
    {
        $logs = ScheduleGenerationLog::with(['section', 'requestedBy'])
            ->orderByDesc('created_at')
            ->get();

        // Resolve every subject the logs refer to once, so the admin sees
        // "GE 1 - Physics (Lecture)" instead of a bare subject_id. Done here
        // rather than in the solver: naming subjects is presentation, and it
        // also repairs logs written before this change.
        $subjectIds = $logs
            ->flatMap(fn ($log) => collect($log->unscheduled_sessions ?? [])->pluck('subject_id'))
            ->filter()
            ->unique()
            ->values();

        $subjects = Subject::whereIn('id', $subjectIds)->get()->keyBy('id');

        return response()->json(
            $logs->map(function ($log) use ($subjects) {
                $unscheduled = collect($log->unscheduled_sessions ?? [])
                    ->map(function ($session) use ($subjects) {
                        // Legacy rows may hold a plain string; leave those alone.
                        if (! is_array($session)) {
                            return $session;
                        }

                        $subject = $subjects->get($session['subject_id'] ?? null);

                        return array_merge($session, [
                            'subject_code' => $subject->code ?? null,
                            'subject_title' => $subject->title ?? null,
                        ]);
                    })
                    ->values();

                return [
                    'id' => $log->id,
                    'section' => $log->section->name ?? 'Unknown',
                    'status' => $log->status,
                    'message' => $log->message,
                    'unscheduled_sessions' => $unscheduled,
                    'requested_by' => $log->requestedBy->name ?? 'Unknown',
                    'created_at' => $log->created_at,
                ];
            })
        );
    }

    /**
     * Clear the generation-log history. Admin only (route middleware).
     * DELETE /api/reports/conflicts
     *
     * The history is an audit convenience, not the timetable itself, so it can
     * be wiped without touching any schedule, session, or master data.
     */
    public function clearGenerationLogs()
    {
        $deleted = ScheduleGenerationLog::query()->delete();

        return response()->json([
            'message' => "Cleared {$deleted} generation log(s).",
            'deleted' => $deleted,
        ]);
    }

    /**
     * Schedule Status Overview — count of schedules per status.
     */
    public function scheduleStatusOverview()
    {
        $statuses = Schedule::selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->get();

        $total = $statuses->sum('count');

        return response()->json([
            'statuses' => $statuses,
            'total' => $total,
        ]);
    }

    /**
     * Faculty Schedule — every PUBLISHED session taught by one faculty member,
     * with the section, room and times needed to print a personal schedule.
     *
     * GET /api/reports/faculty/{faculty}/schedule
     *
     * Only published schedules are included: a draft is still editable and an
     * approved one is not yet the timetable students and faculty are given, so
     * handing either out would distribute something that can still change.
     */
    public function facultySchedule(Faculty $faculty, Request $request)
    {
        [$academicYear, $semesterName] = $this->resolveTermFilter($request);

        $sessionModels = ScheduleSession::with(['subject', 'room', 'schedule.section'])
            ->where('faculty_id', $faculty->id)
            ->whereHas('schedule', function ($q) use ($academicYear, $semesterName) {
                $q->where('status', 'published');

                if ($academicYear !== null && $semesterName !== null) {
                    $q->whereHas('section', function ($s) use ($academicYear, $semesterName) {
                        $s->where('academic_year', $academicYear)
                            ->where('semester_name', $semesterName);
                    });
                }
            })
            ->get()
            ->sortBy([
                ['day_of_week', 'asc'],
                ['start_time', 'asc'],
                ['end_time', 'asc'],
                ['id', 'asc'],
            ])
            ->values();

        $formatSession = function (ScheduleSession $session): array {
            $section = $session->schedule->section ?? null;
            $durationMinutes = max(0, $this->minutes($session->end_time) - $this->minutes($session->start_time));

            return [
                'id' => $session->id,
                'day_of_week' => (int) $session->day_of_week,
                'start_time' => substr((string) $session->start_time, 0, 5),
                'end_time' => substr((string) $session->end_time, 0, 5),
                'session_type' => $session->session_type,
                'subject_code' => $session->subject->code ?? '—',
                'subject_title' => $session->subject->title ?? '',
                'room' => $session->room->name ?? '—',
                'section' => $section->name ?? '—',
                'section_year_level' => $section->year_level ?? null,
                'semester_name' => $section->semester_name ?? null,
                'academic_year' => $section->academic_year ?? null,
                'hours' => round($durationMinutes / 60, 1),
            ];
        };

        $sessions = $sessionModels->map($formatSession)->values();

        $perDay = [];
        foreach ($sessions as $s) {
            $perDay[$s['day_of_week']] = round(($perDay[$s['day_of_week']] ?? 0) + $s['hours'], 1);
        }

        // Group sessions by complete academic term identity and compute each
        // term's workload with the exact same WorkloadMerging logic used by
        // facultyWorkload() and publish-time enforcement.
        $terms = $sessionModels
            ->filter(function (ScheduleSession $session) {
                $section = $session->schedule?->section;

                return $section !== null
                    && trim((string) $section->academic_year) !== ''
                    && trim((string) $section->semester_name) !== '';
            })
            ->groupBy(function (ScheduleSession $session) {
                $section = $session->schedule->section;

                return $this->formatWorkloadTermKey($section->academic_year, $section->semester_name);
            })
            ->sortKeysUsing(function (string $keyA, string $keyB) {
                [$yearA, $semA] = explode('::', $keyA, 2);
                [$yearB, $semB] = explode('::', $keyB, 2);

                return $this->termSortKey($yearA, $semA) <=> $this->termSortKey($yearB, $semB);
            })
            ->map(function ($termModels, string $termKey) use ($faculty, $formatSession) {
                [$termAcademicYear, $termSemesterName] = explode('::', $termKey, 2);
                $termSessions = $termModels->map($formatSession)->values();
                $mergedHours = $this->mergedMinutesByDay($termModels, $termKey) / 60;
                $sessionHours = $termSessions->sum('hours');

                $termPerDay = [];
                foreach ($termSessions as $s) {
                    $termPerDay[$s['day_of_week']] = round(($termPerDay[$s['day_of_week']] ?? 0) + $s['hours'], 1);
                }

                return [
                    'academic_year' => $termAcademicYear,
                    'semester_name' => $termSemesterName,
                    'assigned_hours' => round($mergedHours, 1),
                    'session_hours' => round($sessionHours, 1),
                    'max_teaching_load' => $faculty->max_teaching_load,
                    'utilization_percent' => $faculty->max_teaching_load > 0
                        ? round(($mergedHours / $faculty->max_teaching_load) * 100, 1)
                        : null,
                    'hours_per_day' => $termPerDay,
                    'distinct_sections' => $termSessions->pluck('section')->unique()->values(),
                    'sessions' => $termSessions,
                ];
            })
            ->values();

        return response()->json([
            'faculty' => [
                'id' => $faculty->id,
                'name' => $faculty->display_name,
                'faculty_type' => $faculty->faculty_type,
                'max_teaching_load' => $faculty->max_teaching_load,
            ],
            'sessions' => $sessions,
            'terms' => $terms,
            'total_hours' => round($sessions->sum('hours'), 1),
            'hours_per_day' => $perDay,
            'distinct_sections' => $sessions->pluck('section')->unique()->values(),
            'academic_year' => $academicYear,
            'semester_name' => $semesterName,
        ]);
    }

    /**
     * Section Summary — total sessions, hours, and faculty count per section.
     */
    public function sectionSummary()
    {
        $sections = Section::with('subjects')->get()->map(function ($section) {
            $sessions = ScheduleSession::whereHas('schedule', function ($q) use ($section) {
                $q->where('section_id', $section->id)
                  ->where('status', 'published');
            })->get();

            $totalSessions = $sessions->count();

            $totalHours = $sessions->sum(fn ($session) => (
                (strtotime($session->end_time) - strtotime($session->start_time)) / 3600
            ));

            $facultyCount = $sessions->pluck('faculty_id')->unique()->count();

            return [
                'section_id' => $section->id,
                'name' => $section->name,
                'year_level' => $section->year_level,
                'academic_year' => $section->academic_year,
                'semester_name' => $section->semester_name,
                'total_sessions' => $totalSessions,
                'total_hours' => round($totalHours, 1),
                'faculty_count' => $facultyCount,
                'subjects_count' => $section->subjects->count(),
            ];
        });

        return response()->json($sections);
    }

    /**
     * Provides reporting endpoints:
     * - facultyWorkload(): calculate published workload per faculty
     * - facultySchedule(): one faculty member's published sessions, for printing
     * - roomUtilization(): calculate weekly booked hours per room
     * - conflicts(): list schedule generation logs and unscheduled session reasons
     */
}
