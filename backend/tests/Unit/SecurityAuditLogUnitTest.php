<?php

namespace Tests\Unit;

use App\Services\SecurityAuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Field filtering and value sanitisation in the audit helper (SEC-P3-03,
 * Stage 2). These tests use no database.
 */
class SecurityAuditLogUnitTest extends TestCase
{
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
    }

    #[Test]
    public function only_allowlisted_context_fields_are_kept(): void
    {
        $request = Request::create('/api/login', 'POST', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.7',
        ]);

        SecurityAuditLog::record(
            SecurityAuditLog::LOGIN_FAILED,
            SecurityAuditLog::CATEGORY_AUTHENTICATION,
            [
                'outcome' => 'failure',
                'reason' => 'invalid_credentials',
                'user_id' => 7,
                // Everything below must be dropped, not logged.
                'email' => 'admin@test.local',
                'code' => '123456',
                'token' => 'secret-token',
                'challenge' => 'challenge-value',
                'secret' => 'JBSWY3DPEHPK3PXP',
                'password' => 'plain-text-password',
            ],
            $request,
        );

        $this->assertCount(1, $this->records);
        $this->assertSame('security_event', $this->records[0]['message']);

        $context = $this->records[0]['context'];

        $this->assertSame('auth.login.failed', $context['security_event']);
        $this->assertSame('authentication', $context['category']);
        $this->assertSame('failure', $context['outcome']);
        $this->assertSame('invalid_credentials', $context['reason']);
        $this->assertSame(7, $context['user_id']);
        $this->assertSame('203.0.113.7', $context['source_ip']);

        foreach (['email', 'code', 'token', 'challenge', 'secret', 'password'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $context);
        }
    }

    #[Test]
    public function control_characters_are_stripped_and_values_are_truncated(): void
    {
        SecurityAuditLog::record(
            SecurityAuditLog::LOGIN_FAILED,
            SecurityAuditLog::CATEGORY_AUTHENTICATION,
            [
                // A forged log-line prefix cannot survive the sanitiser.
                'reason' => "invalid\r\n[2026-01-01] production.ERROR forged",
                'action' => str_repeat('A', 200),
            ],
        );

        $context = $this->records[0]['context'];

        $this->assertSame('invalid[2026-01-01] production.ERROR forged', $context['reason']);
        $this->assertStringNotContainsString("\n", $context['reason']);
        $this->assertSame(64, strlen($context['action']));
    }

    #[Test]
    public function the_account_reference_is_keyed_normalised_and_holds_no_address(): void
    {
        $first = SecurityAuditLog::accountRef('Admin@Test.Local');
        $sameAccount = SecurityAuditLog::accountRef(' admin@test.local ');
        $otherAccount = SecurityAuditLog::accountRef('other@test.local');

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $first);
        $this->assertSame($first, $sameAccount);
        $this->assertNotSame($first, $otherAccount);
        $this->assertStringNotContainsString('@', $first);
    }
}
