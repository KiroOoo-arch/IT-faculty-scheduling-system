<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Verifies that named, route-scoped rate limiters isolate independent
 * authentication, MFA, and user-update budgets while enforcing each limit.
 */
class RouteRateLimiterIsolationTest extends TestCase
{
    use RefreshDatabase;

    // secret-scan:allow-next — synthetic password fixture for route rate-limiter isolation tests
    private const PASSWORD = 'limiter-test-password-2026';

    // secret-scan:allow-next — synthetic RFC 4648 Base32 TOTP secret fixture for route rate-limiter isolation tests
    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private function createEnrolledAdmin(string $email = 'limiter-admin@test.local'): User
    {
        $user = User::create([
            'name' => 'Limiter Admin',
            'email' => $email,
            'password' => Hash::make(self::PASSWORD),
            'role' => 'admin',
        ]);

        $user->forceFill([
            'mfa_secret' => Crypt::encryptString(self::SECRET),
            'mfa_enabled_at' => now(),
        ])->save();

        return $user;
    }

    #[Test]
    public function mfa_verify_requests_do_not_consume_login_per_ip_budget(): void
    {
        $ip = '198.51.100.10';

        // Interleave 5 login attempts (distinct non-existent emails so
        // AccountThrottle cannot mask the route limiter) with 6 MFA verify
        // attempts from the same IP. None should be throttled.
        for ($i = 1; $i <= 5; $i++) {
            $login = $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/login', [
                    'email' => "missing-login-{$i}@test.local",
                    'password' => 'wrong-credential-value',
                ]);
            $login->assertStatus(401);
            $login->assertHeader('X-RateLimit-Limit', '5');
            $login->assertHeader('X-RateLimit-Remaining', (string) (5 - $i));

            $verify = $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/mfa/verify', [
                    'challenge' => "invalid-challenge-{$i}",
                    'code' => '000000',
                ]);
            $verify->assertStatus(422);
            $verify->assertHeader('X-RateLimit-Limit', '10');
            $verify->assertHeader('X-RateLimit-Remaining', (string) (10 - $i));
        }

        $sixthVerify = $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/mfa/verify', [
                'challenge' => 'invalid-challenge-6',
                'code' => '000000',
            ]);
        $sixthVerify->assertStatus(422);
        $sixthVerify->assertHeader('X-RateLimit-Limit', '10');
        $sixthVerify->assertHeader('X-RateLimit-Remaining', '4');

        // The 6th login request from the same IP must hit the auth-login limiter.
        $sixthLogin = $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/login', [
                'email' => 'missing-login-6@test.local',
                'password' => 'wrong-credential-value',
            ]);
        $sixthLogin->assertStatus(429);
        $sixthLogin->assertHeader('X-RateLimit-Limit', '5');
        $sixthLogin->assertHeader('X-RateLimit-Remaining', '0');
    }

    #[Test]
    public function login_requests_do_not_consume_mfa_verify_per_ip_budget(): void
    {
        $ip = '198.51.100.11';

        // Exhaust the 5/min auth-login limiter from this IP.
        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/login', [
                    'email' => "exhaust-login-{$i}@test.local",
                    'password' => 'wrong-credential-value',
                ])
                ->assertStatus(401);
        }

        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/login', [
                'email' => 'exhaust-login-6@test.local',
                'password' => 'wrong-credential-value',
            ])
            ->assertStatus(429)
            ->assertHeader('X-RateLimit-Limit', '5')
            ->assertHeader('X-RateLimit-Remaining', '0');

        // The mfa-verify limiter must still retain its full 10/min budget.
        for ($i = 1; $i <= 10; $i++) {
            $verify = $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/mfa/verify', [
                    'challenge' => "independent-challenge-{$i}",
                    'code' => '000000',
                ]);
            $verify->assertStatus(422);
            $verify->assertHeader('X-RateLimit-Limit', '10');
            $verify->assertHeader('X-RateLimit-Remaining', (string) (10 - $i));
        }

        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/mfa/verify', [
                'challenge' => 'independent-challenge-11',
                'code' => '000000',
            ])
            ->assertStatus(429)
            ->assertHeader('X-RateLimit-Limit', '10')
            ->assertHeader('X-RateLimit-Remaining', '0');
    }

    #[Test]
    public function authenticated_mfa_and_user_update_throttles_are_isolated_and_enforced(): void
    {
        $admin = $this->createEnrolledAdmin();
        $other = User::create([
            'name' => 'Target Admin',
            'email' => 'limiter-target@test.local',
            'password' => Hash::make(self::PASSWORD),
            'role' => 'admin',
        ]);

        Sanctum::actingAs($admin);

        // Consume 5 requests against the 10/min users-update limiter.
        for ($i = 1; $i <= 5; $i++) {
            $update = $this->putJson("/api/users/{$other->id}", [
                'name' => "Updated Name {$i}",
            ]);
            $update->assertOk();
            $update->assertHeader('X-RateLimit-Limit', '10');
            $update->assertHeader('X-RateLimit-Remaining', (string) (10 - $i));
        }

        // mfa-disable must retain its full independent 5/min budget.
        for ($i = 1; $i <= 5; $i++) {
            $disable = $this->postJson('/api/mfa/disable', [
                'password' => 'incorrect-reauth-value',
                'code' => '000000',
            ]);
            $disable->assertStatus(401);
            $disable->assertHeader('X-RateLimit-Limit', '5');
            $disable->assertHeader('X-RateLimit-Remaining', (string) (5 - $i));
        }

        $this->postJson('/api/mfa/disable', [
            'password' => 'incorrect-reauth-value',
            'code' => '000000',
        ])
            ->assertStatus(429)
            ->assertHeader('X-RateLimit-Limit', '5')
            ->assertHeader('X-RateLimit-Remaining', '0');

        // mfa-recovery-regenerate must retain its own independent 5/min budget.
        for ($i = 1; $i <= 5; $i++) {
            $regenerate = $this->postJson('/api/mfa/recovery-codes/regenerate', [
                'password' => 'incorrect-reauth-value',
                'code' => '000000',
            ]);
            $regenerate->assertStatus(401);
            $regenerate->assertHeader('X-RateLimit-Limit', '5');
            $regenerate->assertHeader('X-RateLimit-Remaining', (string) (5 - $i));
        }

        $this->postJson('/api/mfa/recovery-codes/regenerate', [
            'password' => 'incorrect-reauth-value',
            'code' => '000000',
        ])
            ->assertStatus(429)
            ->assertHeader('X-RateLimit-Limit', '5')
            ->assertHeader('X-RateLimit-Remaining', '0');

        // users-update must still have its remaining 5 requests and reject the 11th.
        for ($i = 6; $i <= 10; $i++) {
            $update = $this->putJson("/api/users/{$other->id}", [
                'name' => "Updated Name {$i}",
            ]);
            $update->assertOk();
            $update->assertHeader('X-RateLimit-Limit', '10');
            $update->assertHeader('X-RateLimit-Remaining', (string) (10 - $i));
        }

        $this->putJson("/api/users/{$other->id}", [
            'name' => 'Updated Name 11',
        ])
            ->assertStatus(429)
            ->assertHeader('X-RateLimit-Limit', '10')
            ->assertHeader('X-RateLimit-Remaining', '0');
    }
}
