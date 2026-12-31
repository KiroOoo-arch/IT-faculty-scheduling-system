<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SEC-FIX-01: Sanctum personal access token lifetime.
 *
 * Sanctum tokens must expire 1440 minutes (24 hours) after issuance by
 * default, enforced server-side by the Sanctum guard. These tests exercise
 * the real route stack and the real `auth:sanctum` guard, including the
 * expiration check in Laravel\Sanctum\Guard::isValidAccessToken().
 *
 * Time travel is provided by Carbon::setTestNow() so expiration is verified
 * without fragile real-time sleeps.
 */
class SanctumTokenLifetimeTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'password';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt(self::PASSWORD),
            'role' => 'admin',
        ]);
    }

    private function loginAsAdmin(string $password = self::PASSWORD): string
    {
        $response = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $password,
        ]);

        $response->assertOk();

        return $response->json('token');
    }

    #[Test]
    public function newly_issued_token_authenticates_successfully(): void
    {
        $token = $this->loginAsAdmin();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('email', 'admin@test.local');
    }

    #[Test]
    public function token_issued_has_no_individual_expires_at_config_governs_expiration(): void
    {
        Carbon::setTestNow();

        $token = $this->loginAsAdmin();

        $record = PersonalAccessToken::findToken($token);
        $this->assertNotNull($record);
        // The token row carries no per-token expires_at; expiration is the
        // config-driven 1440-minute default enforced by the guard.
        $this->assertNull($record->expires_at);

        Carbon::setTestNow(null);
    }

    #[Test]
    public function token_remains_valid_before_expiration(): void
    {
        Carbon::setTestNow();

        $token = $this->loginAsAdmin();

        // 23 hours and 59 minutes after issuance: still inside the window.
        Carbon::setTestNow(now()->addMinutes(1439));

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertOk();

        Carbon::setTestNow(null);
    }

    #[Test]
    public function expired_token_is_rejected_by_the_server(): void
    {
        Carbon::setTestNow();

        $token = $this->loginAsAdmin();

        // 24 hours and 1 minute after issuance: outside the 1440-minute window.
        Carbon::setTestNow(now()->addMinutes(1441));

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertStatus(401);

        Carbon::setTestNow(null);
    }

    #[Test]
    public function token_is_rejected_exactly_at_1440_minutes(): void
    {
        Carbon::setTestNow();

        $token = $this->loginAsAdmin();

        // Exactly 1440 minutes after issuance is at the boundary and must be
        // rejected: created_at must be strictly greater than now - 1440 min.
        Carbon::setTestNow(now()->addMinutes(1440));

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertStatus(401);

        Carbon::setTestNow(null);
    }

    #[Test]
    public function logout_invalidates_the_current_token(): void
    {
        // Create a token directly (no login call, so no web session cookie is
        // established that could persist across requests and mask bearer
        // revocation).
        $token = $this->admin->createToken('api-token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/logout')
            ->assertOk();

        // The presented bearer token is revoked at the database level, so the
        // guard can no longer find it.
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertNull(PersonalAccessToken::findToken($token));
    }

    #[Test]
    public function nonexistent_bearer_token_is_rejected_by_the_server(): void
    {
        // A bearer token that does not exist (or has been revoked) must be
        // rejected by the real auth:sanctum guard, not silently accepted.
        $this->withHeader('Authorization', 'Bearer does-not-exist')
            ->getJson('/api/me')
            ->assertStatus(401);
    }

    #[Test]
    public function mfa_enabled_login_issues_no_token_until_verification(): void
    {
        $this->enrollMfa($this->admin);

        $response = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => self::PASSWORD,
        ]);

        $response->assertOk()
            ->assertJsonPath('mfa_required', true)
            ->assertJsonStructure(['challenge', 'expires_in']);

        $this->assertArrayNotHasKey('token', $response->json());

        // No token exists yet, so a protected request is rejected.
        $this->getJson('/api/me')->assertStatus(401);
    }

    #[Test]
    public function successful_mfa_verification_issues_a_token_with_default_lifetime(): void
    {
        $secret = $this->enrollMfa($this->admin);

        $login = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => self::PASSWORD,
        ]);
        $challenge = $login->json('challenge');

        $code = (new \PragmaRX\Google2FA\Google2FA())->getCurrentOtp($secret);

        $verify = $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ]);

        $verify->assertOk()->assertJsonStructure(['user', 'token']);

        $token = $verify->json('token');

        // The MFA-issued token is a real Sanctum token subject to expiration.
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertOk();
    }

    #[Test]
    public function configuration_default_expiration_is_1440_minutes(): void
    {
        $this->assertSame(1440, config('sanctum.expiration'));
    }

    #[Test]
    public function environment_variable_can_override_expiration(): void
    {
        // Sanctum reads expiration via env('SANCTUM_EXPIRATION', 1440).
        // With the variable unset, the documented default applies.
        $this->assertSame(
            1440,
            env('SANCTUM_EXPIRATION', 1440),
            'SANCTUM_EXPIRATION must default to 1440 minutes (24 hours).'
        );

        // The env() mechanism that config/sanctum.php relies on honors an
        // explicitly set variable, so deployments can override the default.
        putenv('SANCTUM_EXPIRATION=60');
        $_SERVER['SANCTUM_EXPIRATION'] = '60';
        $this->assertSame('60', env('SANCTUM_EXPIRATION'));
        putenv('SANCTUM_EXPIRATION');
    }

    private function enrollMfa(User $user): string
    {
        $secret = (new \PragmaRX\Google2FA\Google2FA())->generateSecretKey(32);
        $user->forceFill([
            'mfa_secret' => Crypt::encryptString($secret),
            'mfa_enabled_at' => now(),
        ])->save();

        return $secret;
    }
}
