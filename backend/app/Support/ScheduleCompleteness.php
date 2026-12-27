<?php

namespace App\Support;

use App\Models\Schedule;
use App\Models\ScheduleSession;
use App\Models\Section;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;

/**
 * R-001 — independent completeness gate for schedule approval and publication.
 *
 * A solver status (OPTIMAL, FEASIBLE, PARTIAL) is not proof that every required
 * meeting of the section was placed. The authority is the application data
 * model: each section_subjects row contributes one required lecture meeting when
 * lecture_hours > 0 and one required laboratory meeting when lab_hours > 0.
 * The identity of a required meeting is therefore (subject_id, session_type).
 * Lecture and laboratory are separate budgets, so a lecture can never stand in
 * for a missing laboratory.
 *
 * A meeting may be split into several non-overlapping rows (the session editor
 * supports that), so coverage is measured by total minutes for the identity,
 * rejecting missing, over-limit/duplicated, overlapping, unexpected, malformed
 * and unverifiable assignments. Empty sections (no subjects assigned) are
 * complete only when they also have no assignments.
 */
final class ScheduleCompleteness
{
    /** The meeting types a subject can require, mapped to its hour column. */
    public const REQUIRED_TYPES = [
        'lecture' => 'lecture_hours',
        'laboratory' => 'lab_hours',
    ];

    /** The solver's scheduling granularity (ai-engine/solver/time_slots.py). */
    private const SLOT_MINUTES = 30;

