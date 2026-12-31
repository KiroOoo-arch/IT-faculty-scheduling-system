<?php

namespace Tests\Feature;

use App\Models\MfaRecoveryCode;
use App\Models\User;
use App\Services\SecurityAuditLog;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\TestCase;

/**
 * SEC-P3-10B: the token/session revocation policy.
 *
 * A sign-in (single-factor, or password plus TOTP) must not sign the account
 * out everywhere, so multi-device sign-in works. Security events that invalidate
 * authentication trust — MFA disable, a recovery-code sign-in, confirmed MFA
 * enrollment — revoke every token of that account and no other account's. Logout
 * revokes only the current credential. A password change revokes the target
 * account's tokens only after the acting administrator's reauthentication
 * succeeds.
 */
class TokenRevocationPolicyTest extends TestCase
{
    use RefreshDatabase;

    // secret-scan:allow-next — synthetic password fixture for token revocation policy tests
    private const PASSWORD = 'policy-password-2026';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Policy Administrator',
            'email' => 'policy-admin@test.local',
            'password' => Hash::make(self::PASSWORD),
            'role' => 'admin',
        ]);
    }

    private function enableMfaForAdmin(): string
    {
        $secret = (new Google2FA())->generateSecretKey(32);

        $this->admin->mfa_secret = Crypt::encryptString($secret);
        $this->admin->mfa_enabled_at = now();
        $this->admin->save();

        return $secret;
    }

    private function issueRecoveryCode(): string
    {
        $code = strtoupper(Str::random(4).'-'.Str::random(4));

        MfaRecoveryCode::insert([[
            'user_id' => $this->admin->id,
            'code_hash' => Hash::make($code),
            'created_at' => now(),
            'updated_at' => now(),
        ]]);

        return $code;
    }

    /**
     * Make the next matching statement throw from inside the running
     * transaction, which is what a failed database operation looks like to the
     * controller. The returned marker records whether the targeted statement
     * was actually reached, so a test cannot pass while the failure point was
     * never hit.
     */
    private function failOnStatement(string $verb, string $table): object
    {
        $marker = new \stdClass();
        $marker->fired = false;

        DB::listen(function (QueryExecuted $query) use ($verb, $table, $marker) {
            $sql = strtolower(str_replace(['"', '`', '[', ']'], '', $query->sql));

            if (str_starts_with($sql, $verb.' ') && str_contains($sql, $table)) {
                $marker->fired = true;

                throw new RuntimeException("Injected {$verb} failure on {$table}.");
            }
        });

        return $marker;
    }

    private function requestLoginChallenge(): string
    {
        return $this->postJson('/api/login', [
            'email' => $this->admin->email,
            'password' => self::PASSWORD,
        ])->assertStatus(200)->json('challenge');
    }

    private function createTargetUser(): User
    {
        return User::create([
            'name' => 'Target Administrator',
            'email' => 'target-admin@test.local',
            'password' => Hash::make('target-password-2026'),
            'role' => 'admin',
        ]);
    }

    #[Test]
    public function a_single_factor_login_preserves_another_devices_token(): void
    {
        // No MFA yet, so this is the restricted sign-in path an administrator
        // uses before enrolling.
        $deviceTokenId = $this->admin->createToken('device-one')->accessToken->id;

        $this->postJson('/api/login', [
            'email' => $this->admin->email,
            'password' => self::PASSWORD,
        ])
            ->assertStatus(200)
            ->assertJson(['restricted' => true])
            ->assertJsonStructure(['token']);

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $deviceTokenId]);
        $this->assertSame(2, $this->admin->tokens()->count());
    }

    #[Test]
    public function mfa_verification_preserves_another_devices_token(): void
    {
        $secret = $this->enableMfaForAdmin();
        $deviceTokenId = $this->admin->createToken('device-one')->accessToken->id;

        $challenge = $this->requestLoginChallenge();

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => (new Google2FA())->getCurrentOtp($secret),
        ])
            ->assertStatus(200)
            ->assertJsonStructure(['token']);

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $deviceTokenId]);
        $this->assertSame(2, $this->admin->tokens()->count());
    }

    #[Test]
    public function a_recovery_code_login_revokes_every_existing_token(): void
    {
        $this->enableMfaForAdmin();
        $recoveryCode = $this->issueRecoveryCode();
        $deviceTokenId = $this->admin->createToken('device-one')->accessToken->id;

        $challenge = $this->requestLoginChallenge();

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $recoveryCode,
            'use_recovery_code' => true,
        ])
            ->assertStatus(200)
            ->assertJsonStructure(['token']);

        // Every credential issued before the recovery event is gone; only the
        // token issued by this sign-in remains.
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $deviceTokenId]);
        $this->assertSame(1, $this->admin->tokens()->count());
    }

    #[Test]
    public function a_failed_mfa_verification_preserves_tokens_and_mfa_state(): void
    {
        $this->enableMfaForAdmin();
        $deviceTokenId = $this->admin->createToken('device-one')->accessToken->id;

        $challenge = $this->requestLoginChallenge();

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '000000',
        ])->assertStatus(422);

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $deviceTokenId]);
        $this->assertTrue($this->admin->fresh()->hasMfaEnabled());
    }

    #[Test]
    public function a_successful_password_change_revokes_only_the_target_accounts_tokens(): void
    {
        $this->enableMfaForAdmin();
        $target = $this->createTargetUser();

        $targetTokenId = $target->createToken('target-device')->accessToken->id;
        $actorTokenId = $this->admin->createToken('actor-device')->accessToken->id;

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/users/{$target->id}", [
                'password' => 'rotated-password-2026',
                'current_password' => self::PASSWORD,
            ])->assertStatus(200);

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $targetTokenId]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $actorTokenId]);
        $this->assertTrue(Hash::check('rotated-password-2026', $target->fresh()->password));
    }

    #[Test]
    public function a_failed_password_reauth_preserves_tokens_and_the_stored_password(): void
    {
        $this->enableMfaForAdmin();
        $target = $this->createTargetUser();

        $targetTokenId = $target->createToken('target-device')->accessToken->id;

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/users/{$target->id}", [
                'password' => 'rotated-password-2026',
                'current_password' => 'not-the-actor-password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $targetTokenId]);
        $this->assertTrue(Hash::check('target-password-2026', $target->fresh()->password));
    }

    #[Test]
    public function explicit_logout_revokes_only_the_current_token(): void
    {
        $current = $this->admin->createToken('current-device');
        $otherTokenId = $this->admin->createToken('other-device')->accessToken->id;

        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('Authorization', 'Bearer '.$current->plainTextToken)
            ->postJson('/api/logout')
            ->assertStatus(200);

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $current->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherTokenId]);
    }

    #[Test]
    public function enrollment_confirmation_rolls_back_mfa_state_when_token_revocation_fails(): void
    {
        $preEnrollmentTokenId = $this->admin->createToken('pre-mfa-device')->accessToken->id;
        $enrollToken = $this->admin->createToken('enroll-device')->plainTextToken;

        $enroll = $this->withHeader('Authorization', 'Bearer '.$enrollToken)
            ->postJson('/api/mfa/enroll', ['password' => self::PASSWORD])
            ->assertStatus(200);

        $enrollmentToken = $enroll->json('enrollment_token');
        $secret = $enroll->json('secret');

        $injection = $this->failOnStatement('delete', 'personal_access_tokens');

        $this->withHeader('Authorization', 'Bearer '.$enrollToken)
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enrollmentToken,
                'code' => (new Google2FA())->getCurrentOtp($secret),
            ])->assertStatus(500);

        $this->assertTrue($injection->fired, 'The injected token-revocation failure never ran.');

        $admin = $this->admin->fresh();

        $this->assertFalse($admin->hasMfaEnabled());
        $this->assertNotNull($admin->mfa_secret);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $preEnrollmentTokenId]);
        $this->assertSame(2, $admin->tokens()->count());
        $this->assertDatabaseCount('mfa_recovery_codes', 0);
    }

    #[Test]
    public function enrollment_confirmation_rolls_back_mfa_state_when_recovery_code_insertion_fails(): void
    {
        $enrollToken = $this->admin->createToken('enroll-device')->plainTextToken;

        $enroll = $this->withHeader('Authorization', 'Bearer '.$enrollToken)
            ->postJson('/api/mfa/enroll', ['password' => self::PASSWORD])
            ->assertStatus(200);

        $enrollmentToken = $enroll->json('enrollment_token');
        $secret = $enroll->json('secret');

        $injection = $this->failOnStatement('insert', 'mfa_recovery_codes');

        $this->withHeader('Authorization', 'Bearer '.$enrollToken)
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enrollmentToken,
                'code' => (new Google2FA())->getCurrentOtp($secret),
            ])->assertStatus(500);

        $this->assertTrue($injection->fired, 'The injected recovery-code failure never ran.');

        $admin = $this->admin->fresh();

        $this->assertFalse($admin->hasMfaEnabled());
        $this->assertNotNull($admin->mfa_secret);
        $this->assertSame(1, $admin->tokens()->count());
        $this->assertDatabaseCount('mfa_recovery_codes', 0);
    }

    #[Test]
    public function mfa_disable_rolls_back_token_revocation_when_the_state_update_fails(): void
    {
        $secret = $this->enableMfaForAdmin();
        $this->issueRecoveryCode();
        $this->admin->createToken('device-one');
        $this->admin->createToken('device-two');

        $injection = $this->failOnStatement('update', 'users');

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => self::PASSWORD,
                'code' => (new Google2FA())->getCurrentOtp($secret),
            ])->assertStatus(500);

        $this->assertTrue($injection->fired, 'The injected MFA-state failure never ran.');

        $admin = $this->admin->fresh();

        $this->assertTrue($admin->hasMfaEnabled());
        $this->assertSame(2, $admin->tokens()->count());
        $this->assertDatabaseCount('mfa_recovery_codes', 1);
    }

    #[Test]
    public function mfa_disable_rolls_back_token_revocation_and_state_when_recovery_code_cleanup_fails(): void
    {
        $secret = $this->enableMfaForAdmin();
        $this->issueRecoveryCode();
        $this->admin->createToken('device-one');
        $this->admin->createToken('device-two');

        $injection = $this->failOnStatement('delete', 'mfa_recovery_codes');

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => self::PASSWORD,
                'code' => (new Google2FA())->getCurrentOtp($secret),
            ])->assertStatus(500);

        $this->assertTrue($injection->fired, 'The injected recovery-code cleanup failure never ran.');

        $admin = $this->admin->fresh();

        $this->assertTrue($admin->hasMfaEnabled());
        $this->assertSame(2, $admin->tokens()->count());
        $this->assertDatabaseCount('mfa_recovery_codes', 1);
    }

    #[Test]
    public function recovery_code_consumption_is_rolled_back_when_the_disable_fails(): void
    {
        $this->enableMfaForAdmin();
        $recoveryCode = $this->issueRecoveryCode();
        $this->admin->createToken('device-one');

        $injection = $this->failOnStatement('update', 'users');

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => self::PASSWORD,
                'code' => $recoveryCode,
                'use_recovery_code' => true,
            ])->assertStatus(500);

        $this->assertTrue($injection->fired, 'The injected MFA-state failure never ran.');

        $storedCode = MfaRecoveryCode::where('user_id', $this->admin->id)->sole();
        $admin = $this->admin->fresh();

        $this->assertNull($storedCode->used_at);
        $this->assertTrue($admin->hasMfaEnabled());
        $this->assertSame(1, $admin->tokens()->count());
    }

    // SEC-P3-10E-A: the recovery-code sign-in consumes the code, retires every
    // token of the account and issues the replacement as one transaction.

    #[Test]
    public function recovery_code_login_rolls_back_when_token_revocation_fails(): void
    {
        $this->enableMfaForAdmin();
        $recoveryCode = $this->issueRecoveryCode();
        $deviceTokenId = $this->admin->createToken('device-one')->accessToken->id;

        $challenge = $this->requestLoginChallenge();

        // Capture security audit events instead of writing them anywhere.
        $audited = [];
        config(['logging.default' => 'null']);
        Log::listen(function ($message) use (&$audited) {
            $audited[] = $message->context['security_event'] ?? null;
        });

        $injection = $this->failOnStatement('delete', 'personal_access_tokens');

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $recoveryCode,
            'use_recovery_code' => true,
        ])->assertStatus(500);

        $this->assertTrue($injection->fired, 'The injected token-revocation failure never ran.');

        // A failed transaction records no successful authentication.
        $this->assertNotContains(SecurityAuditLog::MFA_SUCCEEDED, $audited);
        $this->assertNotContains(SecurityAuditLog::MFA_RECOVERY_CODE_USED, $audited);

        $storedCode = MfaRecoveryCode::where('user_id', $this->admin->id)->sole();

        // The code was consumed inside the transaction, so the rollback must
        // leave it unused: it is still a valid way back into the account.
        $this->assertNull($storedCode->used_at);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $deviceTokenId]);
        $this->assertSame(1, $this->admin->tokens()->count());
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $this->admin->id,
            'name' => 'api-token',
        ]);
    }

    #[Test]
    public function recovery_code_login_rolls_back_when_token_creation_fails(): void
    {
        $this->enableMfaForAdmin();
        $recoveryCode = $this->issueRecoveryCode();
        $deviceTokenId = $this->admin->createToken('device-one')->accessToken->id;

        $challenge = $this->requestLoginChallenge();

        // Token creation is the last write in the transaction, so this proves
        // the two earlier writes are undone by a failure after them.
        $injection = $this->failOnStatement('insert', 'personal_access_tokens');

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $recoveryCode,
            'use_recovery_code' => true,
        ])->assertStatus(500);

        $this->assertTrue($injection->fired, 'The injected token-creation failure never ran.');

        $storedCode = MfaRecoveryCode::where('user_id', $this->admin->id)->sole();

        $this->assertNull($storedCode->used_at);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $deviceTokenId]);
        $this->assertSame(1, $this->admin->tokens()->count());
    }

    #[Test]
    public function recovery_code_login_rolls_back_when_recovery_code_consumption_fails(): void
    {
        $this->enableMfaForAdmin();
        $recoveryCode = $this->issueRecoveryCode();
        $deviceTokenId = $this->admin->createToken('device-one')->accessToken->id;

        $challenge = $this->requestLoginChallenge();

        $injection = $this->failOnStatement('update', 'mfa_recovery_codes');

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $recoveryCode,
            'use_recovery_code' => true,
        ])->assertStatus(500);

        $this->assertTrue($injection->fired, 'The injected recovery-code failure never ran.');

        $storedCode = MfaRecoveryCode::where('user_id', $this->admin->id)->sole();

        $this->assertNull($storedCode->used_at);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $deviceTokenId]);
        $this->assertSame(1, $this->admin->tokens()->count());
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $this->admin->id,
            'name' => 'api-token',
        ]);
    }

    #[Test]
    public function a_recovery_code_login_leaves_another_users_token_intact(): void
    {
        $this->enableMfaForAdmin();
        $recoveryCode = $this->issueRecoveryCode();

        $otherUser = $this->createTargetUser();
        $otherTokenId = $otherUser->createToken('other-device')->accessToken->id;
        $deviceTokenId = $this->admin->createToken('device-one')->accessToken->id;

        $challenge = $this->requestLoginChallenge();

        $response = $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $recoveryCode,
            'use_recovery_code' => true,
        ])
            ->assertStatus(200)
            ->assertJsonStructure(['token']);

        // The account's own old token is gone and exactly the replacement the
        // response returned remains.
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $deviceTokenId]);

        $replacement = $this->admin->tokens()->sole();

        $this->assertSame('api-token', $replacement->name);
        $this->assertSame($replacement->id, PersonalAccessToken::findToken($response->json('token'))->id);

        // No other account is touched by this recovery event.
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherTokenId]);
        $this->assertSame(1, $otherUser->tokens()->count());
    }
}
