<?php

namespace Tests\Feature;

use App\Models\MfaRecoveryCode;
use App\Models\User;
use App\Services\MfaChallengeKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * SEC-RECOVER-MFA-06: MFA enrollment and disable must never be reported as
 * successful unless outstanding MFA challenges that predate them can be
 * invalidated.
 */
class MfaLifecycleChallengeInvalidationTest extends TestCase
{
    use RefreshDatabase;

    // secret-scan:allow-next — synthetic admin password fixture for MFA lifecycle invalidation tests
    private const ADMIN_PASSWORD = 'admin-password-2026';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Department Head',
            'email' => 'admin-mfa@test.local',
            'password' => Hash::make(self::ADMIN_PASSWORD),
            'role' => 'admin',
        ]);
    }

    private function enableMfaForAdmin(string $recoveryCode = 'RECOV-1234'): string
    {
        $secret = (new Google2FA())->generateSecretKey(32);

        $this->admin->forceFill([
            'mfa_secret' => Crypt::encryptString($secret),
            'mfa_enabled_at' => now(),
        ])->save();

        MfaRecoveryCode::insert([[
            'user_id' => $this->admin->id,
            'code_hash' => Hash::make($recoveryCode),
            'created_at' => now(),
            'updated_at' => now(),
        ]]);

        return $secret;
    }

    private function issueChallengeForAdmin(): string
    {
        $response = $this->postJson('/api/login', [
            'email' => 'admin-mfa@test.local',
            'password' => self::ADMIN_PASSWORD,
        ]);

        $response->assertStatus(200)->assertJson(['mfa_required' => true]);

        return (string) $response->json('challenge');
    }

    private function startEnrollment(): array
    {
        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/enroll', [
                'password' => self::ADMIN_PASSWORD,
            ]);

        $response->assertStatus(200)->assertJsonStructure(['enrollment_token', 'secret']);

        return [
            'enrollment_token' => (string) $response->json('enrollment_token'),
            'secret' => (string) $response->json('secret'),
        ];
    }

    /**
     * Replace the cache repository with one whose put() for the epoch key
     * throws a QueryException, simulating a cache-store outage.
     */
    private function failEpochPut(int|string $userId): void
    {
        $manager = app('cache');
        $store = Cache::store();
        $failingKey = MfaChallengeKey::epochFor($userId);

        Cache::swap(new class($manager, $store, $failingKey) {
            public function __construct(
                private mixed $manager,
                private \Illuminate\Contracts\Cache\Repository $store,
                private string $failingKey,
            ) {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->store->get($key, $default);
            }

            public function add(string $key, mixed $value, mixed $ttl = null): bool
            {
                return $this->store->add($key, $value, $ttl);
            }

            public function lock(string $name, int $seconds = 0, ?string $owner = null): mixed
            {
                return $this->store->lock($name, $seconds, $owner);
            }

            public function forget(string $key): bool
            {
                return $this->store->forget($key);
            }

            public function driver(mixed $driver = null): mixed
            {
                return $this->manager->driver($driver);
            }

            public function store(mixed $name = null): mixed
            {
                return $this->manager->store($name);
            }

            public function put(string $key, mixed $value, mixed $ttl = null): bool
            {
                if ($key === $this->failingKey) {
                    throw new QueryException(
                        'sqlite',
                        'insert into cache (key, value, expiration) values (?, ?, ?)',
                        [],
                        new \RuntimeException('connection refused at secret-cache-host'),
                    );
                }

                return $this->store->put($key, $value, $ttl);
            }
        });
    }

    #[Test]
    public function enrollment_cannot_report_success_when_epoch_invalidation_fails(): void
    {
        $enrollment = $this->startEnrollment();
        $code = (new Google2FA())->getCurrentOtp($enrollment['secret']);
        $this->failEpochPut($this->admin->id);

        Log::spy();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enrollment['enrollment_token'],
                'code' => $code,
            ])
            ->assertStatus(503)
            ->assertJson(['message' => 'Service temporarily unavailable. Please try again shortly.']);

        Log::shouldHaveReceived('warning')->once()->withArgs(
            function (string $message, array $context = []) use ($enrollment): bool {
                $this->assertSame(['failure_category' => 'mfa_challenge_epoch_unavailable'], $context);
                $recorded = $message . ' ' . json_encode($context);
                $this->assertStringNotContainsString('secret-cache-host', $recorded);
                $this->assertStringNotContainsString($enrollment['secret'], $recorded);

                return true;
            },
        );
    }

    #[Test]
    public function failed_enrollment_invalidation_does_not_activate_mfa_or_revoke_tokens(): void
    {
        $tokenId = $this->admin->createToken('restricted-session')->accessToken->id;
        $enrollment = $this->startEnrollment();
        $code = (new Google2FA())->getCurrentOtp($enrollment['secret']);
        $this->failEpochPut($this->admin->id);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enrollment['enrollment_token'],
                'code' => $code,
            ])
            ->assertStatus(503);

        $fresh = $this->admin->fresh();
        $this->assertNull($fresh->mfa_enabled_at);
        $this->assertFalse($fresh->hasMfaEnabled());
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $tokenId]);
    }

    #[Test]
    public function failed_enrollment_invalidation_does_not_create_recovery_codes(): void
    {
        $enrollment = $this->startEnrollment();
        $code = (new Google2FA())->getCurrentOtp($enrollment['secret']);
        $this->failEpochPut($this->admin->id);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enrollment['enrollment_token'],
                'code' => $code,
            ])
            ->assertStatus(503);

        $this->assertSame(0, MfaRecoveryCode::where('user_id', $this->admin->id)->count());
    }

    #[Test]
    public function successful_enrollment_invalidates_prior_challenges_and_blocks_token_issuance(): void
    {
        // Simulate an outstanding challenge from an earlier MFA state (e.g.
        // carried over before a disable and subsequent re-enrollment).
        $oldChallenge = 'pre-enrollment-challenge-token';
        Cache::put(MfaChallengeKey::for($oldChallenge), [
            'user_id' => $this->admin->id,
            'expires_at' => now()->addMinutes(5)->getTimestamp(),
            'attempts' => 0,
            'epoch' => MfaChallengeKey::currentEpoch($this->admin->id),
        ], 300);

        $enrollment = $this->startEnrollment();
        $code = (new Google2FA())->getCurrentOtp($enrollment['secret']);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enrollment['enrollment_token'],
                'code' => $code,
            ])
            ->assertStatus(200)
            ->assertJsonStructure(['message', 'recovery_codes']);

        $this->assertTrue($this->admin->fresh()->hasMfaEnabled());
        $this->assertSame(10, MfaRecoveryCode::where('user_id', $this->admin->id)->count());

        // The pre-enrollment challenge cannot be verified or obtain a token.
        $this->postJson('/api/mfa/verify', [
            'challenge' => $oldChallenge,
            'code' => (new Google2FA())->getCurrentOtp($enrollment['secret']),
        ])->assertStatus(422);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function disable_cannot_report_success_when_epoch_invalidation_fails(): void
    {
        $secret = $this->enableMfaForAdmin();
        $code = (new Google2FA())->getCurrentOtp($secret);
        $this->failEpochPut($this->admin->id);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => self::ADMIN_PASSWORD,
                'code' => $code,
            ])
            ->assertStatus(503)
            ->assertJson(['message' => 'Service temporarily unavailable. Please try again shortly.']);
    }

    #[Test]
    public function failed_disable_invalidation_preserves_mfa_credentials_tokens_and_recovery_codes(): void
    {
        $this->enableMfaForAdmin('RECOV-KEEP-01');
        $tokenId = $this->admin->createToken('active-session')->accessToken->id;
        $this->failEpochPut($this->admin->id);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => self::ADMIN_PASSWORD,
                'code' => 'RECOV-KEEP-01',
                'use_recovery_code' => true,
            ])
            ->assertStatus(503);

        $fresh = $this->admin->fresh();
        $this->assertTrue($fresh->hasMfaEnabled());
        $this->assertNotNull($fresh->mfa_secret);
        $this->assertNotNull($fresh->mfa_enabled_at);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $tokenId]);

        $recoveryCode = MfaRecoveryCode::where('user_id', $this->admin->id)->first();
        $this->assertNotNull($recoveryCode);
        $this->assertNull($recoveryCode->used_at);
    }

    #[Test]
    public function successful_disable_invalidates_challenges_and_blocks_token_issuance_even_after_reenrollment(): void
    {
        $secret = $this->enableMfaForAdmin();
        $challenge = $this->issueChallengeForAdmin();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => self::ADMIN_PASSWORD,
                'code' => (new Google2FA())->getCurrentOtp($secret),
            ])
            ->assertStatus(200);

        $this->assertFalse($this->admin->fresh()->hasMfaEnabled());

        // Old challenge cannot obtain a token while MFA is disabled.
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => (new Google2FA())->getCurrentOtp($secret),
        ])->assertStatus(422);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        // Even if the admin re-enrolls, the pre-disable challenge remains invalid.
        $enrollment = $this->startEnrollment();
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enrollment['enrollment_token'],
                'code' => (new Google2FA())->getCurrentOtp($enrollment['secret']),
            ])
            ->assertStatus(200);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => (new Google2FA())->getCurrentOtp($enrollment['secret']),
        ])->assertStatus(422);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function challenge_issued_during_disable_window_cannot_be_verified_after_disable_or_reenrollment(): void
    {
        $secret = $this->enableMfaForAdmin();

        // Simulate a concurrent login reading the rotated epoch just before disable commits.
        MfaChallengeKey::invalidateEpoch($this->admin->id);
        $raceChallenge = $this->issueChallengeForAdmin();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => self::ADMIN_PASSWORD,
                'code' => (new Google2FA())->getCurrentOtp($secret),
            ])
            ->assertStatus(200);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $raceChallenge,
            'code' => (new Google2FA())->getCurrentOtp($secret),
        ])->assertStatus(422);

        // Re-enrolling rotates the epoch again, so the race challenge stays unusable.
        $enrollment = $this->startEnrollment();
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enrollment['enrollment_token'],
                'code' => (new Google2FA())->getCurrentOtp($enrollment['secret']),
            ])
            ->assertStatus(200);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $raceChallenge,
            'code' => (new Google2FA())->getCurrentOtp($enrollment['secret']),
        ])->assertStatus(422);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function enrollment_and_disable_reauthentication_and_single_use_recovery_codes_remain_enforced(): void
    {
        // Wrong password on enroll is rejected.
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/enroll', ['password' => 'wrong-password'])
            ->assertStatus(401);

        $secret = $this->enableMfaForAdmin('RECOV-ONCE-01');

        // Wrong password on disable is rejected.
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/mfa/disable', [
                'password' => 'wrong-password',
                'code' => (new Google2FA())->getCurrentOtp($secret),
            ])
            ->assertStatus(401);

        $this->assertTrue($this->admin->fresh()->hasMfaEnabled());

        // Recovery code is single-use during login verification.
        $challenge1 = $this->issueChallengeForAdmin();
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge1,
            'code' => 'RECOV-ONCE-01',
            'use_recovery_code' => true,
        ])->assertStatus(200);

        $challenge2 = $this->issueChallengeForAdmin();
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge2,
            'code' => 'RECOV-ONCE-01',
            'use_recovery_code' => true,
        ])->assertStatus(422);
    }

    #[Test]
    public function verification_that_began_before_disable_cannot_issue_totp_token_after_disable_commits(): void
    {
        $secret = $this->enableMfaForAdmin();
        $preDisableTokenId = $this->admin->createToken('pre-disable-device')->accessToken->id;
        $challenge = $this->issueChallengeForAdmin();
        $totpCode = (new Google2FA())->getCurrentOtp($secret);

        // Interleave disable() right as verify() reads the epoch (after verify()
        // already loaded the MFA-enabled User model into memory), returning the
        // pre-disable epoch so epochMatches() passes just before disable commits.
        $manager = app('cache');
        $store = Cache::store();
        $epochKey = MfaChallengeKey::epochFor($this->admin->id);
        $dispatched = false;

        $onEpochRead = function () use (&$dispatched, $totpCode): void {
            if ($dispatched) {
                return;
            }
            $dispatched = true;

            $this->actingAs($this->admin, 'sanctum')
                ->postJson('/api/mfa/disable', [
                    'password' => self::ADMIN_PASSWORD,
                    'code' => $totpCode,
                ])
                ->assertStatus(200);
        };

        Cache::swap(new class($manager, $store, $epochKey, $onEpochRead) {
            public function __construct(
                private mixed $manager,
                private \Illuminate\Contracts\Cache\Repository $store,
                private string $epochKey,
                private \Closure $onEpochRead,
            ) {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $value = $this->store->get($key, $default);
                if ($key === $this->epochKey) {
                    ($this->onEpochRead)();
                }

                return $value;
            }

            public function add(string $key, mixed $value, mixed $ttl = null): bool
            {
                return $this->store->add($key, $value, $ttl);
            }

            public function put(string $key, mixed $value, mixed $ttl = null): bool
            {
                return $this->store->put($key, $value, $ttl);
            }

            public function forget(string $key): bool
            {
                return $this->store->forget($key);
            }

            public function lock(string $name, int $seconds = 0, ?string $owner = null): mixed
            {
                return $this->store->lock($name, $seconds, $owner);
            }

            public function driver(mixed $driver = null): mixed
            {
                return $this->manager->driver($driver);
            }

            public function store(mixed $name = null): mixed
            {
                return $this->manager->store($name);
            }
        });

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $totpCode,
        ])->assertStatus(422);

        $this->assertTrue($dispatched);
        $this->assertFalse($this->admin->fresh()->hasMfaEnabled());
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $preDisableTokenId]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function verification_that_began_before_disable_cannot_issue_recovery_token_after_disable_commits(): void
    {
        $secret = $this->enableMfaForAdmin('RECOV-RACE-01');
        $preDisableTokenId = $this->admin->createToken('pre-disable-device')->accessToken->id;
        $challenge = $this->issueChallengeForAdmin();
        $totpCode = (new Google2FA())->getCurrentOtp($secret);

        $manager = app('cache');
        $store = Cache::store();
        $epochKey = MfaChallengeKey::epochFor($this->admin->id);
        $dispatched = false;

        $onEpochRead = function () use (&$dispatched, $totpCode): void {
            if ($dispatched) {
                return;
            }
            $dispatched = true;

            $this->actingAs($this->admin, 'sanctum')
                ->postJson('/api/mfa/disable', [
                    'password' => self::ADMIN_PASSWORD,
                    'code' => $totpCode,
                ])
                ->assertStatus(200);
        };

        Cache::swap(new class($manager, $store, $epochKey, $onEpochRead) {
            public function __construct(
                private mixed $manager,
                private \Illuminate\Contracts\Cache\Repository $store,
                private string $epochKey,
                private \Closure $onEpochRead,
            ) {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $value = $this->store->get($key, $default);
                if ($key === $this->epochKey) {
                    ($this->onEpochRead)();
                }

                return $value;
            }

            public function add(string $key, mixed $value, mixed $ttl = null): bool
            {
                return $this->store->add($key, $value, $ttl);
            }

            public function put(string $key, mixed $value, mixed $ttl = null): bool
            {
                return $this->store->put($key, $value, $ttl);
            }

            public function forget(string $key): bool
            {
                return $this->store->forget($key);
            }

            public function lock(string $name, int $seconds = 0, ?string $owner = null): mixed
            {
                return $this->store->lock($name, $seconds, $owner);
            }

            public function driver(mixed $driver = null): mixed
            {
                return $this->manager->driver($driver);
            }

            public function store(mixed $name = null): mixed
            {
                return $this->manager->store($name);
            }
        });

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => 'RECOV-RACE-01',
            'use_recovery_code' => true,
        ])->assertStatus(422);

        $this->assertTrue($dispatched);
        $this->assertFalse($this->admin->fresh()->hasMfaEnabled());
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $preDisableTokenId]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