    /**
     * @return array{ok: bool, problems: list<string>}
     */
    public static function inspect(Schedule $schedule): array
    {
        $problems = [];

        $section = Section::query()->find($schedule->section_id);

        if ($section === null) {
            return [
                'ok' => false,
                'problems' => ['The schedule is not attached to a section, so its required meetings cannot be verified.'],
            ];
        }

        $subjectIds = DB::table('section_subjects')
            ->where('section_id', $section->id)
            ->pluck('subject_id')
            ->map(static fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $subjects = Subject::query()->whereIn('id', $subjectIds)->get()->keyBy('id');

        $required = [];

        foreach ($subjectIds as $subjectId) {
            $subject = $subjects[$subjectId] ?? null;

            if ($subject === null) {
                $problems[] = "Subject #{$subjectId} is assigned to this section but no longer exists; its required meetings cannot be verified.";
                continue;
            }

            if (($reason = $subject->assignmentConflictReason($section)) !== null) {
                $problems[] = $reason;
            }

            foreach (self::REQUIRED_TYPES as $type => $column) {
                $hours = $subject->{$column};

                if ($hours === null || ! is_numeric($hours) || (int) $hours < 0) {
                    $problems[] = "Subject {$subject->code} has invalid {$column}; its required meetings cannot be verified.";
                    continue;
                }

                if ((int) $hours === 0) {
                    continue;
                }

                if ($type === 'laboratory' && empty($subject->lab_room_type)) {
                    $problems[] = "Subject {$subject->code} requires a laboratory meeting but has no laboratory room type; the required meeting cannot be verified.";
                    continue;
                }

                $required[$subjectId.'|'.$type] = [
                    'subject_id' => $subjectId,
                    'session_type' => $type,
                    'subject' => $subject,
                    'minutes' => (int) $hours * 60,
                ];
            }
        }

        $sessions = ScheduleSession::query()
            ->where('schedule_id', $schedule->id)
            ->orderBy('id')
            ->get();

        $sessionSubjects = Subject::query()
            ->whereIn('id', $sessions->pluck('subject_id')->map(static fn ($id) => (int) $id)->unique()->values()->all())
            ->get()
            ->keyBy('id');

        $covered = [];

        foreach ($sessions as $session) {
            $label = 'Session #'.$session->id;
            $subjectId = (int) $session->subject_id;
            $type = (string) $session->session_type;
            $subject = $sessionSubjects[$subjectId] ?? null;

            if (! isset(self::REQUIRED_TYPES[$type])) {
                $problems[] = "{$label} has an unknown session type '{$type}'.";
                continue;
            }

            if ($subject === null) {
                $problems[] = "{$label} refers to a subject that does not exist.";
                continue;
            }

            $key = $subjectId.'|'.$type;

            if (! isset($required[$key])) {
                $problems[] = "{$label} is an unexpected assignment: {$subject->code} does not require a {$type} meeting for this section.";
                continue;
            }

            if ($session->faculty_id === null || $session->room_id === null) {
                $problems[] = "{$label} has no faculty or room assignment.";
                continue;
            }

            $shape = self::durationMinutes($session);

            if ($shape === null) {
                $problems[] = "{$label} has invalid day or time values and cannot be verified.";
                continue;
            }

            $day = $shape['day'];
            $start = $shape['start'];
            $end = $shape['end'];

            foreach ($covered[$key]['intervals'][$day] ?? [] as [$existingStart, $existingEnd]) {
                if ($start < $existingEnd && $existingStart < $end) {
                    $problems[] = "{$label} overlaps another {$type} meeting for {$subject->code}; the required meeting is duplicated.";
                    continue 2;
                }
            }

            $covered[$key]['minutes'] = ($covered[$key]['minutes'] ?? 0) + $shape['minutes'];
            $covered[$key]['intervals'][$day][] = [$start, $end];
        }

        foreach ($required as $key => $need) {
            $code = $need['subject']->code;
            $type = $need['session_type'];
            $requiredMinutes = $need['minutes'];
            $scheduledMinutes = $covered[$key]['minutes'] ?? 0;

            if ($scheduledMinutes === 0) {
                $problems[] = "Missing required {$type} meeting for {$code}.";
            } elseif ($scheduledMinutes < $requiredMinutes) {
                $problems[] = "The required {$type} meeting for {$code} is incomplete: "
                    .self::hours($scheduledMinutes).' scheduled of '.self::hours($requiredMinutes).' required.';
            } elseif ($scheduledMinutes > $requiredMinutes) {
                $problems[] = "The {$type} meetings for {$code} are duplicated or over-scheduled: "
                    .self::hours($scheduledMinutes).' scheduled of '.self::hours($requiredMinutes).' required.';
            }
        }

        return [
            'ok' => $problems === [],
            'problems' => array_values(array_unique($problems)),
        ];
    }

    /**
     * @return array{day: int, start: string, end: string, minutes: int}|null
     */
    private static function durationMinutes(ScheduleSession $session): ?array
    {
        $rawDay = $session->day_of_week;

        if ($rawDay === null || ! is_numeric($rawDay)) {
            return null;
        }

        $day = (int) $rawDay;

        if ($day < 1 || $day > 7) {
            return null;
        }

        $start = substr((string) $session->start_time, 0, 5);
        $end = substr((string) $session->end_time, 0, 5);

        if (! self::isWallClock($start) || ! self::isWallClock($end)) {
            return null;
        }

        $startMinutes = self::toMinutes($start);
        $endMinutes = self::toMinutes($end);

        if ($startMinutes === null || $endMinutes === null || $endMinutes <= $startMinutes) {
            return null;
        }

        $duration = $endMinutes - $startMinutes;

        if ($duration % self::SLOT_MINUTES !== 0) {
            return null;
        }

        return [
            'day' => $day,
            'start' => $start,
            'end' => $end,
            'minutes' => $duration,
        ];
    }

    private static function isWallClock(string $value): bool
    {
        return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }

    private static function toMinutes(string $value): ?int
    {
        $parts = explode(':', $value);

        if (count($parts) !== 2) {
            return null;
        }

        return ((int) $parts[0]) * 60 + (int) $parts[1];
    }

    private static function hours(int $minutes): string
    {
        $hours = $minutes / 60;

        return rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.').'h';
    }
}
