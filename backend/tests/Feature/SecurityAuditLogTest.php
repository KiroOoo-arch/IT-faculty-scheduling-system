<?php

namespace Tests\Feature;

use App\Models\MfaRecoveryCode;
use App\Models\User;
use App\Services\SecurityAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;
use RuntimeException;
use Tests\TestCase;

/**
 * Authentication and MFA audit logging (SEC-P3-03, Stage 2).
 *
 * Records are captured through the `MessageLogged` event instead of the file
 * channel, and the default channel is set to `null`, so nothing is written to
 * a real log. Each test asserts both the security event and what the record
 * does not contain.
 */
class SecurityAuditLogTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** A value that must never appear in an audit record. */
    private string $password = 'Passw0rd-Test!9';

    /** @var list<array{level: string, message: mixed, context: array}> */
    private array $records = [];

    private int $ipCounter = 0;

    /** @var list<string> */
    private array $recoveryCodes = [];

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

        $this->admin = User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt($this->password),
            'role' => 'admin',
        ]);
    }

    #[Test]
    public function a_failed_login_is_audited_without_a_user_id(): void
    {
        $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'not-the-password',
        ])->assertStatus(401);

        $records = $this->events(SecurityAuditLog::LOGIN_FAILED);

        $this->assertCount(1, $records);
        $this->assertSame('security_event', $records[0]['message']);
        $this->assertSame(SecurityAuditLog::CATEGORY_AUTHENTICATION, $records[0]['context']['category']);
        $this->assertSame('failure', $records[0]['context']['outcome']);
        $this->assertSame('invalid_credentials', $records[0]['context']['reason']);
        $this->assertArrayNotHasKey('user_id', $records[0]['context']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $records[0]['context']['account_ref']);
    }

    #[Test]
    public function unknown_account_and_wrong_password_records_are_indistinguishable(): void
    {
        $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'not-the-password',
        ])->assertStatus(401);

        $this->postJson('/api/login', [
            'email' => 'nobody@test.local',
            'password' => 'not-the-password',
        ])->assertStatus(401);

        $records = $this->events(SecurityAuditLog::LOGIN_FAILED);
        $this->assertCount(2, $records);

        $known = $records[0]['context'];
        $unknown = $records[1]['context'];

        // Same key set and same values once the per-address reference is set
        // aside: the record cannot tell an attacker whether the account exists.
        unset($known['account_ref'], $unknown['account_ref']);
        $this->assertSame($known, $unknown);
        $this->assertNotSame($records[0]['context']['account_ref'], $records[1]['context']['account_ref']);
    }

    #[Test]
    public function a_successful_login_is_audited(): void
    {
        // This administrator has not enrolled MFA, so the sign-in completes the
        // password factor and issues a token while withholding admin access.
        // That is a successful single-factor sign-in recorded with the
        // restricted state carried by `reason`, not by an outcome value outside
        // the documented set (SEC-P3-04).
        $response = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ])->assertStatus(200);

        $this->assertTrue($response->json('restricted'));
        $this->assertTrue($response->json('mfa_required'));

        $records = $this->events(SecurityAuditLog::LOGIN_SUCCEEDED);

        $this->assertCount(1, $records);
        $this->assertSame('success', $records[0]['context']['outcome']);
        $this->assertSame('mfa_enrollment_required', $records[0]['context']['reason']);
        $this->assertSame('password', $records[0]['context']['method']);
        $this->assertSame($this->admin->id, $records[0]['context']['user_id']);
        $this->assertSame([], $this->events(SecurityAuditLog::LOGIN_FAILED));
    }

    #[Test]
    public function every_recorded_outcome_is_one_of_the_documented_values(): void
    {
        // A failed password, a completed single-factor sign-in and a pending
        // second-factor challenge: one record for each documented outcome.
        $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'not-the-password',
        ])->assertStatus(401);

        $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ])->assertStatus(200);

        $this->enableMfa();
        $this->loginChallenge();

        $this->assertNotEmpty($this->records);

        foreach ($this->records as $record) {
            $this->assertContains(
                $record['context']['outcome'] ?? null,
                ['success', 'failure', 'blocked', 'pending'],
                'A record used an outcome outside the documented set.',
            );
        }
    }

    #[Test]
    public function a_non_admin_authentication_attempt_is_audited(): void
    {
        User::create([
            'name' => 'Faculty Account',
            'email' => 'faculty@test.local',
            'password' => bcrypt($this->password),
            'role' => 'faculty',
        ]);

        // The public answer is the same generic 401 every other failed sign-in
        // receives (SEC-P3-09A): no role hint, no MFA state and no token.
        $response = $this->postJson('/api/login', [
            'email' => 'faculty@test.local',
            'password' => $this->password,
        ]);

        $response->assertStatus(401)
            ->assertExactJson(['message' => 'The provided credentials are incorrect.']);

        $records = $this->events(SecurityAuditLog::LOGIN_ROLE_REJECTED);

        $this->assertCount(1, $records);
        $this->assertSame('blocked', $records[0]['context']['outcome']);
        $this->assertSame('role_not_permitted', $records[0]['context']['reason']);
        $this->assertIsInt($records[0]['context']['user_id']);
        $this->assertSame([], $this->events(SecurityAuditLog::LOGIN_SUCCEEDED));
    }

    #[Test]
    public function login_throttling_is_audited_without_the_address(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->fromNewIp()->postJson('/api/login', [
                'email' => 'admin@test.local',
                'password' => 'not-the-password',
            ])->assertStatus(401);
        }

        $this->fromNewIp()->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'not-the-password',
        ])->assertStatus(429);

        $records = $this->events(SecurityAuditLog::LOGIN_THROTTLED);

        $this->assertCount(1, $records);
        $this->assertSame('blocked', $records[0]['context']['outcome']);
        $this->assertSame('account_limit', $records[0]['context']['reason']);
        $this->assertArrayNotHasKey('user_id', $records[0]['context']);
        $this->assertStringNotContainsString('admin@test.local', json_encode($records[0]['context']));
        $this->assertSame('warning', $records[0]['level']);
    }

    #[Test]
    public function issuing_an_mfa_challenge_is_audited(): void
    {
        $this->enableMfa();

        $this->loginChallenge();

        $records = $this->events(SecurityAuditLog::MFA_CHALLENGE_ISSUED);

        $this->assertCount(1, $records);
        $this->assertSame(SecurityAuditLog::CATEGORY_MFA, $records[0]['context']['category']);
        $this->assertSame('pending', $records[0]['context']['outcome']);
        $this->assertSame($this->admin->id, $records[0]['context']['user_id']);
        // The password factor alone is not a completed sign-in.
        $this->assertSame([], $this->events(SecurityAuditLog::LOGIN_SUCCEEDED));
    }

    #[Test]
    public function a_failed_mfa_verification_is_audited_without_the_code(): void
    {
        $this->enableMfa();
        $challenge = $this->loginChallenge();

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '000000',
        ])->assertStatus(422);

        $records = $this->events(SecurityAuditLog::MFA_FAILED);

        $this->assertCount(1, $records);
        $this->assertSame('failure', $records[0]['context']['outcome']);
        $this->assertSame('invalid_code', $records[0]['context']['reason']);
        $this->assertSame('totp', $records[0]['context']['method']);
        $this->assertSame($this->admin->id, $records[0]['context']['user_id']);
        $this->assertNotContains('000000', array_map('strval', $records[0]['context']));
    }

    #[Test]
    public function an_exhausted_mfa_challenge_is_audited(): void
    {
        $this->enableMfa();
        $challenge = $this->loginChallenge();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/mfa/verify', [
                'challenge' => $challenge,
                'code' => '000000',
            ])->assertStatus(422);
        }

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '000000',
        ])->assertStatus(429);

        $records = $this->events(SecurityAuditLog::MFA_CHALLENGE_EXHAUSTED);

        $this->assertCount(1, $records);
        $this->assertSame('blocked', $records[0]['context']['outcome']);
        $this->assertSame('challenge_attempt_limit', $records[0]['context']['reason']);
        $this->assertSame($this->admin->id, $records[0]['context']['user_id']);
    }

    #[Test]
    public function account_level_mfa_throttling_is_audited(): void
    {
        $this->enableMfa();

        $this->failMfaFiveTimes($this->loginChallenge());
        $this->failMfaFiveTimes($this->loginChallenge());

        $this->fromNewIp()->postJson('/api/mfa/verify', [
            'challenge' => $this->loginChallenge(),
            'code' => '000000',
        ])->assertStatus(429);

        $records = $this->events(SecurityAuditLog::MFA_THROTTLED);

        $this->assertCount(1, $records);
        $this->assertSame('account_limit', $records[0]['context']['reason']);
        $this->assertSame($this->admin->id, $records[0]['context']['user_id']);
    }

    #[Test]
    public function a_successful_mfa_verification_is_audited(): void
    {
        $secret = $this->enableMfa();
        $challenge = $this->loginChallenge();

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => (new Google2FA())->getCurrentOtp($secret),
        ])->assertStatus(200);

        $records = $this->events(SecurityAuditLog::MFA_SUCCEEDED);

        $this->assertCount(1, $records);
        $this->assertSame('success', $records[0]['context']['outcome']);
        $this->assertSame('totp', $records[0]['context']['method']);
        $this->assertSame($this->admin->id, $records[0]['context']['user_id']);
        $this->assertSame([], $this->events(SecurityAuditLog::MFA_RECOVERY_CODE_USED));
    }

    #[Test]
    public function a_successful_recovery_code_is_audited_without_the_code(): void
    {
        $this->enableMfa();
        $challenge = $this->loginChallenge();

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $this->recoveryCodes[0],
            'use_recovery_code' => true,
        ])->assertStatus(200);

        $success = $this->events(SecurityAuditLog::MFA_SUCCEEDED);
        $used = $this->events(SecurityAuditLog::MFA_RECOVERY_CODE_USED);

        $this->assertCount(1, $success);
        $this->assertSame('recovery_code', $success[0]['context']['method']);
        $this->assertCount(1, $used);
        $this->assertSame($this->admin->id, $used[0]['context']['user_id']);

        foreach ($this->records as $record) {
            $this->assertStringNotContainsString($this->recoveryCodes[0], json_encode($record['context']) ?: '');
        }
    }

    #[Test]
    public function mfa_enrollment_start_and_completion_are_audited_without_secrets(): void
    {
        $this->actingAs($this->admin, 'sanctum');

        $enroll = $this->postJson('/api/mfa/enroll', [
            'password' => $this->password,
        ])->assertStatus(200);

        $enrollmentToken = $enroll->json('enrollment_token');
        $secret = $enroll->json('secret');
        $code = (new Google2FA())->getCurrentOtp($secret);

        $this->postJson('/api/mfa/enroll/confirm', [
            'enrollment_token' => $enrollmentToken,
            'code' => $code,
        ])->assertStatus(200);

        $started = $this->events(SecurityAuditLog::MFA_ENROLLMENT_STARTED);
        $completed = $this->events(SecurityAuditLog::MFA_ENROLLMENT_COMPLETED);

        $this->assertCount(1, $started);
        $this->assertCount(1, $completed);
        $this->assertSame($this->admin->id, $started[0]['context']['user_id']);
        $this->assertSame('success', $completed[0]['context']['outcome']);

        $all = json_encode(array_column($this->records, 'context')) ?: '';
        $this->assertStringNotContainsString($secret, $all);
        $this->assertStringNotContainsString($enrollmentToken, $all);
        $this->assertStringNotContainsString($code, $all);
    }

    #[Test]
    public function disabling_mfa_and_regenerating_recovery_codes_are_audited(): void
    {
        $secret = $this->enableMfa();
        $this->actingAs($this->admin, 'sanctum');

        $google2fa = new Google2FA();
        $google2fa->setWindow(1);
        $regenerateCode = $google2fa->oathTotp($secret, $google2fa->getTimestamp() - 1);

        $this->postJson('/api/mfa/recovery-codes/regenerate', [
            'password' => $this->password,
            'code' => $regenerateCode,
        ])->assertStatus(200);

        // Advance to a strictly newer TOTP step so replay protection is satisfied without weakening it.
        $disableCode = $google2fa->oathTotp($secret, $google2fa->getTimestamp() + 1);

        $this->postJson('/api/mfa/disable', [
            'password' => $this->password,
            'code' => $disableCode,
        ])->assertStatus(200);

        $regenerated = $this->events(SecurityAuditLog::MFA_RECOVERY_CODES_REGENERATED);
        $disabled = $this->events(SecurityAuditLog::MFA_DISABLED);

        $this->assertCount(1, $regenerated);
        $this->assertCount(1, $disabled);
        $this->assertSame('mfa_recovery_codes_regenerate', $regenerated[0]['context']['action']);
        $this->assertSame($this->admin->id, $disabled[0]['context']['user_id']);
    }

    #[Test]
    public function failed_reauthentication_on_sensitive_mfa_actions_is_audited(): void
    {
        $this->actingAs($this->admin, 'sanctum');

        $this->postJson('/api/mfa/enroll', [
            'password' => 'not-the-password',
        ])->assertStatus(401);

        $secret = $this->enableMfa();

        $this->postJson('/api/mfa/disable', [
            'password' => $this->password,
            'code' => '000000',
        ])->assertStatus(422);

        $records = $this->events(SecurityAuditLog::MFA_REAUTH_FAILED);

        $this->assertCount(2, $records);
        $this->assertSame('mfa_enroll', $records[0]['context']['action']);
        $this->assertSame('invalid_password', $records[0]['context']['reason']);
        $this->assertSame('mfa_disable', $records[1]['context']['action']);
        $this->assertSame('invalid_code', $records[1]['context']['reason']);
        $this->assertSame($this->admin->id, $records[1]['context']['user_id']);

        // The rejected attempts changed nothing.
        $this->admin->refresh();
        $this->assertTrue($this->admin->hasMfaEnabled());
        $this->assertSame($secret, Crypt::decryptString($this->admin->mfa_secret));
    }

    #[Test]
    public function a_logging_backend_failure_does_not_break_authentication(): void
    {
        Log::swap(new class implements LoggerInterface
        {
            use LoggerTrait;

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new RuntimeException('Log backend unavailable');
            }
        });

        $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ])->assertStatus(200)->assertJsonStructure(['user', 'token']);

        $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'not-the-password',
        ])->assertStatus(401);
    }

    #[Test]
    public function audit_records_contain_no_sensitive_fields(): void
    {
        // Failed login, successful login, an MFA challenge, a failed code, and
        // a recovery-code sign-in all pass through the audit path here.
        $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'not-the-password',
        ])->assertStatus(401);

        $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ])->assertStatus(200);

        $this->enableMfa();
        $challenge = $this->loginChallenge();

        $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => '000000',
        ])->assertStatus(422);

        $this->postJson('/api/mfa/verify', [
            'challenge' => $this->loginChallenge(),
            'code' => $this->recoveryCodes[0],
            'use_recovery_code' => true,
        ])->assertStatus(200);

        $this->assertNotEmpty($this->records);

        $allowed = [
            'security_event',
            'category',
            'outcome',
            'reason',
            'action',
            'method',
            'user_id',
            'account_ref',
            'source_ip',
        ];

        foreach ($this->records as $record) {
            $this->assertSame('security_event', $record['message']);
            $this->assertSame([], array_diff(array_keys($record['context']), $allowed));

            $json = json_encode($record['context']) ?: '';

            $this->assertStringNotContainsString('admin@test.local', $json);
            $this->assertStringNotContainsString($this->password, $json);
            $this->assertStringNotContainsString($this->recoveryCodes[0], $json);
            $this->assertStringNotContainsString('000000', $json);
        }
    }

    // Helpers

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

    private function fromNewIp(): static
    {
        $this->ipCounter++;

        return $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$this->ipCounter]);
    }

    private function loginChallenge(): string
    {
        $response = $this->fromNewIp()->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => $this->password,
        ])->assertStatus(200)->assertJson(['mfa_required' => true]);

        return $response->json('challenge');
    }

    private function failMfaFiveTimes(string $challenge): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->fromNewIp()->postJson('/api/mfa/verify', [
                'challenge' => $challenge,
                'code' => '000000',
            ])->assertStatus(422);
        }
    }

    /**
     * Enable the second factor and store known recovery codes on the test.
     *
     * @return string the TOTP secret, so a test can generate a valid code
     */
    private function enableMfa(): string
    {
        $secret = (new Google2FA())->generateSecretKey(32);

        $this->admin->mfa_secret = Crypt::encryptString($secret);
        $this->admin->mfa_enabled_at = now();
        $this->admin->save();

        $codes = [];
        $rows = [];

        for ($i = 0; $i < 10; $i++) {
            $code = strtoupper(Str::random(4).'-'.Str::random(4));
            $codes[] = $code;
            $rows[] = [
                'user_id' => $this->admin->id,
                'code_hash' => Hash::make($code),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        MfaRecoveryCode::insert($rows);

        $this->recoveryCodes = $codes;

        return $secret;
    }
}
