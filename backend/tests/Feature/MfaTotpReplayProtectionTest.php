<?php

namespace Tests\Feature;

use App\Models\MfaRecoveryCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Verifies database-backed TOTP replay protection via `mfa_last_totp_step` and
 * `PragmaRX\Google2FA::verifyKeyNewer()` across separate challenges and
 * protected MFA lifecycle actions.
 */
class MfaTotpReplayProtectionTest extends TestCase
{
    use RefreshDatabase;

    private Google2FA $google2fa;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->google2fa = new Google2FA();
        $this->google2fa->setWindow(1);
    }

    // secret-scan:allow-next — synthetic RFC 4648 Base32 TOTP secret fixture for replay-protection tests
    private function createEnrolledAdmin(string $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'): User
    {
        $user = User::create([
            'name' => 'Replay Test Admin',
            'email' => 'replay-admin@test.local',
            'password' => Hash::make('Strong-Test-Password-2026!'),
            'role' => 'admin',
        ]);

        $user->forceFill([
            'mfa_secret' => Crypt::encryptString($secret),
            'mfa_enabled_at' => now(),
            'mfa_last_totp_step' => null,
        ])->save();

        return $user;
    }

    private function loginChallenge(string $email, string $password = 'Strong-Test-Password-2026!'): string
    {
        $resp = $this->postJson('/api/login', [
            'email' => $email,
            'password' => $password,
        ])->assertOk()->assertJsonPath('mfa_required', true);

        return (string) $resp->json('challenge');
    }

    #[Test]
    public function same_totp_code_cannot_be_replayed_across_separate_challenges(): void
    {
        $secret = $this->google2fa->generateSecretKey(32);
        $admin = $this->createEnrolledAdmin($secret);
        $code = $this->google2fa->getCurrentOtp($secret);

        $challenge1 = $this->loginChallenge($admin->email);
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge1,
            'code' => $code,
        ])->assertOk()->assertJsonStructure(['token', 'user']);

        $admin->refresh();
        $this->assertNotNull($admin->mfa_last_totp_step);
        $recordedStep = $admin->mfa_last_totp_step;

        // Immediately request a brand-new challenge and replay the exact same TOTP code.
        $challenge2 = $this->loginChallenge($admin->email);
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge2,
            'code' => $code,
        ])->assertStatus(422)
            ->assertJsonMissing(['token']);

        $admin->refresh();
        $this->assertSame($recordedStep, $admin->mfa_last_totp_step);
    }

    #[Test]
    public function strictly_newer_totp_step_succeeds_after_prior_step_consumed(): void
    {
        $secret = $this->google2fa->generateSecretKey(32);
        $admin = $this->createEnrolledAdmin($secret);

        $currentStep = $this->google2fa->getTimestamp();
        $admin->forceFill(['mfa_last_totp_step' => $currentStep - 1])->save();

        $code = $this->google2fa->oathTotp($secret, $currentStep);
        $challenge = $this->loginChallenge($admin->email);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ])->assertOk()->assertJsonStructure(['token', 'user']);

        $admin->refresh();
        $this->assertGreaterThanOrEqual($currentStep, $admin->mfa_last_totp_step);
    }

    #[Test]
    public function enrollment_confirmation_code_cannot_be_replayed_on_immediate_login(): void
    {
        $admin = User::create([
            'name' => 'Enroll Replay Admin',
            'email' => 'enroll-replay@test.local',
            'password' => Hash::make('Strong-Test-Password-2026!'),
            'role' => 'admin',
        ]);

        $loginResp = $this->postJson('/api/login', [
            'email' => $admin->email,
            'password' => 'Strong-Test-Password-2026!',
        ])->assertOk()->assertJsonPath('restricted', true);

        $restrictedToken = (string) $loginResp->json('token');

        $enrollResp = $this->withHeader('Authorization', 'Bearer '.$restrictedToken)
            ->postJson('/api/mfa/enroll', ['password' => 'Strong-Test-Password-2026!'])
            ->assertOk();

        $secret = (string) $enrollResp->json('secret');
        $enrollmentToken = (string) $enrollResp->json('enrollment_token');
        $code = $this->google2fa->getCurrentOtp($secret);

        $this->withHeader('Authorization', 'Bearer '.$restrictedToken)
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enrollmentToken,
                'code' => $code,
            ])->assertOk()->assertJsonStructure(['recovery_codes']);

        $this->app['auth']->forgetGuards();
        $challenge = $this->loginChallenge($admin->email);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ])->assertStatus(422)->assertJsonMissing(['token']);
    }

    #[Test]
    public function recovery_code_login_remains_independent_of_mfa_last_totp_step(): void
    {
        $secret = $this->google2fa->generateSecretKey(32);
        $admin = $this->createEnrolledAdmin($secret);
        $currentStep = $this->google2fa->getTimestamp();
        $admin->forceFill(['mfa_last_totp_step' => $currentStep + 1])->save();

        MfaRecoveryCode::create([
            'user_id' => $admin->id,
            'code_hash' => Hash::make('ABCD-EFGH'),
        ]);

        $challenge = $this->loginChallenge($admin->email);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => 'ABCD-EFGH',
            'use_recovery_code' => true,
        ])->assertOk()->assertJsonStructure(['token', 'user']);

        // Recovery login must not modify mfa_last_totp_step.
        $admin->refresh();
        $this->assertSame($currentStep + 1, $admin->mfa_last_totp_step);
    }

    #[Test]
    public function disable_clears_mfa_last_totp_step_and_hides_it_from_serialization(): void
    {
        $secret = $this->google2fa->generateSecretKey(32);
        $admin = $this->createEnrolledAdmin($secret);
        $currentStep = $this->google2fa->getTimestamp();
        $admin->forceFill(['mfa_last_totp_step' => $currentStep - 1])->save();

        $this->assertArrayNotHasKey('mfa_last_totp_step', $admin->toArray());
        $this->assertStringNotContainsString((string) ($currentStep - 1), $admin->toJson());

        $token = $admin->createToken('active')->plainTextToken;
        $code = $this->google2fa->oathTotp($secret, $currentStep);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/mfa/disable', [
                'password' => 'Strong-Test-Password-2026!',
                'code' => $code,
            ])->assertOk();

        $admin->refresh();
        $this->assertNull($admin->mfa_secret);
        $this->assertNull($admin->mfa_enabled_at);
        $this->assertNull($admin->mfa_last_totp_step);
    }
}
