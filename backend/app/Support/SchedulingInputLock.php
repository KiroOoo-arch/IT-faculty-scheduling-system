<?php

namespace App\Support;

use App\Exceptions\SchedulingInputLockUnavailable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The one place that coordinates writes to the inputs the scheduling solver reads.
 *
 * Two scopes exist, and they are always acquired in a fixed hierarchy:
 *
 *   1. GLOBAL (`scheduling-inputs:global`) — institutional configuration that is
 *      not owned by a term: faculty records and faculty-subject qualifications,
 *      faculty availability, rooms (type, capacity, availability), subjects and
 *      the midday-break settings.
 *   2. TERM (`schedule-generation:{year}:{semester}`) — everything that belongs
 *      to one academic term: the section rows, the section-subject assignments,
 *      and the live schedules/sessions of that term.
 *
 * A generation run needs both: it reads global configuration and term
 * reservations, and it must hold them from before the AI Engine call until the
 * persistence transaction has committed. A mutation needs exactly one of them,
 * chosen by what it writes (see App\Http\Middleware\CoordinateSchedulingInputs
 * for the route-to-scope policy).
 *
 * DEADLOCK RULE
 * -------------
 * The global lock is always acquired before any term lock, and term locks are
 * always acquired in ascending key order. No path acquires a term lock before
 * the global lock, so the wait-for graph cannot cycle. A section moved between
 * two terms takes both term locks, in that same sorted order.
 *
 * LEASE, NOT A TRANSACTION
 * ------------------------
 * Each acquisition carries the TTL the caller passes, and a lock is never
 * renewed. A mutation uses `scheduling.input_lock.ttl` (a request-sized write);
 * generation uses `scheduling.generation_lock.ttl`, raised for a batch to
 * outlive `scheduling.batch.timeout`. A request that outlives its own lease
 * loses protection silently — the cache lock has then expired and another
 * request may acquire it. That is a bounded guarantee, not a database one: the
 * protocol only covers writers that go through these endpoints.
 *
 * FAILURE BEHAVIOUR
 * -----------------
 * - A contended lock raises LockTimeoutException after the wait; the HTTP layer
 *   answers 409 and nothing is written.
 * - Any other failure while acquiring (unreachable store, a store that is not a
 *   lock provider) is wrapped in SchedulingInputLockUnavailable; the HTTP layer
 *   answers 503 and nothing is written.
 * - A failure while *releasing* is reported and swallowed. The write has already
 *   happened at that point, so replacing the response with a 500 would tell the
 *   client a committed change failed. Every other held lock is still attempted;
 *   a lock that could not be released stays held until its TTL expires.
 *
 * The store must be shared across processes for any of this to be a
 * cross-process guarantee (`database` or `redis`); an in-process store such as
 * `array` only coordinates within one PHP process. `scheduling.input_lock.
 * require_shared_store` makes the protocol refuse an unshared store outside the
 * local/testing environments instead of silently degrading.
 */
final class SchedulingInputLock
{
    /** Institutional configuration read by every term's generation. */
    public const GLOBAL_KEY = 'scheduling-inputs:global';

    /**
     * Prefix of the per-term key. The single-section and batch generators have
     * always used this exact key, so existing deployments and the regression
     * suite keep referring to the same lock.
     */
    public const TERM_PREFIX = 'schedule-generation';

    /**
     * Cache drivers that cannot coordinate two processes.
     *
     * `failover` is listed on purpose: it catches a failing store and silently
     * continues on the next one (usually `array`), which would turn the protocol
     * into a no-op without any error — the exact silent degradation this guard
     * exists to prevent.
     */
    private const UNSHARED_DRIVERS = ['array', 'octane', 'failover', 'null'];

    /**
     * The generation lease: the global lock followed by the term lock.
     *
     * @param  array<int, array{0: string|null, 1: string|null}>  $terms
     */
    public function runGeneration(array $terms, int $ttl, int $wait, callable $callback): mixed
    {
        return $this->run(
            array_merge([self::GLOBAL_KEY], $this->termKeys($terms)),
            max(1, $ttl),
            max(0, $wait),
            $callback,
        );
    }

    /** A write to institutional configuration: the global lock only. */
    public function runGlobalMutation(callable $callback): mixed
    {
        return $this->run(
            [self::GLOBAL_KEY],
            $this->mutationTtl(),
            $this->mutationWait(),
            $callback,
        );
    }

