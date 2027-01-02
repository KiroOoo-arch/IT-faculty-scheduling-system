<?php

namespace App\Services;

use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Account-scoped brute-force counters for the two credential steps (SEC-P3-03).
 *
 * The route throttles in `routes/api.php` count per client IP, so an attacker
 * with a pool of addresses can keep guessing, and the MFA challenge's own
 * five-attempt cap resets every time a new challenge is issued. These counters
 * belong to the account instead: they survive an IP change and a renewed login
 * challenge, and they decay over a bounded window rather than locking anybody
 * out permanently.
 *
 * Neither key is derived from a raw identifier. The login key is an
 * HMAC-SHA256 digest (keyed with the application key) of the normalised e-mail,
 * so a cache dump contains no address and cannot be reversed by hashing a list
 * of candidate addresses; the MFA key is the same digest of the user ID.
 */
class AccountThrottle
{
    /** Failed password attempts allowed per account before the 429 gate. */
    public const LOGIN_MAX_ATTEMPTS = 5;

    /** Failed second-factor attempts allowed per account. */
    public const MFA_MAX_ATTEMPTS = 10;

    /** Failed password confirmations allowed per acting administrator. */
    public const REAUTH_MAX_ATTEMPTS = 5;

    /** Rolling window both counters decay over, in seconds (15 minutes). */
    public const WINDOW_SECONDS = 900;

    private const LOGIN_PREFIX = 'auth_failures_login:';

    private const MFA_PREFIX = 'auth_failures_mfa:';

    private const REAUTH_PREFIX = 'auth_failures_reauth:';

    /** Cache key for an account's failed-password counter. */
    public static function loginKey(string $email): string
    {
        return self::LOGIN_PREFIX.self::digest('login', self::normalizeEmail($email));
    }

    /** Cache key for an account's failed-second-factor counter. */
    public static function mfaKey(int|string $userId): string
    {
        return self::MFA_PREFIX.self::digest('mfa', (string) $userId);
    }

    /**
     * Cache key for an acting administrator's failed password confirmations.
     *
     * Reauthentication is counted per account, not per target and not per
     * client address: an administrator who cannot confirm their own password is
     * refused on every target, and a new session or token does not restore the
     * budget. The digest is namespaced by context as well as by prefix, so it can
     * never collide with the login or second-factor counters.
     */
    public static function reauthKey(int|string $userId): string
    {
        return self::REAUTH_PREFIX.self::digest('reauth', (string) $userId);
    }

    /**
     * The identifier an e-mail is counted under. Addresses are compared
     * case-insensitively and without surrounding whitespace, so
     * "Admin@Test.Local" and "admin@test.local" share one counter.
     */
    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Has this account reached its failure limit?
     *
     * Fails closed: if the cache backend raises (an unreachable store, a missing
     * cache table), the attempt is refused instead of being let through
     * uncounted. Denying a sign-in during a cache outage is deliberate —
     * silently dropping the protection is the worse failure.
     */
    public static function tooManyAttempts(string $key, int $maxAttempts): bool
    {
        try {
            return RateLimiter::tooManyAttempts($key, $maxAttempts);
        } catch (Throwable) {
            return true;
        }
    }

    /** Count one failed attempt. Only failures are counted, never successes. */
    public static function recordFailure(string $key): void
    {
        try {
            RateLimiter::hit($key, self::WINDOW_SECONDS);
        } catch (Throwable) {
            // The counter could not be written. The next tooManyAttempts() call
            // fails closed for the same reason, so the attempt is still denied.
        }
    }

    /** Forget the counter after a successful authentication step. */
    public static function clear(string $key): void
    {
        try {
            RateLimiter::clear($key);
        } catch (Throwable) {
            // A lingering counter expires with its window and can only cause a
            // bounded, self-clearing refusal — never a permanent lockout.
        }
    }

    private static function digest(string $context, string $value): string
    {
        return hash_hmac('sha256', $context.'|'.$value, (string) config('app.key'));
    }
}
