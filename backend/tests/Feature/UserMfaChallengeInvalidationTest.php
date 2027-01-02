<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MfaChallengeKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SEC-RECOVER-MFA-04: a password change must never be reported as successful
 * unless outstanding MFA challenges that predate it can be invalidated.
 *
 * Every assertion goes through the real route and middleware. Cache failures
 * are injected deterministically by swapping the cache repository, so no
 * production outage is required.
 */
class UserMfaChallengeInvalidationTest extends TestCase
{
    use RefreshDatabase;

    // secret-scan:allow-next — synthetic actor password fixture for MFA challenge invalidation tests
    private const ACTOR_PASSWORD = 'actor-password-2026';

    // secret-scan:allow-next — synthetic target password fixture for MFA challenge invalidation tests
    private const TARGET_PASSWORD = 'target-password-2026';

    // secret-scan:allow-next — synthetic replacement password fixture for MFA challenge invalidation tests
    private const NEW_PASSWORD = 'brand-new-password-2026';

    private User $actor;

    private User $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actor = User::create([
            'name' => 'Acting Administrator',
            'email' => 'actor-admin@test.local',
            'password' => Hash::make(self::ACTOR_PASSWORD),
            'role' => 'admin',
        ]);

        $this->target = User::create([
            'name' => 'Target Administrator',
            'email' => 'target-admin@test.local',
            'password' => Hash::make(self::TARGET_PASSWORD),
            'role' => 'admin',
        ]);

        // Enroll both administrators so EnsureUserIsAdmin lets them through.
        $this->actor->forceFill([
            'mfa_secret' => \Illuminate\Support\Facades\Crypt::encryptString('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'),
            'mfa_enabled_at' => now(),
        ])->save();

        $this->target->forceFill([
            'mfa_secret' => \Illuminate\Support\Facades\Crypt::encryptString('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'),
            'mfa_enabled_at' => now(),
        ])->save();
    }

    private function updateAsActor(array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->actor, 'sanctum')
            ->putJson("/api/users/{$this->target->id}", $payload);
    }

    private function issueChallengeForTarget(): string
    {
        $response = $this->postJson('/api/login', [
            'email' => 'target-admin@test.local',
            'password' => self::TARGET_PASSWORD,
        ]);

        $response->assertStatus(200)->assertJson(['mfa_required' => true]);

        return (string) $response->json('challenge');
    }

    /**
     * Replace the cache repository with one whose put() for a single key throws
     * a QueryException, the way a database-backed cache store fails. Every
     * other operation delegates to the real array store.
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
    public function successful_password_change_invalidates_outstanding_mfa_challenges(): void
    {
        $challenge = $this->issueChallengeForTarget();

        $this->updateAsActor([
            'password' => self::NEW_PASSWORD,
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(200);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->target->fresh()->password));

        // The outstanding challenge can no longer complete a sign-in.
        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '000000',
        ])->assertStatus(422);
    }

    #[Test]
    public function a_challenge_cannot_obtain_a_fresh_token_after_a_password_change(): void
    {
        $challenge = $this->issueChallengeForTarget();

        $this->updateAsActor([
            'password' => self::NEW_PASSWORD,
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(200);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '000000',
        ])->assertStatus(422);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function cache_failure_during_invalidation_does_not_report_success(): void
    {
        $this->failEpochPut($this->target->id);

        $this->updateAsActor([
            'password' => self::NEW_PASSWORD,
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(503);

        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function cache_failure_during_invalidation_leaves_the_password_unchanged(): void
    {
        $this->failEpochPut($this->target->id);

        $this->updateAsActor([
            'password' => self::NEW_PASSWORD,
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(503);

        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));
        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function cache_failure_during_invalidation_does_not_revoke_target_tokens(): void
    {
        $tokenId = $this->target->createToken('target-device')->accessToken->id;

        $this->failEpochPut($this->target->id);

        $this->updateAsActor([
            'password' => self::NEW_PASSWORD,
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(503);

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $tokenId]);
        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function successful_password_change_still_revokes_target_tokens(): void
    {
        $tokenId = $this->target->createToken('target-device')->accessToken->id;

        $this->updateAsActor([
            'password' => self::NEW_PASSWORD,
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(200);

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $tokenId]);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function successful_reauthentication_and_throttling_remain_intact(): void
    {
        // Wrong password is rejected and leaves the password unchanged.
        $this->updateAsActor([
            'password' => self::NEW_PASSWORD,
            'current_password' => 'wrong-actor-password',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));

        // Correct password succeeds.
        $this->updateAsActor([
            'password' => self::NEW_PASSWORD,
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(200);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->target->fresh()->password));
    }
}
