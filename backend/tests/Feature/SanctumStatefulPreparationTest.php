<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SanctumStatefulPreparationTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://localhost:5173';

    // secret-scan:allow-next — synthetic password fixture for Sanctum stateful preparation tests
    private const PASSWORD = 'stateful-password-2026';

    #[Test]
    public function sanctum_stateful_domains_include_local_frontend_hosts(): void
    {
        $domains = config('sanctum.stateful');

        $this->assertIsArray($domains);
        $this->assertContains('localhost:5173', $domains);
        $this->assertContains('127.0.0.1:5173', $domains);
    }

    #[Test]
    public function sanctum_stateful_domains_retain_environment_driven_application_host(): void
    {
        $domains = config('sanctum.stateful');
        $applicationHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        $applicationPort = parse_url((string) config('app.url'), PHP_URL_PORT);

        $expectedHost = $applicationHost.($applicationPort ? ':'.$applicationPort : '');

        $this->assertContains($expectedHost, $domains);
    }

    #[Test]
    public function sanctum_stateful_domains_have_no_empty_or_leading_comma_entries_and_respect_env_overrides(): void
    {
        $runtimeDomains = config('sanctum.stateful');
        $this->assertIsArray($runtimeDomains);
        $this->assertSame(array_values(array_unique($runtimeDomains)), $runtimeDomains);

        foreach ($runtimeDomains as $domain) {
            $this->assertIsString($domain);
            $this->assertNotSame('', $domain);
            $this->assertSame(trim($domain), $domain);
            $this->assertFalse(str_starts_with($domain, ','));
        }

        $keys = ['APP_URL', 'SANCTUM_STATEFUL_DOMAINS'];
        $snapshot = [];
        foreach ($keys as $key) {
            $getenv = getenv($key);
            $snapshot[$key] = [
                'has_env' => array_key_exists($key, $_ENV),
                'env' => $_ENV[$key] ?? null,
                'has_server' => array_key_exists($key, $_SERVER),
                'server' => $_SERVER[$key] ?? null,
                'has_getenv' => $getenv !== false,
                'getenv' => $getenv,
            ];
        }

        $applyEnv = static function (string $key, ?string $value): void {
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);

                return;
            }

            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key.'='.$value);
        };

        try {
            $applyEnv('APP_URL', 'https://scheduling.example.edu');
            $applyEnv('SANCTUM_STATEFUL_DOMAINS', ' scheduling.example.edu , , app.example.edu ');
            $loaded = require config_path('sanctum.php');
            $this->assertSame(['scheduling.example.edu', 'app.example.edu'], $loaded['stateful']);

            $applyEnv('APP_URL', 'https://API.Example.EDU:8443/');
            $applyEnv('SANCTUM_STATEFUL_DOMAINS', 'app.example.edu');
            $loadedWithPort = require config_path('sanctum.php');
            $this->assertSame(['app.example.edu', 'api.example.edu:8443'], $loadedWithPort['stateful']);

            $applyEnv('APP_URL', null);
            $applyEnv('SANCTUM_STATEFUL_DOMAINS', 'app.example.edu');
            $loadedFallback = require config_path('sanctum.php');
            $this->assertSame(['app.example.edu', 'localhost'], $loadedFallback['stateful']);
        } finally {
            foreach ($snapshot as $key => $state) {
                if ($state['has_env']) {
                    $_ENV[$key] = $state['env'];
                } else {
                    unset($_ENV[$key]);
                }

                if ($state['has_server']) {
                    $_SERVER[$key] = $state['server'];
                } else {
                    unset($_SERVER[$key]);
                }

                if ($state['has_getenv']) {
                    putenv($key.'='.$state['getenv']);
                } else {
                    putenv($key);
                }
            }
        }
    }

    #[Test]
    public function sanctum_stateful_api_middleware_is_registered(): void
    {
        $kernel = app(Kernel::class);
        $apiMiddleware = $kernel->getMiddlewareGroups()['api'] ?? [];

        $this->assertContains(EnsureFrontendRequestsAreStateful::class, $apiMiddleware);
    }

    #[Test]
    public function csrf_cookie_endpoint_establishes_xsrf_cookie_without_body(): void
    {
        $response = $this->get('/sanctum/csrf-cookie', [
            'Origin' => 'http://localhost:5173',
        ]);

        $response->assertNoContent();
        $response->assertCookie('XSRF-TOKEN');
        $this->assertEmpty($response->getContent());
    }

    #[Test]
    public function credentialed_cors_allows_configured_local_origin(): void
    {
        $response = $this->withHeaders([
            'Origin' => 'http://localhost:5173',
        ])->getJson('/api/me');

        $response->assertStatus(401);
        $this->assertSame('http://localhost:5173', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
    }

    #[Test]
    public function credentialed_cors_does_not_allow_arbitrary_origin(): void
    {
        $response = $this->withHeaders([
            'Origin' => 'https://example.test',
        ])->getJson('/api/me');

        $response->assertStatus(401);
        $this->assertNotSame('https://example.test', $response->headers->get('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function cors_preflight_advertises_explicit_methods_and_headers(): void
    {
        $response = $this->options('/api/login', [], [
            'Origin' => 'http://localhost:5173',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'authorization,content-type,x-xsrf-token',
        ]);

        $response->assertNoContent();
        $this->assertSame('http://localhost:5173', $response->headers->get('Access-Control-Allow-Origin'));

        $allowedMethods = (string) $response->headers->get('Access-Control-Allow-Methods');
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->assertStringContainsString($method, $allowedMethods);
        }

        $allowedHeaders = strtolower((string) $response->headers->get('Access-Control-Allow-Headers'));
        foreach (['authorization', 'content-type', 'x-xsrf-token'] as $header) {
            $this->assertStringContainsString($header, $allowedHeaders);
        }
    }

    #[Test]
    public function stateful_session_can_access_protected_routes_after_login(): void
    {
        // Admin routes require MFA enrollment (EnsureUserIsAdmin), so the
        // fixture is an enrolled administrator who signs in through the real
        // password + TOTP flow, not a password-only session that the middleware
        // would answer 403.
        [$admin, $totpSecret] = $this->createMfaAdmin('admin@test.local');

        $sessionCookie = $this->statefulLogin($admin, $totpSecret);

        $this->assertNotSame('', $sessionCookie);

        $this->forgetAuthGuards();

        $this->withUnencryptedCookies([
            config('session.cookie') => $sessionCookie,
        ])->withCredentials()->getJson('/api/faculties', [
            'Origin' => self::ORIGIN,
        ])->assertStatus(200);
    }

    #[Test]
    public function logout_invalidates_the_stateful_session(): void
    {
        User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'password',
        ], [
            'Origin' => 'http://localhost:5173',
        ]);

        $loginResponse->assertStatus(200);

        $sessionCookie = $this->sessionCookieFrom($loginResponse);
        $this->assertNotNull($sessionCookie);

        $sessionCookieValue = $sessionCookie->getValue();

        $this->forgetAuthGuards();

        $this->withUnencryptedCookies([
            config('session.cookie') => $sessionCookieValue,
        ])->withCredentials()->withHeaders([
            'Origin' => 'http://localhost:5173',
        ])->postJson('/api/logout')
            ->assertStatus(200)
            ->assertJson(['message' => 'Logged out successfully']);

        $this->forgetAuthGuards();

        $this->withUnencryptedCookies([
            config('session.cookie') => $sessionCookieValue,
        ])->withCredentials()->getJson('/api/me', [
            'Origin' => 'http://localhost:5173',
        ])->assertStatus(401);

        // The token issued to this browser session is revoked as well, even
        // though the logout request presented only the session cookie.
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function logout_revokes_the_current_bearer_token(): void
    {
        User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $token = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'password',
        ])->json('token');

        $this->forgetAuthGuards();

        $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->postJson('/api/logout')->assertStatus(200);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->forgetAuthGuards();

        $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->getJson('/api/me')->assertStatus(401);
    }

    #[Test]
    public function logout_with_session_and_presented_bearer_token_revokes_both(): void
    {
        User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'password',
        ], [
            'Origin' => 'http://localhost:5173',
        ]);

        $loginResponse->assertStatus(200);

        $sessionCookie = $this->sessionCookieFrom($loginResponse);
        $token = $loginResponse->json('token');

        $this->assertNotNull($sessionCookie);

        $this->forgetAuthGuards();

        $this->withUnencryptedCookies([
            config('session.cookie') => $sessionCookie->getValue(),
        ])->withCredentials()->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Authorization' => 'Bearer '.$token,
        ])->postJson('/api/logout')->assertStatus(200);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        // Repeated logout with the now-invalid session and token is simply
        // unauthenticated; it must not error or restore authentication.
        $this->forgetAuthGuards();

        $this->withUnencryptedCookies([
            config('session.cookie') => $sessionCookie->getValue(),
        ])->withCredentials()->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Authorization' => 'Bearer '.$token,
        ])->postJson('/api/logout')->assertStatus(401);
    }

    #[Test]
    public function logout_does_not_revoke_another_users_bearer_token(): void
    {
        User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $other = User::create([
            'name' => 'Other Administrator',
            'email' => 'other@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'password',
        ], [
            'Origin' => 'http://localhost:5173',
        ]);

        $loginResponse->assertStatus(200);

        $sessionCookie = $this->sessionCookieFrom($loginResponse);
        $otherToken = $other->createToken('other-token')->plainTextToken;

        $this->assertNotNull($sessionCookie);

        $this->forgetAuthGuards();

        $this->withUnencryptedCookies([
            config('session.cookie') => $sessionCookie->getValue(),
        ])->withCredentials()->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Authorization' => 'Bearer '.$otherToken,
        ])->postJson('/api/logout')->assertStatus(200);

        // The session's own token was revoked; the other user's token remains.
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $other->id,
            'tokenable_type' => $other->getMorphClass(),
        ]);

        $this->forgetAuthGuards();

        $this->flushHeaders()
            ->withUnencryptedCookies([config('session.cookie') => 'invalid-session'])
            ->withCredentials()
            ->withHeaders(['Authorization' => 'Bearer '.$otherToken])
            ->getJson('/api/me')
            ->assertStatus(200)
            ->assertJsonPath('email', 'other@test.local');
    }

    #[Test]
    public function logout_with_invalid_session_still_revokes_a_valid_bearer_token(): void
    {
        $user = User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $token = $user->createToken('api-token')->plainTextToken;

        $this->forgetAuthGuards();

        $this->withUnencryptedCookies([config('session.cookie') => 'invalid-session'])
            ->withCredentials()
            ->withHeaders([
                'Origin' => 'http://localhost:5173',
                'Authorization' => 'Bearer '.$token,
            ])
            ->postJson('/api/logout')
            ->assertStatus(200);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function logout_with_valid_session_and_invalid_bearer_token_still_logs_out(): void
    {
        User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'password',
        ], [
            'Origin' => 'http://localhost:5173',
        ]);

        $loginResponse->assertStatus(200);

        $sessionCookie = $this->sessionCookieFrom($loginResponse);
        $this->assertNotNull($sessionCookie);

        $this->forgetAuthGuards();

        $this->withUnencryptedCookies([
            config('session.cookie') => $sessionCookie->getValue(),
        ])->withCredentials()->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Authorization' => 'Bearer invalid-token',
        ])->postJson('/api/logout')->assertStatus(200);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function missing_csrf_token_is_rejected_for_stateful_login(): void
    {
        User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        app()->instance('env', 'production');

        try {
            $this->postJson('/api/login', [
                'email' => 'admin@test.local',
                'password' => 'password',
            ], [
                'Origin' => 'http://localhost:5173',
            ])->assertStatus(419);
        } finally {
            app()->instance('env', 'testing');
        }
    }

    #[Test]
    public function invalid_csrf_token_is_rejected_for_stateful_login(): void
    {
        User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $this->get('/sanctum/csrf-cookie', [
            'Origin' => 'http://localhost:5173',
        ])->assertNoContent();

        app()->instance('env', 'production');

        try {
            $this->postJson('/api/login', [
                'email' => 'admin@test.local',
                'password' => 'password',
            ], [
                'Origin' => 'http://localhost:5173',
                'X-XSRF-TOKEN' => 'invalid-csrf-token',
            ])->assertStatus(419);
        } finally {
            app()->instance('env', 'testing');
        }
    }

    #[Test]
    public function valid_csrf_token_allows_stateful_login(): void
    {
        User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $this->get('/sanctum/csrf-cookie', [
            'Origin' => 'http://localhost:5173',
        ])->assertNoContent();

        $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'password',
        ], [
            'Origin' => 'http://localhost:5173',
            'X-XSRF-TOKEN' => csrf_token(),
        ])
            ->assertStatus(200)
            ->assertJsonStructure(['user', 'token']);
    }

    /* ------------------------------------------------------------------
     | SEC-P3-10B — password change and browser sessions
     | ------------------------------------------------------------------ */

    // A password change retires the account's tokens and its browser sessions.
    // Other sessions are rejected lazily on their next request by Sanctum's
    // AuthenticateSession middleware (the session's recorded password hash no
    // longer matches); the acting session is ended immediately when the change
    // is a self-change. These tests drive real session cookies, because the
    // behaviour under test *is* the session — actingAs() would bypass it.

    #[Test]
    public function a_password_change_ends_the_targets_other_browser_sessions(): void
    {
        [$actor, $totpSecret] = $this->createMfaAdmin('session-actor@test.local');
        $target = $this->createStatefulAdmin('session-target@test.local');

        $targetFirstBrowser = $this->statefulLogin($target);
        $targetSecondBrowser = $this->statefulLogin($target);
        $actorBrowser = $this->statefulLogin($actor, $totpSecret);

        // A browser that has already used its session has a password hash
        // recorded in it; that stored value is what Sanctum compares against.
        $this->assertSessionStillAuthenticated($targetFirstBrowser);
        $this->assertSessionStillAuthenticated($targetSecondBrowser);
        $this->assertSessionStillAuthenticated($actorBrowser);

        $this->changePassword($actorBrowser, $target, 'rotated-password-2026')->assertOk();

        // Both of the target's existing browser sessions are refused on their
        // next request, while the administrator who made the change keeps
        // working in their own session.
        $this->assertSessionRejected($targetFirstBrowser);
        $this->assertSessionRejected($targetSecondBrowser);
        $this->assertSessionStillAuthenticated($actorBrowser);
    }

    #[Test]
    public function changing_your_own_password_ends_the_acting_session(): void
    {
        [$actor, $totpSecret] = $this->createMfaAdmin('self-change@test.local');
        $browser = $this->statefulLogin($actor, $totpSecret);

        $this->assertSessionStillAuthenticated($browser);

        $this->changePassword($browser, $actor, 'self-rotated-password-2026')->assertOk();

        // The session that performed the change is logged out and invalidated
        // in the same request, not one request later.
        $this->assertSessionRejected($browser);
        $this->assertTrue(Hash::check('self-rotated-password-2026', $actor->fresh()->password));
    }

    #[Test]
    public function changing_another_accounts_password_keeps_the_actor_signed_in(): void
    {
        [$actor, $totpSecret] = $this->createMfaAdmin('other-change@test.local');
        $target = $this->createStatefulAdmin('other-target@test.local');
        $actorBrowser = $this->statefulLogin($actor, $totpSecret);

        $this->changePassword($actorBrowser, $target, 'another-rotated-password-2026')->assertOk();

        // Not merely /api/me: the full admin surface still answers, so the
        // session was left completely intact rather than partially degraded.
        $this->forgetAuthGuards();

        $this->withUnencryptedCookies([config('session.cookie') => $actorBrowser])
            ->withCredentials()
            ->getJson('/api/users', ['Origin' => self::ORIGIN])
            ->assertOk();
    }

    #[Test]
    public function a_failed_password_confirmation_preserves_sessions_and_tokens(): void
    {
        [$actor, $totpSecret] = $this->createMfaAdmin('failed-reauth-actor@test.local');
        $target = $this->createStatefulAdmin('failed-reauth-target@test.local');

        $targetBrowser = $this->statefulLogin($target);
        $actorBrowser = $this->statefulLogin($actor, $totpSecret);
        $this->assertSessionStillAuthenticated($targetBrowser);

        $targetTokenId = $target->createToken('target-device')->accessToken->id;

        $this->changePassword($actorBrowser, $target, 'never-applied-password-2026', 'wrong-actor-password')
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertSessionStillAuthenticated($targetBrowser);
        $this->assertSessionStillAuthenticated($actorBrowser);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $targetTokenId]);
        $this->assertTrue(Hash::check(self::PASSWORD, $target->fresh()->password));
    }

    #[Test]
    public function a_profile_only_update_preserves_sessions_and_tokens(): void
    {
        [$actor, $totpSecret] = $this->createMfaAdmin('profile-actor@test.local');
        $target = $this->createStatefulAdmin('profile-target@test.local');

        $targetBrowser = $this->statefulLogin($target);
        $actorBrowser = $this->statefulLogin($actor, $totpSecret);
        $this->assertSessionStillAuthenticated($targetBrowser);

        $targetTokenId = $target->createToken('target-device')->accessToken->id;

        $this->forgetAuthGuards();

        $this->withUnencryptedCookies([config('session.cookie') => $actorBrowser])
            ->withCredentials()
            ->putJson("/api/users/{$target->id}", ['name' => 'Renamed Administrator'], ['Origin' => self::ORIGIN])
            ->assertOk();

        $this->assertSessionStillAuthenticated($targetBrowser);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $targetTokenId]);
        $this->assertSame('Renamed Administrator', $target->fresh()->name);
    }

    #[Test]
    public function a_bearer_only_password_change_revokes_tokens_without_a_stateful_logout(): void
    {
        [$actor] = $this->createMfaAdmin('bearer-actor@test.local');
        $target = $this->createStatefulAdmin('bearer-target@test.local');

        $actorToken = $actor->createToken('actor-device');
        $targetTokenId = $target->createToken('target-device')->accessToken->id;

        // No Origin header, so this request never enters the stateful pipeline
        // and has no session at all. The new logout code must be skipped, not
        // fail on a missing session.
        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$actorToken->plainTextToken,
        ])->putJson("/api/users/{$target->id}", [
            'password' => 'bearer-rotated-password-2026',
            'current_password' => self::PASSWORD,
        ]);

        $response->assertOk();
        $response->assertCookieMissing(config('session.cookie'));

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $targetTokenId]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $actorToken->accessToken->id]);
        $this->assertTrue(Hash::check('bearer-rotated-password-2026', $target->fresh()->password));
    }

    private function createStatefulAdmin(string $email): User
    {
        return User::create([
            'name' => 'Stateful Administrator',
            'email' => $email,
            'password' => bcrypt(self::PASSWORD),
            'role' => 'admin',
        ]);
    }

    /**
     * Admin routes require MFA, so the acting administrator is enrolled up
     * front. The target account deliberately is not: /api/me does not require
     * enrollment, and a target without MFA is exactly the account whose
     * session must still be ended by a password change.
     *
     * @return array{0: User, 1: string}
     */
    private function createMfaAdmin(string $email): array
    {
        $user = $this->createStatefulAdmin($email);
        $secret = (new Google2FA())->generateSecretKey(32);

        $user->mfa_secret = Crypt::encryptString($secret);
        $user->mfa_enabled_at = now();
        $user->save();

        return [$user, $secret];
    }

    /** Create a fresh session the way a first-party frontend would. */
    private function bootstrapSession(): string
    {
        $response = $this->withUnencryptedCookies([
            config('session.cookie') => bin2hex(random_bytes(20)),
        ])->withCredentials()->get('/sanctum/csrf-cookie', ['Origin' => self::ORIGIN]);

        $response->assertNoContent();

        return (string) $this->sessionCookieFrom($response)?->getValue();
    }

    /** Sign in on a fresh session and return the cookie that now carries it. */
    private function statefulLogin(User $user, ?string $totpSecret = null): string
    {
        $session = $this->bootstrapSession();

        $response = $this->withUnencryptedCookies([config('session.cookie') => $session])
            ->withCredentials()
            ->postJson('/api/login', [
                'email' => $user->email,
                'password' => self::PASSWORD,
            ], ['Origin' => self::ORIGIN]);

        $response->assertOk();

        if ($totpSecret !== null) {
            $challenge = $response->json('challenge');
            $this->assertIsString($challenge, 'An MFA-enabled account must receive a challenge, not a session.');

            $response = $this->withUnencryptedCookies([config('session.cookie') => $session])
                ->withCredentials()
                ->postJson('/api/mfa/verify', [
                    'challenge' => $challenge,
                    'code' => (new Google2FA())->getCurrentOtp($totpSecret),
                ], ['Origin' => self::ORIGIN]);

            $response->assertOk();
        }

        // Login (and MFA verification) regenerate the session id, so the
        // response's cookie is the one the browser now holds.
        return (string) ($this->sessionCookieFrom($response)?->getValue() ?? $session);
    }

    private function changePassword(
        string $actorSession,
        User $target,
        string $password,
        string $currentPassword = self::PASSWORD,
    ) {
        $this->forgetAuthGuards();

        return $this->withUnencryptedCookies([config('session.cookie') => $actorSession])
            ->withCredentials()
            ->putJson("/api/users/{$target->id}", [
                'password' => $password,
                'current_password' => $currentPassword,
            ], ['Origin' => self::ORIGIN]);
    }

    private function assertSessionStillAuthenticated(string $session): void
    {
        $this->forgetAuthGuards();

        $this->withUnencryptedCookies([config('session.cookie') => $session])
            ->withCredentials()
            ->getJson('/api/me', ['Origin' => self::ORIGIN])
            ->assertOk();
    }

    private function assertSessionRejected(string $session): void
    {
        $this->forgetAuthGuards();

        $this->withUnencryptedCookies([config('session.cookie') => $session])
            ->withCredentials()
            ->getJson('/api/me', ['Origin' => self::ORIGIN])
            ->assertStatus(401);
    }

    private function forgetAuthGuards(): void
    {
        $this->app['auth']->forgetGuards();

        // The array session driver reuses one Store for the whole test, and
        // Store::start() merges the previous request's attributes into the next
        // request. Clearing that in-memory carry-over makes each simulated
        // browser read only the session belonging to the cookie it sends.
        $this->app['session']->driver()->flush();
    }

    private function sessionCookieFrom($response)
    {
        return collect($response->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));
    }
}
