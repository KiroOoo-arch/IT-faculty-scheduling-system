<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MfaChallengeKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MfaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private string $password = 'password';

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
    public function valid_credentials_without_mfa_returns_token(): void
    {
        $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ])
            ->assertStatus(200)
            ->assertJsonStructure(['user', 'token']);
    }

    #[Test]
    public function login_with_mfa_enabled_returns_challenge_not_token(): void
    {
        // Enable MFA for the user
        $this->enableMfaForUser();

        $response = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);

        $response->assertStatus(200)
            ->assertJson(['mfa_required' => true])
            ->assertJsonStructure(['challenge', 'expires_in']);

        // Should NOT contain a token
        $this->assertArrayNotHasKey('token', $response->json());
    }

    #[Test]
    public function password_only_login_cannot_access_protected_endpoints_when_mfa_enabled(): void
    {
        $this->enableMfaForUser();

        // Login returns challenge, not token
        $response = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $response->assertJson(['mfa_required' => true]);

        // No token was issued, so protected endpoints should be inaccessible
        $this->getJson('/api/me')->assertStatus(401);
    }

    #[Test]
    public function valid_totp_completes_login(): void
    {
        $secret = $this->enableMfaForUser();

        // Login to get challenge
        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        // Generate valid TOTP code
        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $code = $google2fa->getCurrentOtp($secret);

        // Verify
        $verifyResponse = $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ]);

        $verifyResponse->assertStatus(200)
            ->assertJsonStructure(['user', 'token']);
    }

    #[Test]
    public function invalid_totp_is_rejected(): void
    {
        $this->enableMfaForUser();

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        $verifyResponse = $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '000000',
        ]);

        $verifyResponse->assertStatus(422);

        // The challenge is retained so the user can try again, with its attempt
        // counter incremented and its TTL derived from the integer expiry.
        $retained = Cache::get(MfaChallengeKey::for($challenge));
        $this->assertIsArray($retained, 'A wrong code must retain the challenge for another attempt.');
        $this->assertSame(1, $retained['attempts']);
        $this->assertIsInt($retained['expires_at']);
    }

    #[Test]
    public function expired_challenge_is_rejected(): void
    {
        $this->enableMfaForUser();

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        // Manually expire the challenge
        Cache::forget(MfaChallengeKey::for($challenge));
        Cache::put(MfaChallengeKey::for($challenge), [
            'user_id' => $this->admin->id,
            'expires_at' => now()->subMinute()->getTimestamp(),
            'attempts' => 0,
            'epoch' => MfaChallengeKey::currentEpoch($this->admin->id),
        ], 300);

        $verifyResponse = $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '123456',
        ]);

        $verifyResponse->assertStatus(422);
    }

    #[Test]
    public function reused_challenge_is_rejected(): void
    {
        $secret = $this->enableMfaForUser();

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $code = $google2fa->getCurrentOtp($secret);

        // First verification succeeds
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ])->assertStatus(200);

        // Second verification with same challenge fails
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ])->assertStatus(422);
    }

    #[Test]
    public function invalid_challenge_is_rejected(): void
    {
        $this->postJson('/api/mfa/verify', [
            'challenge' => 'invalid-challenge-token',
            'code' => '123456',
        ])->assertStatus(422);
    }

    #[Test]
    public function recovery_code_completes_login(): void
    {
        $secret = $this->enableMfaForUserWithRecoveryCodes();

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        // Use a recovery code (we need to get one - let's generate and store)
        // For this test, we'll use the first recovery code from the stored list
        $recoveryCodes = Cache::get('test_recovery_codes_' . $this->admin->id);
        $recoveryCode = $recoveryCodes[0];

        $verifyResponse = $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $recoveryCode,
            'use_recovery_code' => true,
        ]);

        $verifyResponse->assertStatus(200)
            ->assertJsonStructure(['user', 'token']);
    }

    #[Test]
    public function recovery_code_cannot_be_reused(): void
    {
        $secret = $this->enableMfaForUserWithRecoveryCodes();
        $recoveryCodes = Cache::get('test_recovery_codes_' . $this->admin->id);
        $recoveryCode = $recoveryCodes[0];

        // First use
        $loginResponse1 = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge1 = $loginResponse1->json('challenge');

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge1,
            'code' => $recoveryCode,
            'use_recovery_code' => true,
        ])->assertStatus(200);

        // Second use with new login
        $loginResponse2 = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge2 = $loginResponse2->json('challenge');

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge2,
            'code' => $recoveryCode,
            'use_recovery_code' => true,
        ])->assertStatus(422);
    }

    #[Test]
    public function totp_secret_is_encrypted_in_database(): void
    {
        $this->enableMfaForUser();

        $user = User::find($this->admin->id);
        $storedSecret = $user->mfa_secret;

        // The stored value should not be a valid TOTP secret (it's encrypted)
        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        // Encrypted string won't be a valid base32 secret
        $this->assertNotEquals($storedSecret, Crypt::decryptString($storedSecret));
        // But decryption should work
        $decrypted = Crypt::decryptString($storedSecret);
        $this->assertNotEmpty($decrypted);
    }

    #[Test]
    public function enrollment_requires_successful_code_verification(): void
    {
        // Start enrollment
        $this->actingAs($this->admin, 'sanctum');

        $enrollResponse = $this->postJson('/api/mfa/enroll', [
            'password' => $this->password,
        ]);
        $enrollResponse->assertStatus(200)
            ->assertJsonStructure(['enrollment_token', 'secret', 'qr_code_svg']);

        $enrollmentToken = $enrollResponse->json('enrollment_token');

        // Try to confirm with invalid code
        $confirmResponse = $this->postJson('/api/mfa/enroll/confirm', [
            'enrollment_token' => $enrollmentToken,
            'code' => '000000',
        ]);
        $confirmResponse->assertStatus(422);

        // MFA should not be enabled
        $this->admin->refresh();
        $this->assertFalse($this->admin->hasMfaEnabled());
    }

    #[Test]
    public function unauthorized_users_cannot_manage_mfa(): void
    {
        // Non-admin user
        $nonAdmin = User::create([
            'name' => 'Faculty User',
            'email' => 'faculty@test.local',
            'password' => bcrypt('password'),
            'role' => 'faculty',
        ]);

        $this->actingAs($nonAdmin, 'sanctum')
            ->getJson('/api/mfa/status')
            ->assertStatus(403);
    }

    #[Test]
    public function non_admins_cannot_reach_any_mfa_management_endpoint(): void
    {
        // The MFA routes sit outside the `admin` middleware group so an
        // administrator who has not enrolled yet can reach them; the role half
        // of that middleware is therefore enforced by the controller itself
        // (SEC-P3-04).
        $nonAdmin = User::create([
            'name' => 'Faculty User',
            'email' => 'faculty-mfa@test.local',
            'password' => bcrypt('password'),
            'role' => 'faculty',
        ]);

        $this->actingAs($nonAdmin, 'sanctum');

        $this->postJson('/api/mfa/enroll', ['password' => 'password'])
            ->assertStatus(403)
            ->assertJsonPath('message', 'Forbidden. Admin access required.');

        $this->postJson('/api/mfa/enroll/confirm', [
            'enrollment_token' => str_repeat('a', 64),
            'code' => '123456',
        ])->assertStatus(403);

        $this->postJson('/api/mfa/recovery-codes/regenerate', [
            'password' => 'password',
            'code' => '123456',
        ])->assertStatus(403);

        $this->postJson('/api/mfa/disable', [
            'password' => 'password',
            'code' => '123456',
        ])->assertStatus(403);

        $this->getJson('/api/mfa/status')->assertStatus(403);

        // Refused before any password, code or enrollment state was touched.
        $nonAdmin->refresh();
        $this->assertNull($nonAdmin->mfa_secret);
        $this->assertNull($nonAdmin->mfa_enabled_at);
        $this->assertSame(0, $nonAdmin->mfaRecoveryCodes()->count());
    }

    #[Test]
    public function mfa_cannot_be_disabled_without_reauthentication(): void
    {
        $this->enableMfaForUser();

        $this->actingAs($this->admin, 'sanctum');

        // Try to disable without password (should fail validation)
        $this->postJson('/api/mfa/disable', [
            'code' => '123456',
        ])->assertStatus(422);
    }

    #[Test]
    public function mfa_status_returns_correct_info(): void
    {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->getJson('/api/mfa/status');
        $response->assertStatus(200)
            ->assertJson(['mfa_enabled' => false, 'recovery_codes_remaining' => 0]);
    }

    #[Test]
    public function old_token_stops_working_after_mfa_enrollment(): void
    {
        // Issue a token before MFA enrollment
        $oldToken = $this->admin->createToken('pre-mfa-token')->plainTextToken;

        // Use a separate token for enrollment requests
        $enrollToken = $this->admin->createToken('enroll-token')->plainTextToken;

        $enrollResponse = $this->withHeader('Authorization', 'Bearer ' . $enrollToken)
            ->postJson('/api/mfa/enroll', [
                'password' => $this->password,
            ]);
        $enrollResponse->assertStatus(200);
        $enrollmentToken = $enrollResponse->json('enrollment_token');
        $secret = $enrollResponse->json('secret');

        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $code = $google2fa->getCurrentOtp($secret);

        $this->withHeader('Authorization', 'Bearer ' . $enrollToken)
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enrollmentToken,
                'code' => $code,
            ])->assertStatus(200);

        // Old token should no longer work (tokens deleted during enrollment).
        // Verified at the database level: token was deleted by enrollConfirm.
        $this->assertDatabaseMissing('personal_access_tokens', [
            'token' => hash('sha256', explode('|', $oldToken)[1]),
        ]);
        // Also verify no tokens remain for this user.
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function challenge_cannot_be_consumed_twice(): void
    {
        $secret = $this->enableMfaForUser();

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $code = $google2fa->getCurrentOtp($secret);

        // First consumption succeeds
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ])->assertStatus(200);

        // Second consumption fails (challenge already consumed)
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ])->assertStatus(422);
    }

    #[Test]
    public function concurrent_challenge_consumption_issues_only_one_token(): void
    {
        $secret = $this->enableMfaForUser();

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $code = $google2fa->getCurrentOtp($secret);

        // Simulate two sequential requests (true concurrency not available in PHPUnit).
        // The lock ensures only the first can consume the challenge.
        $first = $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ]);
        $second = $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ]);

        // Exactly one must succeed
        $statuses = [$first->status(), $second->status()];
        $this->assertContains(200, $statuses, 'At least one request should succeed');
        $this->assertContains(422, $statuses, 'The second request should be rejected');

        // Only one token should have been issued
        $this->assertCount(1, $this->admin->fresh()->tokens);
    }

    #[Test]
    public function mfa_disable_invalidates_recovery_codes(): void
    {
        $secret = $this->enableMfaForUser();
        $oldRecoveryCodes = Cache::get('test_recovery_codes_' . $this->admin->id);

        $this->actingAs($this->admin, 'sanctum');

        // Disable MFA using TOTP code
        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $code = $google2fa->getCurrentOtp($secret);

        $this->postJson('/api/mfa/disable', [
            'password' => $this->password,
            'code' => $code,
        ])->assertStatus(200);

        // MFA should be disabled
        $this->admin->refresh();
        $this->assertFalse($this->admin->hasMfaEnabled());

        // Recovery codes should be deleted
        $this->assertCount(0, $this->admin->mfaRecoveryCodes);

        // Old recovery code should not work (no MFA to verify against)
        // Re-enable MFA
        $enrollResponse = $this->postJson('/api/mfa/enroll', [
            'password' => $this->password,
        ]);
        $enrollResponse->assertStatus(200);
        $enrollmentToken = $enrollResponse->json('enrollment_token');
        $newSecret = $enrollResponse->json('secret');
        $newCode = $google2fa->getCurrentOtp($newSecret);

        $this->postJson('/api/mfa/enroll/confirm', [
            'enrollment_token' => $enrollmentToken,
            'code' => $newCode,
        ])->assertStatus(200);

        // Old recovery code should not work for login
        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        if ($oldRecoveryCodes && count($oldRecoveryCodes) > 0) {
            $this->postJson('/api/mfa/verify', [
                'challenge' => $challenge,
                'code' => $oldRecoveryCodes[0],
                'use_recovery_code' => true,
            ])->assertStatus(422);
        }
    }

    #[Test]
    public function password_only_login_cannot_bypass_mfa(): void
    {
        $this->enableMfaForUser();

        // Login returns challenge, not token
        $response = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $response->assertStatus(200)
            ->assertJson(['mfa_required' => true]);

        // No token in response
        $this->assertArrayNotHasKey('token', $response->json());

        // Cannot access protected routes without MFA verification
        $this->getJson('/api/me')->assertStatus(401);
    }

    #[Test]
    public function recovery_code_regeneration_invalidates_old_codes(): void
    {
        $this->enableMfaForUser();
        $oldCodes = Cache::get('test_recovery_codes_' . $this->admin->id);

        $this->actingAs($this->admin, 'sanctum');

        // Get a valid TOTP code for regeneration
        $secret = Crypt::decryptString($this->admin->mfa_secret);
        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $code = $google2fa->getCurrentOtp($secret);

        // Regenerate
        $regenResponse = $this->postJson('/api/mfa/recovery-codes/regenerate', [
            'password' => $this->password,
            'code' => $code,
        ]);
        $regenResponse->assertStatus(200);
        $newCodes = $regenResponse->json('recovery_codes');

        // Old codes should no longer work
        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $oldCodes[0],
            'use_recovery_code' => true,
        ])->assertStatus(422);
    }

    #[Test]
    public function rate_limiting_blocks_excessive_attempts(): void
    {
        $this->enableMfaForUser();

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        // Make 5 failed attempts
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/mfa/verify', [
                'challenge' => $challenge,
                'code' => '000000',
            ]);
        }

        // 6th attempt should be blocked
        $response = $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '000000',
        ]);
        $response->assertStatus(429);
    }

    #[Test]
    public function enrollment_success_enables_mfa_and_returns_recovery_codes(): void
    {
        $this->actingAs($this->admin, 'sanctum');

        $enrollResponse = $this->postJson('/api/mfa/enroll', [
            'password' => $this->password,
        ]);
        $enrollResponse->assertStatus(200);

        $enrollmentToken = $enrollResponse->json('enrollment_token');
        $secret = $enrollResponse->json('secret');

        // Generate valid code
        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $code = $google2fa->getCurrentOtp($secret);

        $confirmResponse = $this->postJson('/api/mfa/enroll/confirm', [
            'enrollment_token' => $enrollmentToken,
            'code' => $code,
        ]);

        $confirmResponse->assertStatus(200)
            ->assertJsonStructure(['message', 'recovery_codes']);

        $recoveryCodes = $confirmResponse->json('recovery_codes');
        $this->assertCount(10, $recoveryCodes);

        // Verify MFA is now enabled
        $this->admin->refresh();
        $this->assertTrue($this->admin->hasMfaEnabled());

        // Verify recovery codes are stored hashed
        $this->admin->load('mfaRecoveryCodes');
        $this->assertCount(10, $this->admin->mfaRecoveryCodes);
    }

    #[Test]
    public function login_challenge_stores_an_integer_expiry_of_five_minutes(): void
    {
        $this->enableMfaForUser();

        $response = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ])->assertStatus(200)
            ->assertJson(['mfa_required' => true, 'expires_in' => 300]);

        $challenge = $response->json('challenge');
        $cached = Cache::get(MfaChallengeKey::for($challenge));

        $this->assertIsArray($cached);
        $this->assertIsInt($cached['expires_at'], 'The cached expiry must be a scalar Unix timestamp.');
        $this->assertEqualsWithDelta(now()->getTimestamp() + 300, $cached['expires_at'], 5);
    }

    #[Test]
    public function integer_expiry_reaches_totp_verification(): void
    {
        $secret = $this->enableMfaForUser();
        $challenge = 'integer-expiry-challenge';

        Cache::put(MfaChallengeKey::for($challenge), [
            'user_id' => $this->admin->id,
            'expires_at' => now()->addMinutes(5)->getTimestamp(),
            'attempts' => 0,
            'epoch' => MfaChallengeKey::currentEpoch($this->admin->id),
        ], 300);

        $code = (new \PragmaRX\Google2FA\Google2FA())->getCurrentOtp($secret);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ])
            ->assertStatus(200)
            ->assertJsonStructure(['user', 'token']);
    }

    #[Test]
    public function malformed_expiry_returns_422_not_500(): void
    {
        $this->enableMfaForUser();
        $challenge = 'malformed-expiry-challenge';

        Cache::put(MfaChallengeKey::for($challenge), [
            'user_id' => $this->admin->id,
            'expires_at' => 'not-a-timestamp',
            'attempts' => 0,
            'epoch' => MfaChallengeKey::currentEpoch($this->admin->id),
        ], 300);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '123456',
        ])->assertStatus(422);
    }

    #[Test]
    public function non_stringable_object_expiry_returns_422_not_500(): void
    {
        $this->enableMfaForUser();
        $challenge = 'object-expiry-challenge';

        // A cached object (the shape an older entry could take, including the
        // __PHP_Incomplete_Class that caused the HTTP 500) must never be cast.
        Cache::put(MfaChallengeKey::for($challenge), [
            'user_id' => $this->admin->id,
            'expires_at' => new \stdClass(),
            'attempts' => 0,
            'epoch' => MfaChallengeKey::currentEpoch($this->admin->id),
        ], 300);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '123456',
        ])->assertStatus(422);
    }

    #[Test]
    public function null_expiry_returns_422_not_500(): void
    {
        $this->enableMfaForUser();
        $challenge = 'null-expiry-challenge';

        Cache::put(MfaChallengeKey::for($challenge), [
            'user_id' => $this->admin->id,
            'expires_at' => null,
            'attempts' => 0,
            'epoch' => MfaChallengeKey::currentEpoch($this->admin->id),
        ], 300);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '123456',
        ])->assertStatus(422);
    }

    #[Test]
    public function mfa_disable_revokes_all_of_the_users_bearer_tokens(): void
    {
        $secret = $this->enableMfaForUser();

        // Two devices signed in while MFA was enabled.
        $this->admin->createToken('device-one');
        $this->admin->createToken('device-two');
        $this->assertDatabaseCount('personal_access_tokens', 2);

        $code = (new \PragmaRX\Google2FA\Google2FA())->getCurrentOtp($secret);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => $this->password,
                'code' => $code,
            ])
            ->assertStatus(200)
            ->assertJson(['message' => 'MFA disabled successfully.']);

        // Every token issued before the disable is gone.
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertCount(0, $this->admin->fresh()->tokens);
    }

    #[Test]
    public function mfa_disable_leaves_another_users_token_intact(): void
    {
        $secret = $this->enableMfaForUser();

        $other = User::create([
            'name' => 'Faculty User',
            'email' => 'other@test.local',
            'password' => bcrypt($this->password),
            'role' => 'faculty',
        ]);
        $otherTokenId = $other->createToken('other-device')->accessToken->id;
        $this->admin->createToken('admin-device');

        $code = (new \PragmaRX\Google2FA\Google2FA())->getCurrentOtp($secret);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => $this->password,
                'code' => $code,
            ])->assertStatus(200);

        // The other user's token is untouched; only the target user's is revoked.
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $otherTokenId,
            'tokenable_id' => $other->id,
        ]);
    }

    #[Test]
    public function mfa_disable_with_an_incorrect_password_preserves_tokens_and_mfa(): void
    {
        $secret = $this->enableMfaForUser();
        $tokenId = $this->admin->createToken('admin-device')->accessToken->id;

        $code = (new \PragmaRX\Google2FA\Google2FA())->getCurrentOtp($secret);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => 'not-the-password',
                'code' => $code,
            ])->assertStatus(401);

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $tokenId]);
        $this->admin->refresh();
        $this->assertTrue($this->admin->hasMfaEnabled());
        $this->assertNotNull($this->admin->mfa_secret);
    }

    #[Test]
    public function mfa_disable_with_an_invalid_code_preserves_tokens_and_mfa(): void
    {
        $this->enableMfaForUser();
        $tokenId = $this->admin->createToken('admin-device')->accessToken->id;

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => $this->password,
                'code' => '000000',
            ])->assertStatus(422);

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $tokenId]);
        $this->admin->refresh();
        $this->assertTrue($this->admin->hasMfaEnabled());
        $this->assertNotNull($this->admin->mfa_secret);
    }

    #[Test]
    public function admin_endpoints_are_restricted_after_mfa_is_disabled(): void
    {
        $secret = $this->enableMfaForUser();
        $code = (new \PragmaRX\Google2FA\Google2FA())->getCurrentOtp($secret);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => $this->password,
                'code' => $code,
            ])->assertStatus(200);

        // Authenticated, but back in the restricted state: admin routes are blocked
        // until MFA is enrolled again.
        $this->actingAs($this->admin->fresh(), 'sanctum')
            ->getJson('/api/faculties')
            ->assertStatus(403)
            ->assertJson(['mfa_enrolled' => false]);
    }

    // Helper methods

    private function enableMfaForUser(): string
    {
        $secret = (new \PragmaRX\Google2FA\Google2FA())->generateSecretKey(32);
        $this->admin->mfa_secret = Crypt::encryptString($secret);
        $this->admin->mfa_enabled_at = now();
        $this->admin->save();

        // Generate recovery codes
        $hashedCodes = [];
        for ($i = 0; $i < 10; $i++) {
            $code = strtoupper(\Illuminate\Support\Str::random(4) . '-' . \Illuminate\Support\Str::random(4));
            $hashedCodes[] = [
                'user_id' => $this->admin->id,
                'code_hash' => \Illuminate\Support\Facades\Hash::make($code),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        \App\Models\MfaRecoveryCode::insert($hashedCodes);

        // Store recovery codes in cache for test access
        $codes = [];
        for ($i = 0; $i < 10; $i++) {
            $codes[] = strtoupper(\Illuminate\Support\Str::random(4) . '-' . \Illuminate\Support\Str::random(4));
        }
        // Re-generate matching codes
        $realCodes = [];
        $realHashed = [];
        for ($i = 0; $i < 10; $i++) {
            $code = strtoupper(\Illuminate\Support\Str::random(4) . '-' . \Illuminate\Support\Str::random(4));
            $realCodes[] = $code;
            $realHashed[] = [
                'user_id' => $this->admin->id,
                'code_hash' => \Illuminate\Support\Facades\Hash::make($code),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        // Clear existing and insert real ones
        \App\Models\MfaRecoveryCode::where('user_id', $this->admin->id)->delete();
        \App\Models\MfaRecoveryCode::insert($realHashed);
        Cache::put('test_recovery_codes_' . $this->admin->id, $realCodes, 3600);

        return $secret;
    }

    private function enableMfaForUserWithRecoveryCodes(): string
    {
        return $this->enableMfaForUser();
    }

    #[Test]
    public function mfa_enabled_login_does_not_establish_a_session_or_token(): void
    {
        $this->enableMfaForUser();

        $response = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);

        $response->assertStatus(200)
            ->assertJson(['mfa_required' => true])
            ->assertJsonStructure(['challenge', 'expires_in']);

        $this->assertArrayNotHasKey('token', $response->json());
        $this->assertGuest('web');
    }

    #[Test]
    public function successful_totp_verification_establishes_a_session(): void
    {
        $secret = $this->enableMfaForUser();

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $code = $google2fa->getCurrentOtp($secret);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ], [
            'Origin' => 'http://localhost:5173',
        ])
            ->assertStatus(200)
            ->assertJsonStructure(['user', 'token']);

        $this->assertAuthenticated('web');
        $this->getJson('/api/me', [
            'Origin' => 'http://localhost:5173',
        ])
            ->assertStatus(200)
            ->assertJsonPath('email', 'admin@test.local');
    }

    #[Test]
    public function invalid_totp_does_not_establish_a_session(): void
    {
        $this->enableMfaForUser();

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '000000',
        ])->assertStatus(422);

        $this->assertGuest('web');
    }

    #[Test]
    public function successful_recovery_code_use_establishes_a_session(): void
    {
        $this->enableMfaForUserWithRecoveryCodes();
        $recoveryCodes = Cache::get('test_recovery_codes_' . $this->admin->id);
        $recoveryCode = $recoveryCodes[0];

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $recoveryCode,
            'use_recovery_code' => true,
        ], [
            'Origin' => 'http://localhost:5173',
        ])
            ->assertStatus(200)
            ->assertJsonStructure(['user', 'token']);

        $this->assertAuthenticated('web');
    }

    #[Test]
    public function reused_recovery_code_does_not_establish_a_session(): void
    {
        $this->enableMfaForUserWithRecoveryCodes();
        $recoveryCodes = Cache::get('test_recovery_codes_' . $this->admin->id);
        $recoveryCode = $recoveryCodes[0];

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $challenge = $loginResponse->json('challenge');

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $recoveryCode,
            'use_recovery_code' => true,
        ])->assertStatus(200);

        // New login and reuse attempt.
        $secondLogin = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);
        $secondChallenge = $secondLogin->json('challenge');

        $this->postJson('/api/mfa/verify', [
            'challenge' => $secondChallenge,
            'code' => $recoveryCode,
            'use_recovery_code' => true,
        ])->assertStatus(422);

        $this->assertGuest('web');
    }

    // SEC-P3-13A -- challenge isolation, invalidation and cache failures.

    private function loginChallengeFor(string $email, string $password = 'password'): string
    {
        return (string) $this->postJson('/api/login', [
            'email' => $email,
            'password' => $password,
        ])
            ->assertStatus(200)
            ->assertJson(['mfa_required' => true])
            ->json('challenge');
    }

    private function currentCode(string $secret): string
    {
        return (new \PragmaRX\Google2FA\Google2FA())->getCurrentOtp($secret);
    }

    /** A second enrolled administrator, with its own TOTP secret. */
    private function secondEnrolledAdmin(): array
    {
        $other = User::create([
            'name' => 'Second Administrator',
            'email' => 'second-admin@test.local',
            'password' => bcrypt($this->password),
            'role' => 'admin',
        ]);

        $secret = (new \PragmaRX\Google2FA\Google2FA())->generateSecretKey(32);
        $other->mfa_secret = Crypt::encryptString($secret);
        $other->mfa_enabled_at = now();
        $other->save();

        return [$other, $secret];
    }

    #[Test]
    public function a_challenge_for_one_account_cannot_authenticate_another(): void
    {
        $adminSecret = $this->enableMfaForUser();
        [$other, $otherSecret] = $this->secondEnrolledAdmin();

        $challenge = $this->loginChallengeFor('admin@test.local');

        // The account comes from the challenge payload, so another account's
        // valid second factor cannot complete this sign-in.
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->currentCode($otherSecret),
        ])->assertStatus(422);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->currentCode($adminSecret),
        ])
            ->assertStatus(200)
            ->assertJsonPath('user.id', $this->admin->id);

        $this->assertCount(1, $this->admin->fresh()->tokens);
        $this->assertCount(0, $other->fresh()->tokens);
    }

    #[Test]
    public function a_password_change_invalidates_outstanding_challenges(): void
    {
        $secret = $this->enableMfaForUser();
        $challenge = $this->loginChallengeFor('admin@test.local');

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/users/{$this->admin->id}", [
                'password' => 'brand-new-password-2026',
                'current_password' => $this->password,
            ])->assertStatus(200);

        // The challenge is unexpired and the account still has MFA enabled, so
        // only the rotated account generation can refuse it.
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->currentCode($secret),
        ])
            ->assertStatus(422)
            ->assertJson(['message' => 'Challenge expired or invalid. Please log in again.']);

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertGuest('web');
    }

    #[Test]
    public function disabling_mfa_invalidates_outstanding_challenges(): void
    {
        $secret = $this->enableMfaForUser();
        $challenge = $this->loginChallengeFor('admin@test.local');

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => $this->password,
                'code' => $this->currentCode($secret),
            ])->assertStatus(200);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->currentCode($secret),
        ])->assertStatus(422);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function re_enabling_mfa_cannot_revive_an_old_challenge(): void
    {
        $secret = $this->enableMfaForUser();
        $challenge = $this->loginChallengeFor('admin@test.local');

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => $this->password,
                'code' => $this->currentCode($secret),
            ])->assertStatus(200);

        $enrollResponse = $this->actingAs($this->admin->fresh(), 'sanctum')
            ->postJson('/api/mfa/enroll', ['password' => $this->password]);
        $enrollResponse->assertStatus(200);

        $newSecret = (string) $enrollResponse->json('secret');

        $this->actingAs($this->admin->fresh(), 'sanctum')
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enrollResponse->json('enrollment_token'),
                'code' => $this->currentCode($newSecret),
            ])->assertStatus(200);

        $this->assertTrue($this->admin->fresh()->hasMfaEnabled());

        // The old challenge is unexpired and the account is enrolled again, but
        // its generation predates both the disable and the enrollment.
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->currentCode($newSecret),
        ])
            ->assertStatus(422)
            ->assertJson(['message' => 'Challenge expired or invalid. Please log in again.']);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function invalidating_one_accounts_challenge_leaves_another_accounts_challenge_usable(): void
    {
        $secret = $this->enableMfaForUser();
        $challenge = $this->loginChallengeFor('admin@test.local');

        $other = User::create([
            'name' => 'Third Administrator',
            'email' => 'third-admin@test.local',
            'password' => bcrypt($this->password),
            'role' => 'admin',
        ]);

        // Rotating another account's credential must not touch this account's
        // pending challenge: the generation key is derived per account.
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/users/{$other->id}", [
                'password' => 'third-new-password-2026',
                'current_password' => $this->password,
            ])->assertStatus(200);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->currentCode($secret),
        ])
            ->assertStatus(200)
            ->assertJsonPath('user.id', $this->admin->id);
    }

    #[Test]
    public function issuing_a_new_challenge_leaves_the_earlier_one_usable(): void
    {
        // Documented F2 decision: more than one challenge per account may be
        // outstanding. Single-active-challenge was rejected because anyone who
        // knows the password could invalidate a legitimate user's pending
        // challenge at will (an account-level denial of service), and it would
        // break two tabs or two devices signing in at once.
        $secret = $this->enableMfaForUser();

        $first = $this->loginChallengeFor('admin@test.local');
        $second = $this->loginChallengeFor('admin@test.local');

        $this->assertNotSame($first, $second);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $first,
            'code' => $this->currentCode($secret),
        ])->assertStatus(200);
    }

    /**
     * Replace the cache facade with one whose read of a single challenge key
     * fails the way a database or Redis store fails: a QueryException from the
     * backend. Everything else is delegated to the real array store, so the
     * route throttle and the account generation keep working.
     */
    private function failChallengeCacheRead(string $challengeKey): void
    {
        $real = Cache::store();

        Cache::swap(new class($real, $challengeKey)
        {
            public function __construct(
                private \Illuminate\Contracts\Cache\Repository $real,
                private string $failingKey,
            ) {}

            public function get(string $key, mixed $default = null): mixed
            {
                if ($key === $this->failingKey) {
                    throw new \Illuminate\Database\QueryException(
                        'sqlite',
                        'select * from cache where key = ?',
                        [],
                        new \RuntimeException('connection refused at secret-cache-host'),
                    );
                }

                return $this->real->get($key, $default);
            }

            public function lock(string $name, int $seconds = 0, ?string $owner = null): mixed
            {
                return $this->real->lock($name, $seconds, $owner);
            }

            public function forget(string $key): bool
            {
                return $this->real->forget($key);
            }

            public function put(string $key, mixed $value, mixed $ttl = null): bool
            {
                return $this->real->put($key, $value, $ttl);
            }
        });
    }

    #[Test]
    public function a_cache_failure_during_verification_issues_no_token(): void
    {
        $this->enableMfaForUser();
        $challenge = $this->loginChallengeFor('admin@test.local');

        $this->failChallengeCacheRead(MfaChallengeKey::for($challenge));

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '000000',
        ])
            ->assertStatus(503)
            ->assertJson(['message' => 'Sign-in is temporarily unavailable. Please try again shortly.']);

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertGuest('web');
    }

    #[Test]
    public function a_cache_failure_is_logged_without_exception_details(): void
    {
        $this->enableMfaForUser();
        $challenge = $this->loginChallengeFor('admin@test.local');

        $this->failChallengeCacheRead(MfaChallengeKey::for($challenge));

        Log::spy();

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '000000',
        ])->assertStatus(503);

        Log::shouldHaveReceived('warning')->once()->withArgs(
            function (string $message, array $context = []) use ($challenge): bool {
                $this->assertSame('MFA challenge verification unavailable: cache store failure.', $message);
                $this->assertSame(['failure_category' => 'mfa_challenge_cache_unavailable'], $context);

                $recorded = $message . ' ' . json_encode($context);
                $this->assertStringNotContainsString('secret-cache-host', $recorded);
                $this->assertStringNotContainsString('select * from cache', $recorded);
                $this->assertStringNotContainsString($challenge, $recorded);

                return true;
            },
        );
    }
}
