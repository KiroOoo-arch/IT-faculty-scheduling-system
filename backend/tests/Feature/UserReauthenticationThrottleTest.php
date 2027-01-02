<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccountThrottle;
use App\Services\SecurityAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Throttling and auditing of failed administrator reauthentication (SEC-P3-04).
 *
 * The counter belongs to the acting account — not to the target account and not
 * to the client address — so a new session, a fresh token or a different target
 * keeps the same budget. Every request is therefore sent from a distinct client
 * address, so the per-address route throttle on PUT /api/users/{id} can never
 * answer in place of the account limit being asserted.
 *
 * Records are captured through the `MessageLogged` event and the default channel
 * is set to `null`, so nothing is written to a real log.
 */
class UserReauthenticationThrottleTest extends TestCase
{
    use RefreshDatabase;

    // secret-scan:allow-next — synthetic actor password fixture for reauthentication throttle tests
    private const ACTOR_PASSWORD = 'actor-password-2026';

    // secret-scan:allow-next — synthetic secondary actor password fixture for reauthentication throttle tests
    private const OTHER_PASSWORD = 'other-password-2026';

    // secret-scan:allow-next — synthetic target password fixture for reauthentication throttle tests
    private const TARGET_PASSWORD = 'target-password-2026';

    // secret-scan:allow-next — synthetic rotated password fixture for reauthentication throttle tests
    private const NEW_PASSWORD = 'rotated-password-2026';

    private User $actor;

    private User $otherAdmin;

    private User $target;

    private int $ipCounter = 0;

