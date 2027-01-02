<?php

namespace App\Http\Controllers\Concerns;

/**
 * Shared interval-merging logic used by ReportController and
 * ScheduleApprovalController to calculate a faculty member's weekly
 * teaching hours from published schedule sessions. Both sides must
 * produce identical results so the report and the publish-time load
 * guard compare like-with-like.
 */
trait WorkloadMerging
{
    /** Minutes past midnight for `HH:MM` or `HH:MM:SS`. */
    private function minutes(?string $time): int
    {
        [$hours, $minutes] = array_pad(explode(':', substr((string) $time, 0, 5)), 2, '0');

        return ((int) $hours) * 60 + (int) $minutes;
    }

    /**
     * Build a canonical, complete academic-term key (`academic_year::semester_name`).
     *
     * Rejects blank or partial term identities so callers cannot silently
     * collapse sessions from different terms into one merge bucket.
     */
    private function formatWorkloadTermKey(?string $academicYear, ?string $semesterName): string
    {
        $year = trim((string) $academicYear);
        $semester = trim((string) $semesterName);

        if ($year === '' || $semester === '') {
            throw new \InvalidArgumentException(
                'Workload merging requires both academic_year and semester_name.'
            );
        }

        return "{$year}::{$semester}";
    }

    /**
     * Validate a canonical term key (`academic_year::semester_name`) and return
     * its normalized form.
     */
    private function normalizeWorkloadTermKey(string $termKey): string
    {
        $parts = explode('::', $termKey, 2);

        if (count($parts) !== 2) {
            throw new \InvalidArgumentException(
                'Workload term key must specify both academic_year and semester_name as "academic_year::semester_name".'
            );
        }

        return $this->formatWorkloadTermKey($parts[0], $parts[1]);
    }

    /**
     * Extract a session's term key only when term metadata is already present
     * on the object or via an eager-loaded schedule.section relation.
     */
    private function extractLoadedSessionTermKey(object $session): ?string
    {
        if (isset($session->academic_year, $session->semester_name)) {
            return $this->formatWorkloadTermKey(
                (string) $session->academic_year,
                (string) $session->semester_name
            );
        }

        if (method_exists($session, 'relationLoaded') && $session->relationLoaded('schedule')) {
            $schedule = $session->schedule;
            if ($schedule && method_exists($schedule, 'relationLoaded') && $schedule->relationLoaded('section')) {
                $section = $schedule->section;
                if ($section !== null) {
                    return $this->formatWorkloadTermKey($section->academic_year, $section->semester_name);
                }
            }
        }

        return null;
    }

    /** Total unique occupied minutes once overlapping or adjacent intervals on
     * the same weekday are merged. Weekdays stay separate: a Monday meeting
     * does not shorten Tuesday. Different terms stay separate: sessions from
     * different academic terms are never merged even if they fall on the same
     * weekday and hour.
     *
     * @param  iterable<int, object{day_of_week: int|string, start_time: ?string, end_time: ?string}>  $sessions
     * @param  string  $termKey  Complete term key (`academic_year::semester_name`).
     *            Intervals are keyed by (day_of_week, termKey) so sessions from
     *            different terms are never merged into one another. Required —
     *            blank, partial, or mismatched-term calls throw InvalidArgumentException.
     */
    private function mergedMinutesByDay(iterable $sessions, string $termKey): int
    {
        $normalizedTermKey = $this->normalizeWorkloadTermKey($termKey);

        // Build intervals per (day of week, term) key so that sessions from
        // different terms are never merged even when they fall on the same
        // weekday and hour. Weekdays stay separate: a Monday meeting does
        // not shorten Tuesday.
        $intervalsByDayTerm = [];

        foreach ($sessions as $session) {
            $sessionTermKey = $this->extractLoadedSessionTermKey($session);
            if ($sessionTermKey !== null && $sessionTermKey !== $normalizedTermKey) {
                throw new \InvalidArgumentException(
                    "Cross-term workload merge refused: session belongs to '{$sessionTermKey}', expected '{$normalizedTermKey}'."
                );
            }

            $day = (int) $session->day_of_week;
            $start = $this->minutes($session->start_time);
            $end = $this->minutes($session->end_time);

            // A weekday outside 1–7 or a pair that does not move forward
            // occupies no measurable time.
            if ($day < 1 || $day > 7 || $end <= $start) {
                continue;
            }

            // Use (day, normalizedTermKey) as the merge key so sessions from
            // different terms occupy separate buckets even on the same weekday.
            $key = "{$day}|{$normalizedTermKey}";
            $intervalsByDayTerm[$key][] = [$start, $end];
        }

        // Merge overlapping/adjacent intervals for each (day, term) key so
        // simultaneous sessions are not double-counted. Weekdays stay separate:
        // a Monday meeting does not shorten Tuesday.
        $totalMinutes = 0;

        foreach ($intervalsByDayTerm as $intervals) {
            usort($intervals, fn ($a, $b) => $a[0] <=> $b[0]);

            $merged = [];

            foreach ($intervals as [$start, $end]) {
                if (empty($merged)) {
                    $merged[] = [$start, $end];
                    continue;
                }

                $last = count($merged) - 1;

                if ($start <= $merged[$last][1]) {
                    $merged[$last][1] = max($merged[$last][1], $end);
                } else {
                    $merged[] = [$start, $end];
                }
            }

            foreach ($merged as [$start, $end]) {
                $totalMinutes += $end - $start;
            }
        }

        return $totalMinutes;
    }
}