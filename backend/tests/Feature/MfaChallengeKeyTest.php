<?php

namespace Tests\Feature;

use App\Models\MfaRecoveryCode;
use App\Models\User;
use App\Services\MfaChallengeKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SEC-P3-13: the MFA login challenge is stored under a SHA-256 digest of its
 * token, so no cache key, lock name or payload carries a replayable credential.
 *
 * The externally issued token is unchanged, and so is the lifecycle: five
 * minutes, one-time consumption, a five-attempt cap and the same failure
 * responses. Every assertion below goes through the real routes; only the cache
 * store is introspected, and it holds no real credentials.
 */
class MfaChallengeKeyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $password = 'password';

    private string $secret;

    private string $recoveryCode = 'TEST-RECOV-01';

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt($this->password),
            'role' => 'admin',
        ]);

        $this->secret = (new Google2FA())->generateSecretKey(32);
        $this->admin->mfa_secret = Crypt::encryptString($this->secret);
        $this->admin->mfa_enabled_at = now();
        $this->admin->save();

        MfaRecoveryCode::insert([[
            'user_id' => $this->admin->id,
            'code_hash' => Hash::make($this->recoveryCode),
            'created_at' => now(),
            'updated_at' => now(),
        ]]);
    }

    /** Log in once and return the freshly issued challenge token. */
    private function issueChallenge(): string
    {
        $response = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ]);

        $response->assertStatus(200)->assertJson(['mfa_required' => true]);

        return (string) $response->json('challenge');
    }

    private function currentTotp(): string
    {
        return (new Google2FA())->getCurrentOtp($this->secret);
    }

    #[Test]
    public function challenge_issuance_still_succeeds(): void
    {
        $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ])
            ->assertStatus(200)
            ->assertJson(['mfa_required' => true, 'expires_in' => 300])
            ->assertJsonStructure(['challenge']);
    }

    #[Test]
    public function the_client_receives_the_same_token_format_as_before(): void
    {
        $challenge = $this->issueChallenge();

        // Str::random(64): 64 characters, and not a digest-shaped value.
        $this->assertSame(64, strlen($challenge));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{64}$/', $challenge);
        $this->assertNotSame(hash('sha256', $challenge), $challenge);
    }

    #[Test]
    public function the_challenge_is_cached_under_the_sha256_digest(): void
    {
        $challenge = $this->issueChallenge();
        $digestKey = MfaChallengeKey::for($challenge);

        $this->assertSame(
            hash('sha256', $challenge),
            substr($digestKey, strlen('mfa_challenge:')),
            'the value key must be the SHA-256 digest of the token',
        );
        $this->assertTrue(Cache::has($digestKey));

        $payload = Cache::get($digestKey);
        $this->assertIsArray($payload);
        $this->assertSame($this->admin->id, $payload['user_id']);
        $this->assertIsInt($payload['expires_at']);
        $this->assertSame(0, $payload['attempts']);

        // SEC-P3-13A: the payload records the account's current challenge
        // generation, so a later password change, disable or enrollment can
        // refuse it without waiting for its five-minute TTL.
        $this->assertSame(MfaChallengeKey::currentEpoch($this->admin->id), $payload['epoch']);
    }

    #[Test]
    public function the_raw_challenge_token_is_not_a_cache_key(): void
    {
        $challenge = $this->issueChallenge();

        $this->assertFalse(Cache::has("mfa_challenge:{$challenge}"));
        $this->assertNull(Cache::get("mfa_challenge:{$challenge}"));
        $this->assertStringNotContainsString($challenge, MfaChallengeKey::for($challenge));
        $this->assertStringNotContainsString($challenge, MfaChallengeKey::lockFor($challenge));
    }

    #[Test]
    public function verification_resolves_the_challenge_through_the_digest(): void
    {
        $challenge = $this->issueChallenge();

        // A wrong code proves the entry was found and read: an unresolvable key
        // answers "Challenge expired or invalid", not "Invalid code".
        $this->postJson('/api/mfa/verify', ['challenge' => $challenge, 'code' => '000000'])
            ->assertStatus(422)
            ->assertJson(['message' => 'Invalid code.']);
    }

    #[Test]
    public function successful_verification_consumes_the_challenge_as_before(): void
    {
        $challenge = $this->issueChallenge();

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->currentTotp(),
        ])
            ->assertStatus(200)
            ->assertJsonStructure(['user', 'token']);

        $this->assertFalse(Cache::has(MfaChallengeKey::for($challenge)));

        // Replay of the same challenge is refused.
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->currentTotp(),
        ])->assertStatus(422);
    }

    #[Test]
    public function expired_challenges_remain_rejected(): void
    {
        $challenge = 'expired-challenge-token-for-testing';
        Cache::put(MfaChallengeKey::for($challenge), [
            'user_id' => $this->admin->id,
            'expires_at' => now()->subMinute()->getTimestamp(),
            'attempts' => 0,
            'epoch' => MfaChallengeKey::currentEpoch($this->admin->id),
        ], now()->addMinute());

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->currentTotp(),
        ])
            ->assertStatus(422)
            ->assertJson(['message' => 'Challenge expired. Please log in again.']);
    }

    #[Test]
    public function invalid_challenges_remain_rejected(): void
    {
        $this->postJson('/api/mfa/verify', [
            'challenge' => 'no-such-challenge-token',
            'code' => $this->currentTotp(),
        ])
            ->assertStatus(422)
            ->assertJson(['message' => 'Challenge expired or invalid. Please log in again.']);
    }

    #[Test]
    public function recovery_code_verification_is_unchanged(): void
    {
        $challenge = $this->issueChallenge();

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->recoveryCode,
            'use_recovery_code' => true,
        ])
            ->assertStatus(200)
            ->assertJsonStructure(['user', 'token']);

        // The recovery code is single-use, and the challenge is consumed.
        $this->assertSame(1, MfaRecoveryCode::whereNotNull('used_at')->count());
        $this->assertFalse(Cache::has(MfaChallengeKey::for($challenge)));
    }

    #[Test]
    public function a_failed_attempt_rewrites_the_same_digest_key(): void
    {
        $challenge = $this->issueChallenge();
        $digestKey = MfaChallengeKey::for($challenge);

        $this->postJson('/api/mfa/verify', ['challenge' => $challenge, 'code' => '000000'])
            ->assertStatus(422);

        // Read, delete and re-store all landed on the one derived key.
        $this->assertTrue(Cache::has($digestKey));
        $this->assertSame(1, Cache::get($digestKey)['attempts']);
        $this->assertFalse(Cache::has("mfa_challenge:{$challenge}"));

        // A correct code still completes the login after the retry write.
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->currentTotp(),
        ])->assertStatus(200);

        $this->assertFalse(Cache::has($digestKey));
    }

    #[Test]
    public function the_cached_payload_holds_no_token_material(): void
    {
        $challenge = $this->issueChallenge();
        $payload = Cache::get(MfaChallengeKey::for($challenge));

        $this->assertSame(
            ['user_id', 'expires_at', 'attempts', 'epoch'],
            array_keys($payload),
            'the payload must carry only lifecycle fields, never the token',
        );

        foreach ($payload as $value) {
            $this->assertStringNotContainsString(
                $challenge,
                is_scalar($value) ? (string) $value : json_encode($value),
            );
        }
    }

    #[Test]
    public function the_attempt_cap_still_applies(): void
    {
        $challenge = $this->issueChallenge();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/mfa/verify', ['challenge' => $challenge, 'code' => '000000'])
                ->assertStatus(422);
        }

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->currentTotp(),
        ])
            ->assertStatus(429)
            ->assertJson(['message' => 'Too many attempts. Please log in again.']);
    }
}
