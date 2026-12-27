<?php

namespace App\Http\Middleware;

use App\Exceptions\SchedulingInputLockUnavailable;
use App\Models\Schedule;
use App\Models\ScheduleSession;
use App\Models\Section;
use App\Support\SchedulingInputLock;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Takes the scheduling-input lock for every admin write that can change what
 * the solver reads, and releases it when the response is ready.
 *
 * This is the single route-to-scope policy (SEC-SCHED-BATCH-04B). It sits on
 * the admin route group after `auth:sanctum` and `admin`, so authorization and
 * MFA are decided before any lock is taken.
 *
 * Scope policy
 * ------------
 * - Safe methods (GET/HEAD/OPTIONS) never lock: reading a timetable cannot
 *   change an input, and blocking reads during a batch would be pointless.
 * - Writes that touch no solver input (account writes, reports, departments,
 *   terms) are listed in `writesNoSolverInput()` and never lock. Deleting an
 *   account is the exception: `faculties.user_id` cascades on delete, so it can
 *   remove a faculty row and takes the global lock.
 * - `api/sections…` takes the term lock(s): the section's current term and the
 *   term it is being moved to, so a move is serialised against generation of
 *   both.
 * - `api/schedules…` takes the term lock of the schedule's section (or of the
 *   session's schedule for the legacy session route).
 * - Generation routes are skipped: they hold a longer lease and acquire their
 *   own locks inside ScheduleController. Taking the mutation lease here as well
 *   would deadlock against the same non-reentrant key.
 * - Everything else — subjects, faculties, rooms, settings, and any future
 *   admin write path that has not been classified — takes the global lock.
 *   Failing closed costs a wait while a generation runs; failing open would
 *   silently reintroduce the race this middleware exists to close.
 *
 * The lock is acquired before the controller validates or writes, and released
 * after it returns, so a rejected request still releases it. A request that
 * cannot acquire its lock inside `scheduling.input_lock.wait` is answered 409
 * and writes nothing.
 *
 * STALE ROUTE MODELS (SEC-SCHED-BATCH-04B-R2)
 * -------------------------------------------
 * Route model binding runs before this middleware, so the model a waiting
 * request holds was read *before* it waited. A move of the same section that
 * committed during that wait would leave this request holding term A's lock
 * while the row now belongs to term B — and the controller would write into B
 * unprotected.
 *
 * So every term-scoped request re-checks itself after acquiring:
 *
 *   1. the bound section/schedule/session is refreshed (the same instance the
 *      controller receives, so its validation sees the locked state),
 *   2. the lock requirements are recomputed from the refreshed state,
 *   3. if the acquired set does not cover them, every lock is released and the
 *      whole attempt is repeated from a fresh read.
 *
 * Three attempts are allowed. If the state does not stabilise the request is
 * answered 409 `stale` and nothing is written. The controller is never invoked
 * twice under the same lock set: attempt 1 returns before the controller runs.
 *
 * A lock backend that cannot be reached, or that is not a shared store, answers
 * 503 `lock_unavailable` and the mutation does not run.
 */
class CoordinateSchedulingInputs
{
    /**
     * Sentinel returned from inside a lock scope when the state moved under the
     * acquired locks. It can never collide with a Response.
     */
    private const RETRY = "\0scheduling-input-lock-retry";

    private const MAX_ATTEMPTS = 3;

    public function __construct(private readonly SchedulingInputLock $locks)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $scope = $this->scopeFor($request);

        if ($scope['kind'] === 'none') {
            return $next($request);
        }

