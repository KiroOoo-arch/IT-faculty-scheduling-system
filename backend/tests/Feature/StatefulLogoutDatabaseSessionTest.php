<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Verifies stateful MFA-verified logout against Laravel's database session
 * driver: the old session row is destroyed, the rotated cookie is guest-only,
 * the bearer token is revoked, and a separate device session remains valid.
 */
class StatefulLogoutDatabaseSessionTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://127.0.0.1:5173';

    private const REFERER = 'http://127.0.0.1:5173/';

    // secret-scan:allow-next — synthetic password fixture for database-session stateful logout tests
    private const PASSWORD = 'db-session-logout-password-2026';

    // secret-scan:allow-next — synthetic RFC 4648 Base32 TOTP secret fixture for database-session stateful logout tests
    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->forgetInstance('auth.driver');
    }

    private function createEnrolledAdmin(string $email = 'db-logout-admin@test.local'): User
    {
        $user = User::create([
            'name' => 'Database Session Admin',
            'email' => $email,
            'password' => Hash::make(self::PASSWORD),
            'role' => 'admin',
        ]);

        $user->forceFill([
            'mfa_secret' => Crypt::encryptString(self::SECRET),
            'mfa_enabled_at' => now(),
        ])->save();

        return $user;
    }

    private function statefulHeaders(array $extra = []): array
    {
        return array_merge([
            'Origin' => self::ORIGIN,
            'Referer' => self::REFERER,
        ], $extra);
    }

    private function sessionCookie(TestResponse $response): string
    {
        $cookie = $response->getCookie(config('session.cookie'), false);

        $this->assertNotNull($cookie, 'Expected the response to set a session cookie.');

        return (string) $cookie->getValue();
    }

    private function resetRequestState(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->flushHeaders();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
    }

    /**
     * Perform a full stateful login + MFA verify and return the cookie value,
     * bearer token, and newly created database session row ID.
     *
     * @return array{cookie: string, token: string, session_id: string}
     */
    private function loginWithMfa(string $email, string $otp): array
    {
        $this->assertInstanceOf(
            DatabaseSessionHandler::class,
            $this->app['session']->driver()->getHandler(),
        );

        $sessionTable = (string) config('session.table', 'sessions');
        $existingIds = DB::table($sessionTable)->pluck('id')->all();

        $this->resetRequestState();

        $bootstrap = $this->get('/sanctum/csrf-cookie', $this->statefulHeaders());
        $bootstrap->assertNoContent();
        $session = $this->sessionCookie($bootstrap);

        $this->resetRequestState();

        $login = $this->withUnencryptedCookies([config('session.cookie') => $session])
            ->withCredentials()
            ->postJson('/api/login', [
                'email' => $email,
                'password' => self::PASSWORD,
            ], $this->statefulHeaders());

        $login->assertOk()->assertJsonPath('mfa_required', true);
        $challenge = (string) $login->json('challenge');
        $session = $this->sessionCookie($login);

        $this->resetRequestState();

        $verify = $this->withUnencryptedCookies([config('session.cookie') => $session])
            ->withCredentials()
            ->postJson('/api/mfa/verify', [
                'challenge' => $challenge,
                'code' => $otp,
            ], $this->statefulHeaders());

        $verify->assertOk()->assertJsonStructure(['user', 'token']);

        $authCookie = $this->sessionCookie($verify);
        $token = (string) $verify->json('token');

        $newIds = DB::table($sessionTable)
            ->whereNotIn('id', $existingIds)
            ->whereNotNull('user_id')
            ->pluck('id')
            ->all();

        $this->assertNotEmpty($newIds, 'Expected MFA verify to create a database session row.');
        $sessionId = (string) end($newIds);

        return [
            'cookie' => $authCookie,
            'token' => $token,
            'session_id' => $sessionId,
        ];
    }

    #[Test]
    public function mfa_verified_stateful_logout_deletes_database_session_and_rejects_sections_and_bearer(): void
    {
        $admin = $this->createEnrolledAdmin();
        $google2fa = new Google2FA();
        $google2fa->setWindow(1);
        $otp = $google2fa->getCurrentOtp(self::SECRET);

        $sessionTable = (string) config('session.table', 'sessions');
        $auth = $this->loginWithMfa($admin->email, $otp);

        $this->assertDatabaseHas($sessionTable, [
            'id' => $auth['session_id'],
            'user_id' => $admin->id,
        ]);

        // Authenticated stateful GET /api/sections succeeds before logout.
        $this->resetRequestState();
        $this->withUnencryptedCookies([config('session.cookie') => $auth['cookie']])
            ->withCredentials()
            ->getJson('/api/sections', $this->statefulHeaders())
            ->assertOk();

        // Logout carrying BOTH the session cookie and Authorization bearer token.
        $this->resetRequestState();
        $logout = $this->withUnencryptedCookies([config('session.cookie') => $auth['cookie']])
            ->withCredentials()
            ->postJson('/api/logout', [], $this->statefulHeaders([
                'Authorization' => 'Bearer '.$auth['token'],
            ]));

        $logout->assertOk()->assertExactJson(['message' => 'Logged out successfully']);
        $postLogoutCookie = $this->sessionCookie($logout);

        $this->assertNotSame($auth['cookie'], $postLogoutCookie);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseMissing($sessionTable, ['id' => $auth['session_id']]);

        // Only forget resolved guards and clear client request state; do NOT
        // flush the database session driver.
        $this->resetRequestState();
        $this->withHeaders(['Authorization' => 'Bearer '.$auth['token']])
            ->getJson('/api/me')
            ->assertUnauthorized();

        $this->resetRequestState();
        $this->withUnencryptedCookies([config('session.cookie') => $auth['cookie']])
            ->withCredentials()
            ->getJson('/api/sections', $this->statefulHeaders())
            ->assertUnauthorized();

        $this->resetRequestState();
        $this->withUnencryptedCookies([config('session.cookie') => $postLogoutCookie])
            ->withCredentials()
            ->getJson('/api/sections', $this->statefulHeaders())
            ->assertUnauthorized();
    }

    #[Test]
    public function database_session_logout_preserves_other_device_session_and_token(): void
    {
        $admin = $this->createEnrolledAdmin('db-logout-multidevice@test.local');
        $google2fa = new Google2FA();
        $google2fa->setWindow(1);
        $baseTimestamp = $google2fa->getTimestamp();

        $sessionTable = (string) config('session.table', 'sessions');

        $first = $this->loginWithMfa(
            $admin->email,
            $google2fa->oathTotp(self::SECRET, $baseTimestamp - 1),
        );

        $second = $this->loginWithMfa(
            $admin->email,
            $google2fa->oathTotp(self::SECRET, $baseTimestamp + 1),
        );

        $this->assertNotSame($first['session_id'], $second['session_id']);
        $this->assertDatabaseCount('personal_access_tokens', 2);

        // Log out the first browser session carrying its cookie and bearer token.
        $this->resetRequestState();
        $logout = $this->withUnencryptedCookies([config('session.cookie') => $first['cookie']])
            ->withCredentials()
            ->postJson('/api/logout', [], $this->statefulHeaders([
                'Authorization' => 'Bearer '.$first['token'],
            ]));

        $logout->assertOk()->assertExactJson(['message' => 'Logged out successfully']);

        $this->assertDatabaseMissing($sessionTable, ['id' => $first['session_id']]);
        $this->assertDatabaseHas($sessionTable, [
            'id' => $second['session_id'],
            'user_id' => $admin->id,
        ]);
        $this->assertDatabaseCount('personal_access_tokens', 1);

        // Second device's session and bearer token must both remain valid.
        $this->resetRequestState();
        $this->withUnencryptedCookies([config('session.cookie') => $second['cookie']])
            ->withCredentials()
            ->getJson('/api/sections', $this->statefulHeaders())
            ->assertOk();

        $this->resetRequestState();
        $this->withHeaders(['Authorization' => 'Bearer '.$second['token']])
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('email', $admin->email);
    }
}
