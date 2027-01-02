<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cache keys and the account generation for MFA login challenges.
 *
 * The challenge token is a bearer credential: whoever presents it at
 * `/api/mfa/verify` alongside a valid code completes the sign-in. Using that raw
 * value as a cache key made it readable from any cache dump, key listing or log
 * line — a copy of the cache entry was enough to finish somebody's login.
 *
 * Every challenge cache operation therefore goes through a SHA-256 digest of the
 * token. The digest cannot be turned back into the token, so the cache never
 * holds a usable credential, while the token the client received is unchanged.
 *
 * Both the value key and the consumption-lock key are derived here, so the two
 * can never drift apart.
 *
 * SEC-P3-13A adds a per-account generation ("epoch"): an issued challenge
 * records the generation that was current at the time, and a password change,
 * an MFA disable or a completed enrollment rotates it. A challenge from before
 * the rotation is refused even though its own five-minute TTL has not elapsed.
 *
 * The generation is an opaque random value rather than a counter. A counter
 * would need an absent-key default — which makes every challenge stamped with
 * the default valid again after a cache flush — and an atomic increment, which
 * a cache store cannot guarantee relative to the read that stamps a challenge.
 * An opaque value has neither problem: any change invalidates every earlier
 * challenge, and a missing value is always a refusal.
 */
class MfaChallengeKey
{
    private const VALUE_PREFIX = 'mfa_challenge:';

    private const LOCK_PREFIX = 'mfa_challenge_lock:';

    private const EPOCH_PREFIX = 'mfa_challenge_epoch:';

    /**
     * How long an account's generation is retained.
     *
     * It only has to outlive the five-minute challenge it stamps; a rolling week
     * keeps at most one small entry per account that signs in, so the keys stay
     * bounded by the number of accounts rather than growing without limit.
     */
    public const EPOCH_TTL_SECONDS = 604800;

    /** The cache key holding the challenge payload. */
    public static function for(string $challengeToken): string
    {
        return self::VALUE_PREFIX . hash('sha256', $challengeToken);
    }

    /** The lock guarding one-time consumption of that challenge. */
    public static function lockFor(string $challengeToken): string
    {
        return self::LOCK_PREFIX . hash('sha256', $challengeToken);
    }

    /**
     * The cache key holding one account's challenge generation.
     *
     * Keyed with the application key, like AccountThrottle's counters, so the
     * cache contains no address, e-mail or raw user ID.
     */
    public static function epochFor(int|string $userId): string
    {
        return self::EPOCH_PREFIX . hash_hmac(
            'sha256',
            'mfa_challenge_epoch|' . $userId,
            (string) config('app.key'),
        );
    }

    /**
     * The account's current generation, creating one when none is stored.
     *
     * `add()` is atomic on the stores that implement it, so two simultaneous
     * logins stamp their challenges with the same generation. If the entry
     * expired or was flushed between the read and the write, a fresh value is
     * written and used; a writer that raced ahead simply replaces it, which can
     * only invalidate a challenge, never revive one.
     */
    public static function currentEpoch(int|string $userId): string
    {
        $key = self::epochFor($userId);
        $stored = Cache::get($key);

        if (is_string($stored) && $stored !== '') {
            return $stored;
        }

        $fresh = Str::random(32);

        if (Cache::add($key, $fresh, now()->addSeconds(self::EPOCH_TTL_SECONDS))) {
            return $fresh;
        }

        $winner = Cache::get($key);

        if (is_string($winner) && $winner !== '') {
            return $winner;
        }

        // The entry disappeared between the add() and the read (expiry, flush or
        // an eviction). Store the value this challenge is about to be stamped
        // with, so that challenge can still be verified.
        Cache::put($key, $fresh, now()->addSeconds(self::EPOCH_TTL_SECONDS));

        return $fresh;
    }

    /**
     * Whether a challenge's recorded generation is still the account's current
     * one.
     *
     * A missing or malformed generation is a refusal: an evicted, expired or
     * flushed key must never make an outstanding challenge valid again.
     */
    public static function epochMatches(int|string $userId, mixed $challengeEpoch): bool
    {
        $current = Cache::get(self::epochFor($userId));

        return is_string($current)
            && $current !== ''
            && is_string($challengeEpoch)
            && $challengeEpoch !== ''
            && hash_equals($current, $challengeEpoch);
    }

    /**
     * Rotate the generation, invalidating every outstanding challenge for this
     * account and for no other.
     *
     * Any new value is correct, so concurrent rotations need no compare-and-swap:
     * whichever lands last, the earlier value is gone and every challenge that
     * carried it is refused.
     */
    public static function invalidateEpoch(int|string $userId): void
    {
        Cache::put(
            self::epochFor($userId),
            Str::random(32),
            now()->addSeconds(self::EPOCH_TTL_SECONDS),
        );
    }

    /**
     * Whether an exception is a cache-backend failure rather than a programming
     * error.
     *
     * Callers answer 503 for these and re-throw everything else, so a defect in
     * the verification path is never disguised as an infrastructure outage. The
     * classes cover the supported stores: the database store raises
     * QueryException, and a Redis store raises RedisException (phpredis) or
     * Predis' connection exception. A class that is not installed simply never
     * matches.
     */
    public static function isCacheStoreFailure(Throwable $exception): bool
    {
        return $exception instanceof \Illuminate\Database\QueryException
            || $exception instanceof \RedisException
            || $exception instanceof \Predis\Connection\ConnectionException;
    }
}
