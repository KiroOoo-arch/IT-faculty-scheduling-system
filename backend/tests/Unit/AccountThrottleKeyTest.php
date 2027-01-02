<?php

namespace Tests\Unit;

use App\Services\AccountThrottle;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The cache keys used by the account-level throttles (SEC-P3-03).
 *
 * These keys are read by whoever can read the cache, so none of them may carry
 * an address, a code or any other identifier in the clear.
 */
class AccountThrottleKeyTest extends TestCase
{
    #[Test]
    public function login_keys_are_digests_without_the_address(): void
    {
        $key = AccountThrottle::loginKey('Admin@Test.Local');

        $this->assertStringStartsWith('auth_failures_login:', $key);
        $this->assertMatchesRegularExpression('/^auth_failures_login:[0-9a-f]{64}$/', $key);
        $this->assertStringNotContainsString('@', $key);
        $this->assertStringNotContainsStringIgnoringCase('admin', $key);
        $this->assertStringNotContainsString('test.local', $key);
    }

    #[Test]
    public function normalized_variants_share_one_login_key(): void
    {
        $canonical = AccountThrottle::loginKey('admin@test.local');

        $this->assertSame($canonical, AccountThrottle::loginKey('ADMIN@TEST.LOCAL'));
        $this->assertSame($canonical, AccountThrottle::loginKey('  Admin@Test.Local  '));
        $this->assertNotSame($canonical, AccountThrottle::loginKey('other@test.local'));
    }

    #[Test]
    public function mfa_keys_are_digests_of_the_user_id(): void
    {
        $key = AccountThrottle::mfaKey(42);

        $this->assertMatchesRegularExpression('/^auth_failures_mfa:[0-9a-f]{64}$/', $key);
        $this->assertSame($key, AccountThrottle::mfaKey('42'));
        $this->assertNotSame($key, AccountThrottle::mfaKey(43));
    }

    #[Test]
    public function the_two_contexts_never_collide_on_the_same_value(): void
    {
        // A user ID and an e-mail that stringify identically must still produce
        // different keys, because the digest input is namespaced by context.
        $this->assertNotSame(
            AccountThrottle::loginKey('42'),
            AccountThrottle::mfaKey('42'),
        );
    }

    #[Test]
    public function counters_start_below_every_limit(): void
    {
        $loginKey = AccountThrottle::loginKey('fresh@test.local');
        $mfaKey = AccountThrottle::mfaKey(999_999);

        $this->assertFalse(AccountThrottle::tooManyAttempts($loginKey, AccountThrottle::LOGIN_MAX_ATTEMPTS));
        $this->assertFalse(AccountThrottle::tooManyAttempts($mfaKey, AccountThrottle::MFA_MAX_ATTEMPTS));
    }

    #[Test]
    public function a_cache_backend_failure_fails_closed(): void
    {
        // An unreachable store must refuse the attempt, not let it through
        // uncounted. recordFailure()/clear() must not escalate the outage into
        // an unhandled exception on top of that refusal.
        RateLimiter::shouldReceive('tooManyAttempts')->andThrow(new RuntimeException('cache unavailable'));
        RateLimiter::shouldReceive('hit')->andThrow(new RuntimeException('cache unavailable'));
        RateLimiter::shouldReceive('clear')->andThrow(new RuntimeException('cache unavailable'));

        $this->assertTrue(AccountThrottle::tooManyAttempts('any-key', 5));

        AccountThrottle::recordFailure('any-key');
        AccountThrottle::clear('any-key');

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function the_documented_thresholds_are_five_and_ten_over_fifteen_minutes(): void
    {
        $this->assertSame(5, AccountThrottle::LOGIN_MAX_ATTEMPTS);
        $this->assertSame(10, AccountThrottle::MFA_MAX_ATTEMPTS);
        $this->assertSame(900, AccountThrottle::WINDOW_SECONDS);
    }

    #[Test]
    public function reauth_keys_are_digests_of_the_acting_account(): void
    {
        $key = AccountThrottle::reauthKey(42);

        $this->assertStringStartsWith('auth_failures_reauth:', $key);
        $this->assertMatchesRegularExpression('/^auth_failures_reauth:[0-9a-f]{64}$/', $key);
        $this->assertSame($key, AccountThrottle::reauthKey('42'));
        $this->assertNotSame($key, AccountThrottle::reauthKey(43));
    }

    #[Test]
    public function the_three_contexts_never_collide_on_the_same_value(): void
    {
        // A user ID and an e-mail that stringify identically must still produce
        // three different keys: the digest input is namespaced by context.
        $keys = array_unique([
            AccountThrottle::loginKey('42'),
            AccountThrottle::mfaKey('42'),
            AccountThrottle::reauthKey('42'),
        ]);

        $this->assertCount(3, $keys);
    }

    #[Test]
    public function the_reauth_threshold_is_five_failures_over_fifteen_minutes(): void
    {
        $this->assertSame(5, AccountThrottle::REAUTH_MAX_ATTEMPTS);
        $this->assertSame(900, AccountThrottle::WINDOW_SECONDS);
    }

    #[Test]
    public function an_unavailable_store_refuses_reauth_attempts(): void
    {
        // Fail closed: an unreachable cache must refuse the confirmation, never
        // let it through uncounted.
        RateLimiter::shouldReceive('tooManyAttempts')->andThrow(new RuntimeException('cache unavailable'));

        $this->assertTrue(AccountThrottle::tooManyAttempts(
            AccountThrottle::reauthKey(7),
            AccountThrottle::REAUTH_MAX_ATTEMPTS,
        ));
    }
}