        try {
            return $this->withStableScope($scope, $request, $next);
        } catch (LockTimeoutException) {
            return response()->json([
                'message' => 'This change could not be saved because schedule generation or another '
                    .'conflicting scheduling change is in progress. Nothing was changed; try again '
                    .'when the running change finishes.',
                'status' => 'locked',
                'persisted' => false,
            ], 409);
        } catch (SchedulingInputLockUnavailable) {
            return response()->json([
                'message' => 'Scheduling coordination is temporarily unavailable, so this change was '
                    .'refused. Nothing was changed; try again shortly.',
                'status' => 'lock_unavailable',
                'persisted' => false,
            ], 503)->header('Retry-After', '5');
        }
    }

    /**
     * Acquire, verify that the acquired set still covers the actual state, and
     * retry from a fresh read when it does not.
     *
     * @param  array{kind: 'none'|'global'|'term'|'global_and_term', resolver: 'section'|'schedule'|null, terms: array<int, array{0: string|null, 1: string|null}>}  $scope
     */
    private function withStableScope(array $scope, Request $request, Closure $next): Response
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            if ($attempt > 1) {
                // The previous attempt refreshed the bound models, so this
                // read sees the term the row actually belongs to now.
                $scope = $this->scopeFor($request);
            }

            $guarded = fn () => $this->scopeStillCovers($request, $scope)
                ? $next($request)
                : self::RETRY;

            $result = match ($scope['kind']) {
                'global' => $this->locks->runGlobalMutation($guarded),
                'global_and_term' => $this->locks->runGlobalAndTermMutation($scope['terms'], $guarded),
                default => $this->locks->runTermMutation($scope['terms'], $guarded),
            };

            if ($result !== self::RETRY) {
                return $result;
            }
        }

        return response()->json([
            'message' => 'This record changed while the request waited for its lock, so the change '
                .'was not applied. Nothing was changed; reload and try again.',
            'status' => 'stale',
            'persisted' => false,
        ], 409);
    }

    /**
     * Refresh the models the controller will use, then confirm the acquired
     * keys still cover every term the request would write to.
     *
     * @param  array{kind: 'none'|'global'|'term'|'global_and_term', resolver: 'section'|'schedule'|null, terms: array<int, array{0: string|null, 1: string|null}>}  $scope
     */
    private function scopeStillCovers(Request $request, array $scope): bool
    {
        if (! in_array($scope['kind'], ['term', 'global_and_term'], true)) {
            return true;
        }

        if (! $this->refreshBoundModels($request)) {
            return false;
        }

        $required = $this->locks->termKeys($this->termsFor($request, $scope));

        if ($required === [] && $scope['resolver'] === 'schedule') {
            // The schedule's section vanished or lost its term: the term scope
            // cannot be justified, so retry (the next attempt falls back to the
            // global lock) rather than write under a scope that no longer fits.
            return false;
        }

        return array_diff($required, $this->locks->termKeys($scope['terms'])) === [];
    }

    /**
     * Refresh every route-bound model with a term or lifecycle decision.
     *
     * `refresh()` re-reads the row into the same object, which is the instance
     * Laravel passes to the controller, so the controller's merged-value
     * validation sees the state the lock covers instead of the pre-wait values.
     * A row deleted during the wait reports false and triggers a retry.
     */
    private function refreshBoundModels(Request $request): bool
    {
        foreach (['section', 'schedule', 'session'] as $name) {
            $model = $request->route($name);

            if (! $model instanceof Model) {
                continue;
            }

            try {
                $model->refresh();
            } catch (ModelNotFoundException) {
                return false;
            }

            // A cached relation would keep the pre-wait section.
            if ($model instanceof Schedule) {
                $model->load('section');
            } elseif ($model instanceof ScheduleSession) {
                $model->load('schedule.section');
            }
        }

        return true;
    }

    /**
     * @param  array{kind: 'none'|'global'|'term'|'global_and_term', resolver: 'section'|'schedule'|null, terms: array<int, array{0: string|null, 1: string|null}>}  $scope
     * @return array<int, array{0: string|null, 1: string|null}>
     */
    private function termsFor(Request $request, array $scope): array
    {
        return match ($scope['resolver']) {
            'section' => $this->sectionTerms($request),
            'schedule' => $this->scheduleTerms($request),
            default => [],
        };
    }

    /**
     * @return array{kind: 'none'|'global'|'term'|'global_and_term', resolver: 'section'|'schedule'|null, terms: array<int, array{0: string|null, 1: string|null}>}
     */
    private function scopeFor(Request $request): array
    {
        if ($request->isMethodSafe()) {
            return ['kind' => 'none', 'resolver' => null, 'terms' => []];
        }

        $path = trim($request->path(), '/');

        if ($this->writesNoSolverInput($request, $path)) {
            return ['kind' => 'none', 'resolver' => null, 'terms' => []];
        }

        if (str_starts_with($path, 'api/sections')) {
            return ['kind' => 'term', 'resolver' => 'section', 'terms' => $this->sectionTerms($request)];
        }

        if (str_starts_with($path, 'api/schedules/generate')) {
            return ['kind' => 'none', 'resolver' => null, 'terms' => []];
        }

        if (str_starts_with($path, 'api/schedules')) {
            $terms = $this->scheduleTerms($request);

            // Fall back to the stricter global lock whenever the term has no
            // valid lock key (e.g. missing academic_year or semester_name),
            // matching SchedulingInputLock::runTermMutation() and avoiding a
            // spurious stale-retry 409 before controller validation runs.
            if ($this->locks->termKeys($terms) === []) {
                return ['kind' => 'global', 'resolver' => null, 'terms' => []];
            }

            // R-001: approval and publication validate completeness against
            // institutional subject requirements (hours, lab_room_type) as well
            // as term state. Hold GLOBAL_KEY before the term lock so subject
            // and configuration updates cannot race completeness validation or
            // the status transition.
            if (preg_match('#^api/schedules/[^/]+/(approve|publish)$#', $path) === 1) {
                return ['kind' => 'global_and_term', 'resolver' => 'schedule', 'terms' => $terms];
            }

            return ['kind' => 'term', 'resolver' => 'schedule', 'terms' => $terms];
        }

        return ['kind' => 'global', 'resolver' => null, 'terms' => []];
    }

    /**
     * Admin writes that cannot change a solver input. Reports, departments and
     * the read-only term vocabulary are outside the protocol on purpose.
     *
     * Account writes are outside it too — with one exception: `faculties.user_id`
     * is `ON DELETE CASCADE`, so deleting an account that a faculty row is still
     * linked to removes that faculty row (and its qualifications and
     * availability) at the database level, bypassing Faculty's deleting hook.
     * That is a solver input, so the delete takes the global lock.
     */
    private function writesNoSolverInput(Request $request, string $path): bool
    {
        if ($path === 'api/users' || str_starts_with($path, 'api/users/')) {
            return ! ($path !== 'api/users' && $request->isMethod('DELETE'));
        }

        foreach (['api/reports', 'api/departments', 'api/terms'] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The section's current term plus the term the request would move it to.
     *
     * Both are needed: a move writes rows into the old term's roster (removal)
     * and the new term's roster (addition), and generation of either term must
     * not observe the change half-applied as a consistent state.
     *
     * @return array<int, array{0: string|null, 1: string|null}>
     */
    private function sectionTerms(Request $request): array
    {
        $parameter = $request->route('section');
        $section = $parameter instanceof Section
            ? $parameter
            : (is_scalar($parameter) ? Section::find($parameter) : null);

        if ($section === null) {
            $year = $request->input('academic_year');
            $semester = $request->input('semester_name');

            return is_string($year) && is_string($semester)
                ? [[$year, $semester]]
                : [];
        }

        $year = $request->input('academic_year');
        $semester = $request->input('semester_name');

        return [
            [$section->academic_year, $section->semester_name],
            [
                is_string($year) && $year !== '' ? $year : $section->academic_year,
                is_string($semester) && $semester !== '' ? $semester : $section->semester_name,
            ],
        ];
    }

    /**
     * @return array<int, array{0: string|null, 1: string|null}>
     */
    private function scheduleTerms(Request $request): array
    {
        $section = $this->scheduleFromRoute($request)?->section;

        if ($section === null) {
            return [];
        }

        return [[$section->academic_year, $section->semester_name]];
    }

    private function scheduleFromRoute(Request $request): ?Schedule
    {
        $schedule = $request->route('schedule');

        if ($schedule instanceof Schedule) {
            return $schedule;
        }

        if (is_scalar($schedule)) {
            return Schedule::find($schedule);
        }

        // PUT /api/schedules/sessions/{session} — the legacy single-session
        // edit names a session, not its schedule.
        $session = $request->route('session');

        if ($session instanceof ScheduleSession) {
            return $session->schedule;
        }

        if (is_scalar($session)) {
            return ScheduleSession::find($session)?->schedule;
        }

        return null;
    }
}
