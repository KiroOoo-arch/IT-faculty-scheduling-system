<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * The first-party browser flow, end to end.
 *
 * Sanctum's stateful pipeline is what lets a browser hold a session instead of
 * a bearer token: the SPA bootstraps `/sanctum/csrf-cookie`, keeps the session
 * cookie, and sends the XSRF token on every state-changing request. These tests
 * pin the parts the frontend depends on:
 *
 *  - a request from the SPA origin is recognized as first-party,
 *  - the bootstrap endpoint really issues both cookies,
 *  - an unsafe first-party request without CSRF protection is refused,
 *  - a first-party login + TOTP verification ends with a session *and* token,
 *  - a plain bearer client keeps working with no CSRF at all,
 *  - an unenrolled administrator stays confined to the MFA endpoints,
 *  - completing enrolment revokes the restricted token,
 *  - and normal administration then requires a fresh MFA login.
 *
 * The 419 test switches the app environment to `production` for its duration
 * because Laravel skips CSRF verification in the testing environment; that is
 * the only way to observe the real rejection path in a unit test.
 */
class StatefulCsrfFlowTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://127.0.0.1:5173';

    // secret-scan:allow-next — synthetic password fixture for stateful CSRF flow tests
    private const PASSWORD = 'stateful-password-2026';

    // secret-scan:allow-next — synthetic RFC 4648 Base32 TOTP secret fixture for stateful CSRF flow tests
    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private function createAdmin(bool $enrolled = false, string $email = 'admin@test.local'): User
    {
        $user = User::create([
            'name' => 'Department Head',
            'email' => $email,
            'password' => bcrypt(self::PASSWORD),
            'role' => 'admin',
        ]);

        if ($enrolled) {
            $user->forceFill([
                'mfa_secret' => Crypt::encryptString(self::SECRET),
                'mfa_enabled_at' => now(),
            ])->save();
        }

        return $user;
    }

    private function otp(string $secret = self::SECRET): string
    {
        return (new Google2FA())->getCurrentOtp($secret);
    }

    /**
     * Simulate a fresh browser: no resolved guard state and no in-memory
     * carry-over in the array session store.
     */
    private function forgetAuthGuards(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();
    }

    /** The session cookie a response set, as the browser would keep it. */
    private function sessionCookie(TestResponse $response): string
    {
        $cookie = $response->getCookie(config('session.cookie'));

        $this->assertNotNull($cookie, 'Expected the response to set a session cookie.');

        return (string) $cookie->getValue();
    }

    #[Test]
    #[Group('sqlite-only')]
    public function the_suite_runs_on_process_local_in_memory_sqlite(): void
    {
        // A guard, not a feature test: every assertion below would be worthless
        // if it ran against a shared database.
        $connection = $this->app['db']->connection();

        $this->assertSame('sqlite', $connection->getDriverName());
        $this->assertSame(':memory:', $connection->getDatabaseName());

        // The resolved connection is only half the story: the environment the
        // process actually carries must agree, so a redirect through .env or a
        // DB_URL cannot silently point the suite at a shared server.
        foreach (['getenv', '_ENV', '_SERVER'] as $source) {
            $value = static fn (string $key) => match ($source) {
                'getenv' => getenv($key),
                '_ENV' => $_ENV[$key] ?? null,
                '_SERVER' => $_SERVER[$key] ?? null,
            };

            $this->assertSame('sqlite', $value('DB_CONNECTION'), "DB_CONNECTION via {$source}");
            $this->assertSame(':memory:', $value('DB_DATABASE'), "DB_DATABASE via {$source}");
            $this->assertSame('', (string) $value('DB_URL'), "DB_URL via {$source}");
        }

        $this->assertSame('sqlite', config('database.default'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
    }

    #[Test]
    public function the_bootstrap_endpoint_issues_the_session_and_xsrf_cookies(): void
    {
        $response = $this->get('/sanctum/csrf-cookie', ['Origin' => self::ORIGIN]);

        $response->assertNoContent();
        $response->assertCookie('XSRF-TOKEN');
        $this->assertNotSame('', $this->sessionCookie($response));
    }

    #[Test]
    public function a_request_from_the_spa_origin_is_treated_as_first_party(): void
    {
        // A stateful request starts a session; a bearer-only request does not.
        $this->withHeaders(['Origin' => self::ORIGIN])->getJson('/api/me')->assertStatus(401);

        $stateful = $this->getJson('/api/me', ['Origin' => self::ORIGIN]);
        $this->assertNotNull($stateful->getCookie(config('session.cookie')));

        $this->forgetAuthGuards();
        $this->flushHeaders();

        $bearerOnly = $this->getJson('/api/me');
        $this->assertNull($bearerOnly->getCookie(config('session.cookie')));
    }

    #[Test]
    public function an_unsafe_stateful_request_without_a_csrf_token_is_rejected(): void
    {
        $this->createAdmin();

        app()->instance('env', 'production');

        try {
            $this->postJson('/api/login', [
                'email' => 'admin@test.local',
                'password' => self::PASSWORD,
            ], [
                'Origin' => self::ORIGIN,
            ])->assertStatus(419);
        } finally {
            app()->instance('env', 'testing');
        }
    }

    #[Test]
    public function a_stateful_login_and_mfa_verification_establish_a_session_and_a_token(): void
    {
        $this->createAdmin(true);

        $bootstrap = $this->get('/sanctum/csrf-cookie', ['Origin' => self::ORIGIN]);
        $session = $this->sessionCookie($bootstrap);

        $login = $this->withUnencryptedCookies([config('session.cookie') => $session])
            ->withCredentials()
            ->postJson('/api/login', [
                'email' => 'admin@test.local',
                'password' => self::PASSWORD,
            ], ['Origin' => self::ORIGIN]);

        $login->assertOk()->assertJsonPath('mfa_required', true);
        $this->assertArrayNotHasKey('token', $login->json());

        $session = $this->sessionCookie($login);
        $challenge = (string) $login->json('challenge');
        $this->assertNotSame('', $challenge);

        $verify = $this->withUnencryptedCookies([config('session.cookie') => $session])
            ->withCredentials()
            ->postJson('/api/mfa/verify', [
                'challenge' => $challenge,
                'code' => $this->otp(),
            ], ['Origin' => self::ORIGIN]);

        $verify->assertOk()->assertJsonStructure(['user', 'token']);
        $token = (string) $verify->json('token');

        $session = $this->sessionCookie($verify);

        // The browser session alone is now authenticated. Only the resolved
        // guards are dropped: the session store keeps the session the cookie
        // names, which is exactly what a new request would load.
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withUnencryptedCookies([config('session.cookie') => $session])
            ->withCredentials()
            ->getJson('/api/me', ['Origin' => self::ORIGIN])
            ->assertOk()
            ->assertJsonPath('email', 'admin@test.local');

        // And the token from the same response works as a bearer credential.
        $this->forgetAuthGuards();
        $this->flushHeaders();
        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('email', 'admin@test.local');
    }

    #[Test]
    public function a_bearer_client_needs_no_csrf_and_still_gets_a_token(): void
    {
        $this->createAdmin(true);

        // No Origin header: the request never enters the stateful pipeline.
        $login = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => self::PASSWORD,
        ]);

        $login->assertOk()->assertJsonPath('mfa_required', true);
        $challenge = (string) $login->json('challenge');

        $verify = $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->otp(),
        ]);

        $verify->assertOk()->assertJsonStructure(['user', 'token']);

        $this->flushHeaders();
        $this->withHeaders(['Authorization' => 'Bearer '.$verify->json('token')])
            ->getJson('/api/faculties')
            ->assertOk();
    }

    #[Test]
    public function an_unenrolled_administrator_is_confined_to_the_mfa_routes(): void
    {
        $this->createAdmin();

        $login = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => self::PASSWORD,
        ]);

        $login->assertOk()
            ->assertJsonPath('restricted', true)
            ->assertJsonPath('mfa_enrolled', false);

        $token = (string) $login->json('token');
        $this->assertNotSame('', $token);

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/faculties')
            ->assertStatus(403);

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/mfa/status')
            ->assertOk()
            ->assertJsonPath('mfa_enabled', false);
    }

    #[Test]
    public function enrolment_confirmation_revokes_the_restricted_token(): void
    {
        $this->createAdmin();

        $login = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => self::PASSWORD,
        ]);
        $restricted = (string) $login->json('token');

        $enroll = $this->withHeaders(['Authorization' => 'Bearer '.$restricted])
            ->postJson('/api/mfa/enroll', ['password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonStructure(['enrollment_token', 'secret', 'qr_code_svg', 'otpauth_uri']);

        $confirm = $this->withHeaders(['Authorization' => 'Bearer '.$restricted])
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enroll->json('enrollment_token'),
                'code' => $this->otp((string) $enroll->json('secret')),
            ])
            ->assertOk()
            ->assertJsonPath('message', 'MFA enabled successfully.');

        $this->assertCount(10, $confirm->json('recovery_codes'));

        // The restricted token was issued before enrolment and is revoked by it.
        $this->forgetAuthGuards();
        $this->flushHeaders();
        $this->withHeaders(['Authorization' => 'Bearer '.$restricted])
            ->getJson('/api/me')
            ->assertStatus(401);
    }

    #[Test]
    public function a_fresh_mfa_login_is_required_after_enrolment(): void
    {
        $this->createAdmin();

        $login = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => self::PASSWORD,
        ]);
        $restricted = (string) $login->json('token');

        $enroll = $this->withHeaders(['Authorization' => 'Bearer '.$restricted])
            ->postJson('/api/mfa/enroll', ['password' => self::PASSWORD])
            ->assertOk();

        // The enrolment secret is freshly generated, so the later verification
        // has to use this one, not the fixture's. Use an earlier-window step for
        // confirmation and a strictly newer step for the subsequent login so
        // replay protection stays enforced end to end.
        $enrolledSecret = (string) $enroll->json('secret');
        $google2fa = new Google2FA();
        $google2fa->setWindow(1);

        $this->withHeaders(['Authorization' => 'Bearer '.$restricted])
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enroll->json('enrollment_token'),
                'code' => $google2fa->oathTotp($enrolledSecret, $google2fa->getTimestamp() - 1),
            ])
            ->assertOk();

        $this->forgetAuthGuards();
        $this->flushHeaders();

        // A password alone no longer yields a session or a token.
        $second = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => self::PASSWORD,
        ]);

        $second->assertOk()->assertJsonPath('mfa_required', true);
        $this->assertArrayNotHasKey('token', $second->json());
        $this->assertArrayNotHasKey('restricted', $second->json());
        $this->assertGuest('web');

        $verify = $this->postJson('/api/mfa/verify', [
            'challenge' => (string) $second->json('challenge'),
            'code' => $google2fa->oathTotp($enrolledSecret, $google2fa->getTimestamp() + 1),
        ]);

        $verify->assertOk()->assertJsonStructure(['user', 'token']);

        $this->flushHeaders();
        $this->withHeaders(['Authorization' => 'Bearer '.$verify->json('token')])
            ->getJson('/api/faculties')
            ->assertOk();
    }
}
