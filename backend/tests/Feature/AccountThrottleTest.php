<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccountThrottle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Account-level brute-force protection for login and MFA verification
 * (SEC-P3-03, Stage 1).
 *
 * Every request is sent from a fresh loopback-valid client address, because the
 * per-IP route throttles would otherwise answer first and the assertions could
 * not tell an IP limit from an account limit. The IP throttle itself is tested
 * separately, with a distinct address per account so it cannot interfere.
 */
class AccountThrottleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $password = 'password';

    private int $ipCounter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt($this->password),
            'role' => 'admin',
        ]);
    }

    #[Test]
    public function five_failed_passwords_block_the_account_with_429(): void
    {
        for ($i = 0; $i < AccountThrottle::LOGIN_MAX_ATTEMPTS; $i++) {
            $this->fromNewIp()->postJson('/api/login', [
                'email' => 'admin@test.local',
                'password' => 'not-the-password',
            ])->assertStatus(401);
        }

        $this->fromNewIp()->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'not-the-password',
        ])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many failed sign-in attempts. Please try again later.');
    }

    #[Test]
    public function the_account_limit_applies_even_to_the_correct_password(): void
    {
        for ($i = 0; $i < AccountThrottle::LOGIN_MAX_ATTEMPTS; $i++) {
            $this->fromNewIp()->postJson('/api/login', [
                'email' => 'admin@test.local',
                'password' => 'not-the-password',
            ])->assertStatus(401);
        }

        // Refused while the window is open: the counter belongs to the account,
        // so a now-correct password does not restore access.
        $this->fromNewIp()->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ])->assertStatus(429);
    }

    #[Test]
    public function the_login_counter_is_shared_across_email_spellings(): void
    {
        $variants = ['ADMIN@TEST.LOCAL', ' Admin@Test.Local ', 'admin@test.LOCAL', 'ADMIN@test.local'];

        foreach ($variants as $variant) {
            $this->fromNewIp()->postJson('/api/login', [
                'email' => $variant,
                'password' => 'not-the-password',
            ])->assertStatus(401);
        }

        // A fifth failure under the canonical spelling exhausts the account.
        $this->fromNewIp()->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'not-the-password',
        ])->assertStatus(401);

        $this->fromNewIp()->postJson('/api/login', [
            'email' => 'Admin@Test.Local',
            'password' => 'not-the-password',
        ])->assertStatus(429);
    }

    #[Test]
    public function an_unknown_account_is_throttled_with_the_same_response(): void
    {
        for ($i = 0; $i < AccountThrottle::LOGIN_MAX_ATTEMPTS; $i++) {
            $this->fromNewIp()->postJson('/api/login', [
                'email' => 'nobody@test.local',
                'password' => 'not-the-password',
            ])->assertStatus(401);
        }

        // Identical status and copy to a real account, so the gate cannot be
        // used to learn whether an address exists.
        $this->fromNewIp()->postJson('/api/login', [
            'email' => 'nobody@test.local',
            'password' => 'not-the-password',
        ])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many failed sign-in attempts. Please try again later.');
    }

    #[Test]
    public function a_successful_login_clears_the_failed_password_counter(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->fromNewIp()->postJson('/api/login', [
                'email' => 'admin@test.local',
                'password' => 'not-the-password',
            ])->assertStatus(401);
        }

        $this->fromNewIp()->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ])->assertStatus(200);

        $this->assertSame(0, RateLimiter::attempts(AccountThrottle::loginKey('admin@test.local')));

        // A full budget is available again: five more failures are 401s, and
        // only the sixth is refused.
        for ($i = 0; $i < AccountThrottle::LOGIN_MAX_ATTEMPTS; $i++) {
            $this->fromNewIp()->postJson('/api/login', [
                'email' => 'admin@test.local',
                'password' => 'not-the-password',
            ])->assertStatus(401);
        }

        $this->fromNewIp()->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'not-the-password',
        ])->assertStatus(429);
    }

    #[Test]
    public function the_per_ip_route_throttle_still_applies(): void
    {
        // Distinct accounts keep the account counters at one failure each, so
        // only the per-address route throttle (5/min) can answer the sixth.
        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->postJson('/api/login', [
                'email' => "person{$i}@test.local",
                'password' => 'not-the-password',
            ])->assertStatus(401);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->postJson('/api/login', [
            'email' => 'person5@test.local',
            'password' => 'not-the-password',
        ])->assertStatus(429);
    }

    #[Test]
    public function the_per_challenge_mfa_cap_still_applies(): void
    {
        $this->enableMfa($this->admin);

        $challenge = $this->loginChallenge();

        for ($i = 0; $i < 5; $i++) {
            $this->fromNewIp()->postJson('/api/mfa/verify', [
                'challenge' => $challenge,
                'code' => '000000',
            ])->assertStatus(422);
        }

        // The challenge's own cap answers first, below the account limit of 10.
        $this->fromNewIp()->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '000000',
        ])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many attempts. Please log in again.');
    }

    #[Test]
    public function the_mfa_counter_survives_a_newly_issued_challenge(): void
    {
        $this->enableMfa($this->admin);

        // Five failures on each of two challenges: the per-challenge cap is
        // respected, and the third challenge no longer has a budget.
        $this->failMfaFiveTimes($this->loginChallenge());
        $this->failMfaFiveTimes($this->loginChallenge());

        $fresh = $this->loginChallenge();

        $response = $this->fromNewIp()->postJson('/api/mfa/verify', [
            'challenge' => $fresh,
            'code' => '000000',
        ]);

        $response->assertStatus(429)
            ->assertJsonPath('message', 'Too many failed verification attempts. Please log in again later.');

        // Nothing was issued, and a correct code is refused too while the
        // account is throttled.
        $this->assertArrayNotHasKey('token', $response->json());
        $this->assertArrayNotHasKey('user', $response->json());
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function a_successful_mfa_verification_clears_the_counter(): void
    {
        $secret = $this->enableMfa($this->admin);

        $this->failMfaFiveTimes($this->loginChallenge());

        $this->fromNewIp()->postJson('/api/mfa/verify', [
            'challenge' => $this->loginChallenge(),
            'code' => (new Google2FA())->getCurrentOtp($secret),
        ])->assertStatus(200);

        $this->assertSame(0, RateLimiter::attempts(AccountThrottle::mfaKey($this->admin->id)));

        // Six further failures no longer trip the account limit (five failures
        // plus the pre-success five would have exceeded ten), so the budget was
        // genuinely reset rather than merely paused.
        $this->failMfaFiveTimes($this->loginChallenge());
        $this->failMfaFiveTimes($this->loginChallenge());

        $this->fromNewIp()->postJson('/api/mfa/verify', [
            'challenge' => $this->loginChallenge(),
            'code' => '000000',
        ])->assertStatus(429);
    }

    #[Test]
    public function failed_recovery_codes_count_toward_the_mfa_account_limit(): void
    {
        $this->enableMfa($this->admin);

        foreach ([$this->loginChallenge(), $this->loginChallenge()] as $challenge) {
            for ($i = 0; $i < 5; $i++) {
                $this->fromNewIp()->postJson('/api/mfa/verify', [
                    'challenge' => $challenge,
                    'code' => 'AAAA-BBBB',
                    'use_recovery_code' => true,
                ])->assertStatus(422);
            }
        }

        $this->fromNewIp()->postJson('/api/mfa/verify', [
            'challenge' => $this->loginChallenge(),
            'code' => 'CCCC-DDDD',
            'use_recovery_code' => true,
        ])->assertStatus(429);
    }

    // Helpers

    private function fromNewIp(): static
    {
        $this->ipCounter++;

        return $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$this->ipCounter]);
    }

    private function loginChallenge(): string
    {
        $response = $this->fromNewIp()->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ])->assertStatus(200)->assertJson(['mfa_required' => true]);

        return $response->json('challenge');
    }

    private function failMfaFiveTimes(string $challenge): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->fromNewIp()->postJson('/api/mfa/verify', [
                'challenge' => $challenge,
                'code' => '000000',
            ])->assertStatus(422);
        }
    }

    private function enableMfa(User $user): string
    {
        $secret = (new Google2FA())->generateSecretKey(32);

        $user->mfa_secret = Crypt::encryptString($secret);
        $user->mfa_enabled_at = now();
        $user->save();

        return $secret;
    }
}
