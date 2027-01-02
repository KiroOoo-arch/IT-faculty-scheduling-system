<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SEC-P3-14: an administrator password may only be written after the acting
 * administrator reauthenticates with their OWN current password, and account
 * passwords are at least 12 characters everywhere one is chosen.
 *
 * Every assertion goes through the real route and middleware, and the stored
 * hash is compared with Hash::check — never by reading a password back out of a
 * response.
 */
class UserPasswordReauthenticationTest extends TestCase
{
    use RefreshDatabase;

    // secret-scan:allow-next — synthetic actor password fixture for password reauthentication tests
    private const ACTOR_PASSWORD = 'actor-password-2026';

    // secret-scan:allow-next — synthetic target password fixture for password reauthentication tests
    private const TARGET_PASSWORD = 'target-password-2026';

    // secret-scan:allow-next — synthetic replacement password fixture for password reauthentication tests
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

        // Every administrator endpoint sits behind EnsureUserIsAdmin, which
        // refuses an admin who has not enrolled in MFA. The acting administrator
        // is therefore enrolled here as a real one would be — the same setup
        // TokenRevocationPolicyTest already uses — so these tests reach the
        // controller behavior they are about instead of stopping at the gate.
        $this->enrollMfa($this->actor);
    }

    private function enrollMfa(User $user): void
    {
        // A placeholder secret: no test in this file verifies a TOTP code, and
        // the enrolled state is all the middleware inspects.
        $user->mfa_secret = Crypt::encryptString('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP');
        $user->mfa_enabled_at = now();
        $user->save();
    }

    private function updateAsActor(User $actor, int $targetId, array $payload)
    {
        return $this->actingAs($actor, 'sanctum')
            ->putJson("/api/users/{$targetId}", $payload);
    }

    #[Test]
    public function password_update_without_current_password_is_rejected(): void
    {
        $this->updateAsActor($this->actor, $this->target->id, ['password' => self::NEW_PASSWORD])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function password_update_with_an_incorrect_current_password_is_rejected(): void
    {
        $this->updateAsActor($this->actor, $this->target->id, [
            'password' => self::NEW_PASSWORD,
            'current_password' => 'not-the-actor-password',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function password_update_with_the_correct_current_password_succeeds(): void
    {
        $this->updateAsActor($this->actor, $this->target->id, [
            'password' => self::NEW_PASSWORD,
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(200);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->target->fresh()->password));
        $this->assertTrue(Hash::check(self::ACTOR_PASSWORD, $this->actor->fresh()->password));
    }

    #[Test]
    public function changing_another_administrators_password_requires_the_actors_password(): void
    {
        // Without reauthentication: refused.
        $this->updateAsActor($this->actor, $this->target->id, ['password' => self::NEW_PASSWORD])
            ->assertStatus(422);

        // With the acting administrator's own password: allowed.
        $this->updateAsActor($this->actor, $this->target->id, [
            'password' => self::NEW_PASSWORD,
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(200);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function the_target_accounts_password_does_not_satisfy_reauth(): void
    {
        $this->updateAsActor($this->actor, $this->target->id, [
            'password' => self::NEW_PASSWORD,
            'current_password' => self::TARGET_PASSWORD,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function a_failed_reauth_leaves_the_target_password_unchanged(): void
    {
        $this->updateAsActor($this->actor, $this->target->id, [
            'name' => 'Renamed While Failing',
            'password' => self::NEW_PASSWORD,
            'current_password' => 'wrong-actor-password',
        ])->assertStatus(422);

        $fresh = $this->target->fresh();
        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $fresh->password));
        // The whole request is refused, so the name change is not applied either.
        $this->assertSame('Target Administrator', $fresh->name);
    }

    #[Test]
    public function a_non_password_update_does_not_require_reauth(): void
    {
        $this->updateAsActor($this->actor, $this->target->id, ['name' => 'Renamed Without Reauth'])
            ->assertStatus(200);

        $this->assertSame('Renamed Without Reauth', $this->target->fresh()->name);
        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function passwords_shorter_than_twelve_characters_are_rejected(): void
    {
        // Creation flow.
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/users', [
                'name' => 'Too Short',
                'email' => 'short@test.local',
                'password' => 'short-pass1',
                'role' => 'admin',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseMissing('users', ['email' => 'short@test.local']);

        // Update flow, with valid reauthentication so only the length is in play.
        $this->updateAsActor($this->actor, $this->target->id, [
            'password' => 'short-pass1',
            'current_password' => self::ACTOR_PASSWORD,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function passwords_of_at_least_twelve_characters_are_accepted(): void
    {
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/users', [
                'name' => 'Exactly Twelve',
                'email' => 'twelve@test.local',
                'password' => 'twelve-chars',
                'role' => 'admin',
                // Creation now requires the acting administrator's own password
                // as well (SEC-P3-04).
                'current_password' => self::ACTOR_PASSWORD,
            ])
            ->assertStatus(201);

        $created = User::where('email', 'twelve@test.local')->firstOrFail();
        $this->assertTrue(Hash::check('twelve-chars', $created->password));

        $this->updateAsActor($this->actor, $this->target->id, [
            'password' => self::NEW_PASSWORD,
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(200);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function authorization_restrictions_remain_intact(): void
    {
        $faculty = User::create([
            'name' => 'Faculty Account',
            'email' => 'faculty@test.local',
            'password' => Hash::make(self::ACTOR_PASSWORD),
            'role' => 'faculty',
        ]);

        // A non-admin cannot reach the endpoint at all, even with valid reauth.
        $this->updateAsActor($faculty, $this->target->id, [
            'password' => self::NEW_PASSWORD,
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(403);

        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function an_unauthenticated_password_change_is_still_rejected(): void
    {
        // No acting user: the route's auth middleware answers, not the reauth rule.
        $this->putJson("/api/users/{$this->target->id}", [
            'password' => self::NEW_PASSWORD,
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(401);

        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function the_response_never_contains_password_material(): void
    {
        $response = $this->updateAsActor($this->actor, $this->target->id, [
            'password' => self::NEW_PASSWORD,
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(200);

        $body = $response->json();
        $this->assertArrayNotHasKey('password', $body);
        $this->assertArrayNotHasKey('remember_token', $body);
        $this->assertArrayNotHasKey('mfa_secret', $body);
    }

    /*
     * Administrator creation and deletion (SEC-P3-04). Both write credential
     * state, so both require the ACTING administrator's own password — never the
     * target account's — and a refused confirmation changes nothing.
     */

    #[Test]
    public function administrator_creation_without_the_actor_password_is_rejected(): void
    {
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/users', $this->newAdminPayload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertDatabaseMissing('users', ['email' => 'created-admin@test.local']);
    }

    #[Test]
    public function administrator_creation_with_an_incorrect_actor_password_is_rejected(): void
    {
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/users', $this->newAdminPayload([
                'current_password' => 'not-the-actor-password',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertDatabaseMissing('users', ['email' => 'created-admin@test.local']);
    }

    #[Test]
    public function the_target_accounts_password_does_not_satisfy_creation(): void
    {
        // The supplied password belongs to an existing account, not to the actor.
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/users', $this->newAdminPayload([
                'current_password' => self::TARGET_PASSWORD,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertDatabaseMissing('users', ['email' => 'created-admin@test.local']);
    }

    #[Test]
    public function administrator_creation_with_the_actor_password_succeeds(): void
    {
        $response = $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/users', $this->newAdminPayload([
                'current_password' => self::ACTOR_PASSWORD,
            ]))
            ->assertStatus(201);

        $created = User::where('email', 'created-admin@test.local')->firstOrFail();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $created->password));

        // The confirmation is consumed, never stored or echoed back.
        $this->assertArrayNotHasKey('current_password', $response->json());
        $this->assertArrayNotHasKey('password', $response->json());
    }

    #[Test]
    public function administrator_deletion_without_the_actor_password_is_rejected(): void
    {
        $this->actingAs($this->actor, 'sanctum')
            ->deleteJson("/api/users/{$this->target->id}")
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertDatabaseHas('users', ['id' => $this->target->id]);
    }

    #[Test]
    public function administrator_deletion_with_an_incorrect_actor_password_is_rejected(): void
    {
        $this->actingAs($this->actor, 'sanctum')
            ->deleteJson("/api/users/{$this->target->id}", [
                'current_password' => 'not-the-actor-password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertDatabaseHas('users', ['id' => $this->target->id]);
    }

    #[Test]
    public function the_target_accounts_password_does_not_satisfy_deletion(): void
    {
        $this->actingAs($this->actor, 'sanctum')
            ->deleteJson("/api/users/{$this->target->id}", [
                'current_password' => self::TARGET_PASSWORD,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertDatabaseHas('users', ['id' => $this->target->id]);
    }

    #[Test]
    public function administrator_deletion_with_the_actor_password_succeeds(): void
    {
        $response = $this->actingAs($this->actor, 'sanctum')
            ->deleteJson("/api/users/{$this->target->id}", [
                'current_password' => self::ACTOR_PASSWORD,
            ])
            ->assertStatus(200);

        $this->assertDatabaseMissing('users', ['id' => $this->target->id]);
        $this->assertArrayNotHasKey('current_password', $response->json());
    }

    #[Test]
    public function self_deletion_is_still_refused_after_a_valid_confirmation(): void
    {
        $this->actingAs($this->actor, 'sanctum')
            ->deleteJson("/api/users/{$this->actor->id}", [
                'current_password' => self::ACTOR_PASSWORD,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'You cannot delete your own account.');

        $this->assertDatabaseHas('users', ['id' => $this->actor->id]);
    }

    #[Test]
    public function a_non_admin_still_cannot_reach_creation_or_deletion(): void
    {
        $faculty = User::create([
            'name' => 'Faculty Account',
            'email' => 'faculty-users@test.local',
            'password' => Hash::make(self::ACTOR_PASSWORD),
            'role' => 'faculty',
        ]);

        $this->actingAs($faculty, 'sanctum')
            ->postJson('/api/users', $this->newAdminPayload([
                'current_password' => self::ACTOR_PASSWORD,
            ]))->assertStatus(403);

        $this->actingAs($faculty, 'sanctum')
            ->deleteJson("/api/users/{$this->target->id}", [
                'current_password' => self::ACTOR_PASSWORD,
            ])->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'created-admin@test.local']);
        $this->assertDatabaseHas('users', ['id' => $this->target->id]);
    }

    /** The payload a create request sends, without any confirmation filled in. */
    private function newAdminPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Created Administrator',
            'email' => 'created-admin@test.local',
            'password' => self::NEW_PASSWORD,
            'role' => 'admin',
        ], $overrides);
    }
}