    /** @var list<array{level: string, message: mixed, context: array}> */
    private array $records = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['logging.default' => 'null']);

        Log::listen(function ($message) {
            $this->records[] = [
                'level' => $message->level,
                'message' => $message->message,
                'context' => $message->context,
            ];
        });

        $this->actor = $this->makeAdmin('Acting Administrator', 'actor-admin@test.local', self::ACTOR_PASSWORD);
        $this->otherAdmin = $this->makeAdmin('Other Administrator', 'other-admin@test.local', self::OTHER_PASSWORD);
        $this->target = $this->makeAdmin('Target Administrator', 'target-admin@test.local', self::TARGET_PASSWORD);

        // Both accounts that act here are MFA-enrolled, because the admin
        // middleware refuses an administrator who is not. The target never acts,
        // so it stays unenrolled.
        $this->enrollMfa($this->actor);
        $this->enrollMfa($this->otherAdmin);
    }

    #[Test]
    public function five_failed_confirmations_block_the_acting_account(): void
    {
        for ($i = 0; $i < AccountThrottle::REAUTH_MAX_ATTEMPTS; $i++) {
            $this->attemptPasswordChange($this->actor, $this->target, 'not-the-actor-password')
                ->assertStatus(422)
                ->assertJsonValidationErrors('current_password');
        }

        $this->attemptPasswordChange($this->actor, $this->target, 'not-the-actor-password')
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many failed password confirmations. Please try again later.');

        // The refusals wrote nothing: the target still holds its original hash.
        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function a_correct_password_is_refused_while_the_account_is_throttled(): void
    {
        for ($i = 0; $i < AccountThrottle::REAUTH_MAX_ATTEMPTS; $i++) {
            $this->attemptPasswordChange($this->actor, $this->target, 'not-the-actor-password')->assertStatus(422);
        }

        $this->attemptPasswordChange($this->actor, $this->target, self::ACTOR_PASSWORD)->assertStatus(429);

        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function the_failure_counter_expires_after_the_window(): void
    {
        for ($i = 0; $i < AccountThrottle::REAUTH_MAX_ATTEMPTS; $i++) {
            $this->attemptPasswordChange($this->actor, $this->target, 'wrong-password')->assertStatus(422);
        }

        $this->attemptPasswordChange($this->actor, $this->target, 'wrong-password')->assertStatus(429);

        // The refusal is bounded and self-clearing, never a permanent lockout:
        // once the window has passed, a new attempt is evaluated normally again.
        $this->travel(AccountThrottle::WINDOW_SECONDS + 1)->seconds();

        $this->attemptPasswordChange($this->actor, $this->target, 'wrong-password')
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');
    }

    #[Test]
    public function the_counter_survives_a_new_session_and_a_new_token(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->attemptPasswordChange($this->actor, $this->target, 'wrong-password')->assertStatus(422);
        }

        // A second device: its own token, and a guard that has seen none of the
        // earlier requests. It is a new session, not a new budget — the four
        // failures still count against the account.
        $token = $this->actor->createToken('second-device')->plainTextToken;

        Auth::forgetGuards();

        $this->fromNewIp()
            ->withHeader('Authorization', 'Bearer '.$token)
            ->putJson("/api/users/{$this->target->id}", [
                'password' => self::NEW_PASSWORD,
                'current_password' => 'wrong-password',
            ])->assertStatus(422);

        // That was the fifth failure, so the next attempt is refused outright.
        $this->fromNewIp()
            ->withHeader('Authorization', 'Bearer '.$token)
            ->putJson("/api/users/{$this->target->id}", [
                'password' => self::NEW_PASSWORD,
                'current_password' => self::ACTOR_PASSWORD,
            ])->assertStatus(429);
    }

    #[Test]
    public function the_limit_belongs_to_the_acting_account_not_the_target(): void
    {
        for ($i = 0; $i < AccountThrottle::REAUTH_MAX_ATTEMPTS; $i++) {
            $this->attemptPasswordChange($this->actor, $this->target, 'wrong-password')->assertStatus(422);
        }

        // A second administrator has an untouched budget, even on the same
        // target, and can complete the change with their own password.
        $this->attemptPasswordChange($this->otherAdmin, $this->target, 'wrong-password')->assertStatus(422);
        $this->attemptPasswordChange($this->otherAdmin, $this->target, self::OTHER_PASSWORD)->assertStatus(200);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->target->fresh()->password));
    }

    #[Test]
    public function a_successful_confirmation_clears_the_counter(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->attemptPasswordChange($this->actor, $this->target, 'wrong-password')->assertStatus(422);
        }

        $this->attemptPasswordChange($this->actor, $this->target, self::ACTOR_PASSWORD)->assertStatus(200);

        // A full allowance is available again: five more failures are 422s and
        // only the sixth is refused.
        for ($i = 0; $i < AccountThrottle::REAUTH_MAX_ATTEMPTS; $i++) {
            $this->attemptPasswordChange($this->actor, $this->target, 'wrong-password')->assertStatus(422);
        }

        $this->attemptPasswordChange($this->actor, $this->target, 'wrong-password')->assertStatus(429);
    }

    #[Test]
    public function a_missing_password_is_a_validation_error_that_does_not_consume_the_budget(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->attemptPasswordChange($this->actor, $this->target, null)
                ->assertStatus(422)
                ->assertJsonValidationErrors('current_password');
        }

        // Six empty submissions cost nothing, so this is still the first wrong
        // password: a 422, not a 429.
        $this->attemptPasswordChange($this->actor, $this->target, 'wrong-password')
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');
    }

    #[Test]
    public function the_same_budget_guards_administrator_creation_and_deletion(): void
    {
        for ($i = 0; $i < AccountThrottle::REAUTH_MAX_ATTEMPTS; $i++) {
            $this->fromNewIp()->actingAs($this->actor, 'sanctum')->postJson('/api/users', [
                'name' => 'Blocked Administrator',
                'email' => 'blocked@test.local',
                'password' => 'blocked-password-2026',
                'role' => 'admin',
                'current_password' => 'wrong-password',
            ])->assertStatus(422);
        }

        // The exhausted budget refuses creation and deletion even when the
        // password supplied this time is correct.
        $this->fromNewIp()->actingAs($this->actor, 'sanctum')->postJson('/api/users', [
            'name' => 'Blocked Administrator',
            'email' => 'blocked@test.local',
            'password' => 'blocked-password-2026',
            'role' => 'admin',
            'current_password' => self::ACTOR_PASSWORD,
        ])->assertStatus(429);

        $this->fromNewIp()->actingAs($this->actor, 'sanctum')
            ->deleteJson("/api/users/{$this->otherAdmin->id}", [
                'current_password' => self::ACTOR_PASSWORD,
            ])->assertStatus(429);

        $this->assertDatabaseMissing('users', ['email' => 'blocked@test.local']);
        $this->assertDatabaseHas('users', ['id' => $this->otherAdmin->id]);
    }

    #[Test]
    public function failed_confirmations_are_audited_without_credential_material(): void
    {
        for ($i = 0; $i < AccountThrottle::REAUTH_MAX_ATTEMPTS; $i++) {
            $this->attemptPasswordChange($this->actor, $this->target, 'not-the-actor-password')->assertStatus(422);
        }

        $this->attemptPasswordChange($this->actor, $this->target, 'not-the-actor-password')->assertStatus(429);

        $failures = $this->events(SecurityAuditLog::REAUTH_FAILED);

        $this->assertCount(5, $failures);

        foreach ($failures as $record) {
            $this->assertSame('security_event', $record['message']);
            $this->assertSame(SecurityAuditLog::CATEGORY_AUTHENTICATION, $record['context']['category']);
            $this->assertSame('failure', $record['context']['outcome']);
            $this->assertSame('invalid_password', $record['context']['reason']);
            $this->assertSame('user_password_change', $record['context']['action']);
            $this->assertSame($this->actor->id, $record['context']['user_id']);
            $this->assertSame('warning', $record['level']);
        }

        $throttled = $this->events(SecurityAuditLog::REAUTH_THROTTLED);

        $this->assertCount(1, $throttled);
        $this->assertSame('blocked', $throttled[0]['context']['outcome']);
        $this->assertSame('account_limit', $throttled[0]['context']['reason']);
        $this->assertSame('user_password_change', $throttled[0]['context']['action']);
        $this->assertSame($this->actor->id, $throttled[0]['context']['user_id']);

        // Neither the submitted password nor the actor's real one is recorded.
        $all = json_encode(array_column($this->records, 'context')) ?: '';

        $this->assertStringNotContainsString('not-the-actor-password', $all);
        $this->assertStringNotContainsString(self::ACTOR_PASSWORD, $all);
    }

    #[Test]
    public function creation_and_deletion_failures_are_audited_under_their_own_actions(): void
    {
        $this->fromNewIp()->actingAs($this->actor, 'sanctum')->postJson('/api/users', [
            'name' => 'Unaudited Administrator',
            'email' => 'unaudited@test.local',
            'password' => 'unaudited-password-2026',
            'role' => 'admin',
            'current_password' => 'wrong-password',
        ])->assertStatus(422);

        $this->fromNewIp()->actingAs($this->actor, 'sanctum')
            ->deleteJson("/api/users/{$this->otherAdmin->id}", [
                'current_password' => 'wrong-password',
            ])->assertStatus(422);

        $failures = $this->events(SecurityAuditLog::REAUTH_FAILED);

        $this->assertCount(2, $failures);
        $this->assertSame('user_create', $failures[0]['context']['action']);
        $this->assertSame('user_delete', $failures[1]['context']['action']);
        $this->assertSame($this->actor->id, $failures[1]['context']['user_id']);
    }

    #[Test]
    public function the_update_route_refuses_the_eleventh_request(): void
    {
        // One fixed client address for every request, and no `current_password`
        // in the body: a missing password is a 422 that costs the account's
        // confirmation counter nothing, so the only limit that can answer the
        // eleventh request is the route throttle (10/min) on PUT /api/users/{id}.
        for ($i = 0; $i < 10; $i++) {
            $this->fromIp('198.51.100.42')->actingAs($this->actor, 'sanctum')
                ->putJson("/api/users/{$this->target->id}", ['password' => self::NEW_PASSWORD])
                ->assertStatus(422)
                ->assertJsonValidationErrors('current_password');
        }

        $this->fromIp('198.51.100.42')->actingAs($this->actor, 'sanctum')
            ->putJson("/api/users/{$this->target->id}", ['password' => self::NEW_PASSWORD])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too Many Attempts.');

        // The same bound from a different address: Laravel keys an authenticated
        // request's throttle by the authenticated account, so rotating the client
        // address does not restore the budget.
        $this->fromIp('198.51.100.43')->actingAs($this->actor, 'sanctum')
            ->putJson("/api/users/{$this->target->id}", ['password' => self::NEW_PASSWORD])
            ->assertStatus(429);

        // The account-based reauthentication counter was never consumed, so the
        // two limits are genuinely separate.
        $this->assertSame(0, RateLimiter::attempts(AccountThrottle::reauthKey($this->actor->id)));

        // No refusal wrote anything: the target keeps its hash, nobody was added
        // and no audit record claims otherwise.
        $this->assertTrue(Hash::check(self::TARGET_PASSWORD, $this->target->fresh()->password));
        $this->assertDatabaseCount('users', 3);
        // Each refusal is audited as a missing password — never as a wrong one,
        // and never with the value that was (not) sent — but not one of them
        // reached the account-based counter checked above.
        $refusals = $this->events(SecurityAuditLog::REAUTH_FAILED);

        $this->assertCount(10, $refusals);

        foreach ($refusals as $record) {
            $this->assertSame('missing_password', $record['context']['reason']);
            $this->assertSame('user_password_change', $record['context']['action']);
        }
    }

    #[Test]
    public function the_update_route_accepts_patch_as_well_as_put(): void
    {
        // `apiResource` registered update as match(['PUT', 'PATCH']). SEC-P3-04
        // split the route out to attach the throttle, and both verbs must still
        // reach the handler — a PATCH client must not start receiving 405.
        $this->fromNewIp()->actingAs($this->actor, 'sanctum')
            ->patchJson("/api/users/{$this->target->id}", [
                'password' => self::NEW_PASSWORD,
                'current_password' => self::ACTOR_PASSWORD,
            ])->assertStatus(200);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->target->fresh()->password));
    }

    // Helpers

    private function enrollMfa(User $user): void
    {
        // A placeholder secret: no test here verifies a TOTP code, and the
        // enrolled state is all the middleware inspects.
        $user->mfa_secret = Crypt::encryptString('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP');
        $user->mfa_enabled_at = now();
        $user->save();
    }

    private function makeAdmin(string $name, string $email, string $password): User
    {
        return User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'role' => 'admin',
        ]);
    }

    private function attemptPasswordChange(User $actor, User $target, ?string $currentPassword): \Illuminate\Testing\TestResponse
    {
        $payload = ['password' => self::NEW_PASSWORD];

        if ($currentPassword !== null) {
            $payload['current_password'] = $currentPassword;
        }

        return $this->fromNewIp()
            ->actingAs($actor, 'sanctum')
            ->putJson("/api/users/{$target->id}", $payload);
    }

    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function fromNewIp(): static
    {
        $this->ipCounter++;

        return $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$this->ipCounter]);
    }

    /**
     * @return list<array{level: string, message: mixed, context: array}>
     */
    private function events(string $event): array
    {
        return array_values(array_filter(
            $this->records,
            fn (array $record) => ($record['context']['security_event'] ?? null) === $event,
        ));
    }
}
