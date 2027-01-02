<?php

namespace Tests\Feature;

use App\Models\MfaRecoveryCode;
use App\Models\User;
use App\Support\UserSessionRevoker;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\TestCase;

/**
 * Regression tests for F-3: user-scoped database session revocation during
 * MFA enrollment confirmation, MFA disable, and recovery-code login.
 */
class MfaDatabaseSessionRevocationTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://127.0.0.1:5173';

    private const REFERER = 'http://127.0.0.1:5173/';

    // secret-scan:allow-next — synthetic password fixture for database-session MFA revocation tests
    private const PASSWORD = 'db-session-mfa-revoke-2026';

    // secret-scan:allow-next — synthetic RFC 4648 Base32 TOTP secret fixture for database-session MFA revocation tests
    private const SECRET_A = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    // secret-scan:allow-next — synthetic RFC 4648 Base32 TOTP secret fixture for secondary user in MFA revocation tests
    private const SECRET_B = 'KRSXG5CTMVRXEZLUKRSXG5CTMVRXEZLU';

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->forgetInstance('auth.driver');
    }

    private function createAdmin(string $email, bool $enrolled = true, string $secret = self::SECRET_A): User
    {
        $user = User::create([
            'name' => 'MFA Revocation Admin',
            'email' => $email,
            'password' => Hash::make(self::PASSWORD),
            'role' => 'admin',
        ]);

        if ($enrolled) {
            $user->forceFill([
                'mfa_secret' => Crypt::encryptString($secret),
                'mfa_enabled_at' => now(),
            ])->save();
        }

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

    /** @return array{cookie: string, token: string, session_id: string} */
    private function loginPasswordOnly(string $email): array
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

        $login->assertOk()->assertJsonStructure(['user', 'token']);

        $newIds = DB::table($sessionTable)
            ->whereNotIn('id', $existingIds)
            ->whereNotNull('user_id')
            ->pluck('id')
            ->all();

        $this->assertNotEmpty($newIds, 'Expected password login to create a database session row.');

        return [
            'cookie' => $this->sessionCookie($login),
            'token' => (string) $login->json('token'),
            'session_id' => (string) end($newIds),
        ];
    }

    /** @return array{cookie: string, token: string, session_id: string} */
    private function loginWithMfa(string $email, string $code, bool $useRecoveryCode = false): array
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
                'code' => $code,
                'use_recovery_code' => $useRecoveryCode,
            ], $this->statefulHeaders());

        $verify->assertOk()->assertJsonStructure(['user', 'token']);

        $newIds = DB::table($sessionTable)
            ->whereNotIn('id', $existingIds)
            ->whereNotNull('user_id')
            ->pluck('id')
            ->all();

        $this->assertNotEmpty($newIds, 'Expected MFA verify to create a database session row.');

        return [
            'cookie' => $this->sessionCookie($verify),
            'token' => (string) $verify->json('token'),
            'session_id' => (string) end($newIds),
        ];
    }

    #[Test]
    public function mfa_enrollment_revokes_existing_database_sessions_and_tokens_without_touching_other_users(): void
    {
        $admin = $this->createAdmin('enroll-admin@test.local', enrolled: false);
        $otherAdmin = $this->createAdmin('other-enroll-admin@test.local', enrolled: true, secret: self::SECRET_B);

        $google2fa = new Google2FA();
        $google2fa->setWindow(1);

        $sessionTable = (string) config('session.table', 'sessions');

        $device1 = $this->loginPasswordOnly($admin->email);
        $device2 = $this->loginPasswordOnly($admin->email);
        $otherSession = $this->loginWithMfa($otherAdmin->email, $google2fa->getCurrentOtp(self::SECRET_B));

        $this->assertDatabaseHas($sessionTable, ['id' => $device1['session_id'], 'user_id' => $admin->id]);
        $this->assertDatabaseHas($sessionTable, ['id' => $device2['session_id'], 'user_id' => $admin->id]);
        $this->assertDatabaseHas($sessionTable, ['id' => $otherSession['session_id'], 'user_id' => $otherAdmin->id]);

        // Start enrollment on Device 2.
        $this->resetRequestState();
        $enroll = $this->withUnencryptedCookies([config('session.cookie') => $device2['cookie']])
            ->withCredentials()
            ->postJson('/api/mfa/enroll', [
                'password' => self::PASSWORD,
            ], $this->statefulHeaders());
        $enroll->assertOk()->assertJsonStructure(['secret', 'enrollment_token']);
        $enrolledSecret = (string) $enroll->json('secret');
        $enrollmentToken = (string) $enroll->json('enrollment_token');
        $device2Cookie = $this->sessionCookie($enroll);

        // Confirm enrollment on Device 2 and record SQL order to prove session
        // deletion executes BEFORE the user account is updated to MFA-enabled.
        $sqlLog = [];
        DB::listen(static function ($query) use (&$sqlLog): void {
            $sqlLog[] = strtolower($query->sql);
        });

        $this->resetRequestState();
        $confirm = $this->withUnencryptedCookies([config('session.cookie') => $device2Cookie])
            ->withCredentials()
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enrollmentToken,
                'code' => $google2fa->getCurrentOtp($enrolledSecret),
            ], $this->statefulHeaders());
        $confirm->assertOk();

        $deleteSessionsIndex = null;
        $updateUsersIndex = null;
        foreach ($sqlLog as $idx => $sql) {
            if ($deleteSessionsIndex === null && str_contains($sql, 'delete from "sessions"') && str_contains($sql, 'user_id')) {
                $deleteSessionsIndex = $idx;
            }
            if ($updateUsersIndex === null && str_contains($sql, 'update "users"') && str_contains($sql, 'mfa_enabled_at')) {
                $updateUsersIndex = $idx;
            }
        }
        $this->assertNotNull($deleteSessionsIndex, 'Expected a user-scoped DELETE on sessions during enrollConfirm.');
        $this->assertNotNull($updateUsersIndex, 'Expected an UPDATE on users setting mfa_enabled_at during enrollConfirm.');
        $this->assertLessThan($updateUsersIndex, $deleteSessionsIndex, 'Session revocation must occur before MFA enablement UPDATE.');

        // All prior database sessions and Sanctum tokens for this admin are revoked.
        $this->assertDatabaseMissing($sessionTable, ['id' => $device1['session_id']]);
        $this->assertDatabaseMissing($sessionTable, ['id' => $device2['session_id']]);
        $this->assertSame(0, $admin->tokens()->count());

        // Device 1 pre-MFA session cannot bypass MFA to reach admin endpoints.
        $this->resetRequestState();
        $this->withUnencryptedCookies([config('session.cookie') => $device1['cookie']])
            ->withCredentials()
            ->getJson('/api/sections', $this->statefulHeaders())
            ->assertUnauthorized();

        // Device 1 bearer token is also rejected.
        $this->resetRequestState();
        $this->withHeaders(['Authorization' => 'Bearer '.$device1['token']])
            ->getJson('/api/sections')
            ->assertUnauthorized();

        // Other user's session remains intact and authenticated.
        $this->assertDatabaseHas($sessionTable, ['id' => $otherSession['session_id'], 'user_id' => $otherAdmin->id]);
        $this->resetRequestState();
        $this->withUnencryptedCookies([config('session.cookie') => $otherSession['cookie']])
            ->withCredentials()
            ->getJson('/api/sections', $this->statefulHeaders())
            ->assertOk();
    }

    #[Test]
    public function mfa_disable_revokes_other_database_sessions_and_restricts_current_session(): void
    {
        $admin = $this->createAdmin('disable-admin@test.local', enrolled: true, secret: self::SECRET_A);
        $otherAdmin = $this->createAdmin('other-disable-admin@test.local', enrolled: true, secret: self::SECRET_B);

        $google2fa = new Google2FA();
        $google2fa->setWindow(1);

        $sessionTable = (string) config('session.table', 'sessions');

        // Use two distinct TOTP windows/steps by advancing mfa_last_totp_step between logins if needed;
        // Device 1 logs in via MFA, then we seed a second DB session via a valid recovery code or fresh step.
        $otpA = $google2fa->getCurrentOtp(self::SECRET_A);
        $device1 = $this->loginWithMfa($admin->email, $otpA);

        // Simulate a subsequent TOTP window for Device 2 login.
        User::whereKey($admin->id)->update(['mfa_last_totp_step' => null]);
        $device2 = $this->loginWithMfa($admin->email, $otpA);

        $otherSession = $this->loginWithMfa($otherAdmin->email, $google2fa->getCurrentOtp(self::SECRET_B));

        $this->assertDatabaseHas($sessionTable, ['id' => $device1['session_id'], 'user_id' => $admin->id]);
        $this->assertDatabaseHas($sessionTable, ['id' => $device2['session_id'], 'user_id' => $admin->id]);

        // Simulate a subsequent TOTP window for the disable confirmation.
        User::whereKey($admin->id)->update(['mfa_last_totp_step' => null]);

        $this->resetRequestState();
        $disable = $this->withUnencryptedCookies([config('session.cookie') => $device2['cookie']])
            ->withCredentials()
            ->postJson('/api/mfa/disable', [
                'password' => self::PASSWORD,
                'code' => $otpA,
            ], $this->statefulHeaders());
        $disable->assertOk();
        $device2AfterCookie = $this->sessionCookie($disable);

        // Device 1's database session and all Sanctum tokens are revoked.
        $this->assertDatabaseMissing($sessionTable, ['id' => $device1['session_id']]);
        $this->assertSame(0, $admin->tokens()->count());

        // Device 1 cannot reach /api/me or /api/sections.
        $this->resetRequestState();
        $this->withUnencryptedCookies([config('session.cookie') => $device1['cookie']])
            ->withCredentials()
            ->getJson('/api/me', $this->statefulHeaders())
            ->assertUnauthorized();

        // Current session (Device 2) cannot retain unrestricted admin access.
        $this->resetRequestState();
        $this->withUnencryptedCookies([config('session.cookie') => $device2AfterCookie])
            ->withCredentials()
            ->getJson('/api/sections', $this->statefulHeaders())
            ->assertForbidden()
            ->assertJsonPath('mfa_enrolled', false);

        // Other user's session remains intact.
        $this->assertDatabaseHas($sessionTable, ['id' => $otherSession['session_id'], 'user_id' => $otherAdmin->id]);
        $this->resetRequestState();
        $this->withUnencryptedCookies([config('session.cookie') => $otherSession['cookie']])
            ->withCredentials()
            ->getJson('/api/sections', $this->statefulHeaders())
            ->assertOk();
    }

    #[Test]
    public function recovery_code_login_revokes_prior_database_sessions_and_preserves_new_session(): void
    {
        $admin = $this->createAdmin('recovery-admin@test.local', enrolled: true, secret: self::SECRET_A);
        $otherAdmin = $this->createAdmin('other-recovery-admin@test.local', enrolled: true, secret: self::SECRET_B);

        // secret-scan:allow-next — synthetic one-time recovery code fixture for test only
        $plainRecoveryCode = 'ABCD-EFGH-2345';
        MfaRecoveryCode::create([
            'user_id' => $admin->id,
            'code_hash' => Hash::make($plainRecoveryCode),
        ]);

        $google2fa = new Google2FA();
        $google2fa->setWindow(1);

        $sessionTable = (string) config('session.table', 'sessions');

        $oldDevice = $this->loginWithMfa($admin->email, $google2fa->getCurrentOtp(self::SECRET_A));
        $otherSession = $this->loginWithMfa($otherAdmin->email, $google2fa->getCurrentOtp(self::SECRET_B));

        $this->assertDatabaseHas($sessionTable, ['id' => $oldDevice['session_id'], 'user_id' => $admin->id]);

        // Recover account on a new device using the one-time recovery code.
        $recoveredDevice = $this->loginWithMfa($admin->email, $plainRecoveryCode, useRecoveryCode: true);

        // Old device's session and bearer token are revoked.
        $this->assertDatabaseMissing($sessionTable, ['id' => $oldDevice['session_id']]);
        $this->resetRequestState();
        $this->withUnencryptedCookies([config('session.cookie') => $oldDevice['cookie']])
            ->withCredentials()
            ->getJson('/api/sections', $this->statefulHeaders())
            ->assertUnauthorized();
        $this->resetRequestState();
        $this->withHeaders(['Authorization' => 'Bearer '.$oldDevice['token']])
            ->getJson('/api/sections')
            ->assertUnauthorized();

        // Newly authenticated recovery session survives and can access admin APIs.
        $this->assertDatabaseHas($sessionTable, ['id' => $recoveredDevice['session_id'], 'user_id' => $admin->id]);
        $this->resetRequestState();
        $this->withUnencryptedCookies([config('session.cookie') => $recoveredDevice['cookie']])
            ->withCredentials()
            ->getJson('/api/sections', $this->statefulHeaders())
            ->assertOk();

        // Other user's session remains untouched.
        $this->assertDatabaseHas($sessionTable, ['id' => $otherSession['session_id'], 'user_id' => $otherAdmin->id]);
        $this->resetRequestState();
        $this->withUnencryptedCookies([config('session.cookie') => $otherSession['cookie']])
            ->withCredentials()
            ->getJson('/api/sections', $this->statefulHeaders())
            ->assertOk();
    }

    #[Test]
    public function mfa_enrollment_rolls_back_when_database_session_revocation_fails(): void
    {
        $admin = $this->createAdmin('enroll-fail-admin@test.local', enrolled: false);
        $google2fa = new Google2FA();
        $google2fa->setWindow(1);

        $device1 = $this->loginPasswordOnly($admin->email);
        $device2 = $this->loginPasswordOnly($admin->email);

        $this->resetRequestState();
        $enroll = $this->withUnencryptedCookies([config('session.cookie') => $device2['cookie']])
            ->withCredentials()
            ->postJson('/api/mfa/enroll', ['password' => self::PASSWORD], $this->statefulHeaders());
        $enroll->assertOk();
        $enrolledSecret = (string) $enroll->json('secret');
        $enrollmentToken = (string) $enroll->json('enrollment_token');
        $device2Cookie = $this->sessionCookie($enroll);

        $this->app->instance(UserSessionRevoker::class, new class extends UserSessionRevoker {
            public function revoke(int|string $userId, ?string $exceptSessionId = null): int
            {
                throw new RuntimeException('Simulated session revocation failure during enrollment.');
            }
        });

        $this->resetRequestState();
        $confirm = $this->withUnencryptedCookies([config('session.cookie') => $device2Cookie])
            ->withCredentials()
            ->postJson('/api/mfa/enroll/confirm', [
                'enrollment_token' => $enrollmentToken,
                'code' => $google2fa->getCurrentOtp($enrolledSecret),
            ], $this->statefulHeaders());
        $confirm->assertStatus(500);

        // Transaction rolled back: MFA remains disabled, prior tokens remain valid.
        $this->assertFalse($admin->fresh()->hasMfaEnabled());
        $this->assertGreaterThanOrEqual(2, $admin->tokens()->count());

        $this->resetRequestState();
        $this->withHeaders(['Authorization' => 'Bearer '.$device1['token']])
            ->getJson('/api/me')
            ->assertOk();
    }

    #[Test]
    public function recovery_code_login_rolls_back_when_database_session_revocation_fails(): void
    {
        $admin = $this->createAdmin('recovery-fail-admin@test.local', enrolled: true, secret: self::SECRET_A);
        // secret-scan:allow-next — synthetic one-time recovery code fixture for rollback test
        $plainRecoveryCode = 'WXYZ-9876-5432';
        $recoveryRecord = MfaRecoveryCode::create([
            'user_id' => $admin->id,
            'code_hash' => Hash::make($plainRecoveryCode),
        ]);

        $google2fa = new Google2FA();
        $google2fa->setWindow(1);
        $oldDevice = $this->loginWithMfa($admin->email, $google2fa->getCurrentOtp(self::SECRET_A));
        $tokenCountBefore = $admin->tokens()->count();

        // Start a new login challenge on a second device.
        $this->resetRequestState();
        $bootstrap = $this->get('/sanctum/csrf-cookie', $this->statefulHeaders());
        $bootstrap->assertNoContent();
        $session = $this->sessionCookie($bootstrap);

        $this->resetRequestState();
        $login = $this->withUnencryptedCookies([config('session.cookie') => $session])
            ->withCredentials()
            ->postJson('/api/login', [
                'email' => $admin->email,
                'password' => self::PASSWORD,
            ], $this->statefulHeaders());
        $login->assertOk()->assertJsonPath('mfa_required', true);
        $challenge = (string) $login->json('challenge');
        $loginSessionCookie = $this->sessionCookie($login);

        $this->app->instance(UserSessionRevoker::class, new class extends UserSessionRevoker {
            public function revoke(int|string $userId, ?string $exceptSessionId = null): int
            {
                throw new RuntimeException('Simulated session revocation failure during recovery.');
            }
        });

        $this->resetRequestState();
        $verify = $this->withUnencryptedCookies([config('session.cookie') => $loginSessionCookie])
            ->withCredentials()
            ->postJson('/api/mfa/verify', [
                'challenge' => $challenge,
                'code' => $plainRecoveryCode,
                'use_recovery_code' => true,
            ], $this->statefulHeaders());
        $verify->assertStatus(500);

        // Recovery code remains unused, no new token issued, no new authenticated session.
        $this->assertNull($recoveryRecord->fresh()->used_at);
        $this->assertSame($tokenCountBefore, $admin->tokens()->count());

        $this->resetRequestState();
        $this->withUnencryptedCookies([config('session.cookie') => $loginSessionCookie])
            ->withCredentials()
            ->getJson('/api/sections', $this->statefulHeaders())
            ->assertUnauthorized();
    }

    #[Test]
    public function mfa_disable_rolls_back_when_database_session_revocation_fails(): void
    {
        $admin = $this->createAdmin('disable-fail-admin@test.local', enrolled: true, secret: self::SECRET_A);
        $google2fa = new Google2FA();
        $google2fa->setWindow(1);
        $otpA = $google2fa->getCurrentOtp(self::SECRET_A);

        $device1 = $this->loginWithMfa($admin->email, $otpA);
        User::whereKey($admin->id)->update(['mfa_last_totp_step' => null]);
        $device2 = $this->loginWithMfa($admin->email, $otpA);
        User::whereKey($admin->id)->update(['mfa_last_totp_step' => null]);

        $tokenCountBefore = $admin->tokens()->count();

        $this->app->instance(UserSessionRevoker::class, new class extends UserSessionRevoker {
            public function revoke(int|string $userId, ?string $exceptSessionId = null): int
            {
                throw new RuntimeException('Simulated session revocation failure during disable.');
            }
        });

        $this->resetRequestState();
        $disable = $this->withUnencryptedCookies([config('session.cookie') => $device2['cookie']])
            ->withCredentials()
            ->postJson('/api/mfa/disable', [
                'password' => self::PASSWORD,
                'code' => $otpA,
            ], $this->statefulHeaders());
        $disable->assertStatus(500);

        // Transaction rolled back: MFA remains enabled and tokens were not revoked.
        $this->assertTrue($admin->fresh()->hasMfaEnabled());
        $this->assertSame($tokenCountBefore, $admin->tokens()->count());

        $this->resetRequestState();
        $this->withHeaders(['Authorization' => 'Bearer '.$device1['token']])
            ->getJson('/api/sections')
            ->assertOk();
    }

    #[Test]
    public function revoker_uses_configured_database_session_table_and_distinct_connection(): void
    {
        $altConnection = 'session_alt';
        $customTable = 'custom_sessions_f3_test';

        config([
            "database.connections.{$altConnection}" => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);

        Schema::connection($altConnection)->create($customTable, function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        $admin = $this->createAdmin('custom-conn-admin@test.local', enrolled: true);
        $other = $this->createAdmin('custom-conn-other@test.local', enrolled: true);

        DB::connection($altConnection)->table($customTable)->insert([
            ['id' => 'sess-a-1', 'user_id' => $admin->id, 'payload' => 'a', 'last_activity' => time()],
            ['id' => 'sess-a-2', 'user_id' => $admin->id, 'payload' => 'a', 'last_activity' => time()],
            ['id' => 'sess-b-1', 'user_id' => $other->id, 'payload' => 'b', 'last_activity' => time()],
        ]);
        DB::table('sessions')->insert([
            ['id' => 'default-a-1', 'user_id' => $admin->id, 'payload' => 'a', 'last_activity' => time()],
        ]);

        config([
            'session.driver' => 'database',
            'session.connection' => $altConnection,
            'session.table' => $customTable,
        ]);

        $deleted = UserSessionRevoker::revokeForUser($admin->id, 'sess-a-2');

        $this->assertSame(1, $deleted);
        $this->assertDatabaseMissing($customTable, ['id' => 'sess-a-1'], $altConnection);
        $this->assertDatabaseHas($customTable, ['id' => 'sess-a-2', 'user_id' => $admin->id], $altConnection);
        $this->assertDatabaseHas($customTable, ['id' => 'sess-b-1', 'user_id' => $other->id], $altConnection);
        $this->assertDatabaseHas('sessions', ['id' => 'default-a-1', 'user_id' => $admin->id]);
    }

    #[Test]
    public function non_database_session_driver_issues_no_session_table_delete_queries(): void
    {
        $admin = $this->createAdmin('array-driver-admin@test.local', enrolled: true);
        DB::table('sessions')->insert([
            'id' => 'array-driver-sess-1',
            'user_id' => $admin->id,
            'payload' => 'a',
            'last_activity' => time(),
        ]);

        config(['session.driver' => 'array']);

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $deleted = UserSessionRevoker::revokeForUser($admin->id);

        $this->assertSame(0, $deleted);
        $this->assertSame([], $queries, 'Non-database session driver must not query the sessions table.');
        $this->assertDatabaseHas('sessions', ['id' => 'array-driver-sess-1', 'user_id' => $admin->id]);
    }
}