    /**
     * A lifecycle operation (approval/publication) that validates term state
     * against global institutional configuration: acquires GLOBAL_KEY first,
     * then sorted term lock(s), using the mutation lease.
     *
     * @param  array<int, array{0: string|null, 1: string|null}>  $terms
     */
    public function runGlobalAndTermMutation(array $terms, callable $callback): mixed
    {
        return $this->run(
            array_merge([self::GLOBAL_KEY], $this->termKeys($terms)),
            $this->mutationTtl(),
            $this->mutationWait(),
            $callback,
        );
    }

    /**
     * A write to one term's data: that term's lock only, or both terms for a
     * section moving between them. An unresolvable term falls back to the
     * global lock, which is stricter (it also serialises against generation of
     * every other term) and never weaker.
     *
     * @param  array<int, array{0: string|null, 1: string|null}>  $terms
     */
    public function runTermMutation(array $terms, callable $callback): mixed
    {
        $keys = $this->termKeys($terms);

        if ($keys === []) {
            return $this->runGlobalMutation($callback);
        }

        return $this->run($keys, $this->mutationTtl(), $this->mutationWait(), $callback);
    }

    /**
     * The term keys for a set of terms, deduplicated and sorted.
     *
     * Sorting is what makes two requests that touch the same pair of terms (a
     * section move, for instance) acquire them in the same order, so they
     * cannot deadlock against each other.
     *
     * @param  array<int, array{0: string|null, 1: string|null}>  $terms
     * @return list<string>
     */
    public function termKeys(array $terms): array
    {
        $keys = [];

        foreach ($terms as $term) {
            $year = $term[0] ?? null;
            $semester = $term[1] ?? null;

            if (! is_string($year) || $year === '' || ! is_string($semester) || $semester === '') {
                continue;
            }

            $keys[self::termKey($year, $semester)] = true;
        }

        $keys = array_keys($keys);
        sort($keys, SORT_STRING);

        return $keys;
    }

    public static function termKey(string $academicYear, string $semesterName): string
    {
        return sprintf('%s:%s:%s', self::TERM_PREFIX, $academicYear, $semesterName);
    }

    /**
     * Acquire every key in order, run the callback, release in reverse order.
     *
     * `block()` throws Illuminate\Contracts\Cache\LockTimeoutException when a
     * key cannot be acquired inside the wait, and the `finally` releases
     * whatever was already held — including on a timeout, on a validation
     * exception or on any other failure inside the callback.
     *
     * @param  list<string>  $keys
     */
    private function run(array $keys, int $ttl, int $wait, callable $callback): mixed
    {
        $this->assertSharedStore();

        $held = [];

        try {
            foreach ($keys as $key) {
                try {
                    $lock = Cache::lock($key, $ttl);
                    $lock->block($wait);
                } catch (LockTimeoutException $e) {
                    throw $e;
                } catch (Throwable $e) {
                    // An unreachable store, or a store that is not a lock
                    // provider. Refuse the write rather than run it unprotected.
                    throw SchedulingInputLockUnavailable::because($e);
                }

                $held[] = $lock;
            }

            return $callback();
        } finally {
            $this->releaseAll($held);
        }
    }

    /**
     * Release in reverse order, never letting one failure mask the response.
     *
     * @param  array<int, Lock>  $held
     */
    private function releaseAll(array $held): void
    {
        foreach (array_reverse($held) as $lock) {
            try {
                $lock->release();
            } catch (Throwable $e) {
                // The controller already produced its response (possibly after
                // committing), so a release failure must not become a 500. The
                // lock is left to expire on its own after its TTL.
                report($e);
            }
        }
    }

    /**
     * Refuse an in-process store outside local/testing.
     *
     * Without this, `array` or `failover` would acquire a lock that only exists
     * inside one PHP process: every request would "hold" the lock and the
     * protocol would silently protect nothing.
     */
    private function assertSharedStore(): void
    {
        if (! (bool) config('scheduling.input_lock.require_shared_store', true)) {
            return;
        }

        if (app()->environment(['local', 'testing'])) {
            return;
        }

        $store = (string) config('cache.default', 'database');
        $driver = (string) config("cache.stores.{$store}.driver", $store);

        if (in_array($driver, self::UNSHARED_DRIVERS, true)) {
            throw SchedulingInputLockUnavailable::forUnsharedStore($store, $driver);
        }
    }

    private function mutationTtl(): int
    {
        return max(1, (int) config('scheduling.input_lock.ttl', 30));
    }

    private function mutationWait(): int
    {
        return max(0, (int) config('scheduling.input_lock.wait', 10));
    }
}
