<?php

namespace Tests\Unit;

use App\Support\AdminBootstrapConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * SEC-DEPLOY-VAL-01 Phase 3A: pure database-free unit tests for fail-closed
 * initial administrator bootstrap credential handling.
 */
class AdminBootstrapConfigTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function nonTestingEnvironments(): array
    {
        return [
            'production' => ['production'],
            'staging' => ['staging'],
            'local' => ['local'],
            'empty' => [''],
        ];
    }

    #[DataProvider('nonTestingEnvironments')]
    public function test_missing_initial_password_fails_closed_outside_testing(string $env): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ADMIN_INITIAL_PASSWORD');

        AdminBootstrapConfig::resolveInitialPassword(null, $env);
    }

    public function test_whitespace_only_password_fails_closed_in_production(): void
    {
        $this->expectException(RuntimeException::class);

        AdminBootstrapConfig::resolveInitialPassword("   \t\n ", 'production');
    }

    public function test_testing_environment_generates_unique_ephemeral_password_when_unset(): void
    {
        $first = AdminBootstrapConfig::resolveInitialPassword(null, 'testing');
        $second = AdminBootstrapConfig::resolveInitialPassword('', 'testing');

        $this->assertGreaterThanOrEqual(AdminBootstrapConfig::MIN_PASSWORD_LENGTH, strlen($first));
        $this->assertNotSame('password', strtolower($first));
        $this->assertNotSame($first, $second);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function forbiddenPasswords(): array
    {
        return [
            'universal password' => ['password'],
            'uppercase password' => ['PASSWORD'],
            'admin1234567' => ['admin1234567'],
            'changeme1234' => ['changeme1234'],
        ];
    }

    #[DataProvider('forbiddenPasswords')]
    public function test_forbidden_universal_passwords_are_rejected_without_echoing_value(string $forbidden): void
    {
        try {
            AdminBootstrapConfig::resolveInitialPassword($forbidden, 'production');
            $this->fail('Forbidden universal password must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'ADMIN_INITIAL_PASSWORD uses a disallowed default or placeholder password. Supply a unique secret.',
                $e->getMessage()
            );
        }
    }

    public function test_short_password_is_rejected_outside_testing(): void
    {
        $short = 'Ab1!short9';

        try {
            AdminBootstrapConfig::resolveInitialPassword($short, 'production');
            $this->fail('Password shorter than minimum length must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString((string) AdminBootstrapConfig::MIN_PASSWORD_LENGTH, $e->getMessage());
            $this->assertStringNotContainsString($short, $e->getMessage());
        }
    }

    public function test_explicit_strong_password_is_accepted_verbatim(): void
    {
        $secret = 'Unique-Operator-Secret-2026!';

        $this->assertSame(
            $secret,
            AdminBootstrapConfig::resolveInitialPassword($secret, 'production')
        );
    }

    public function test_email_resolution_supports_default_valid_and_rejects_malformed(): void
    {
        $this->assertSame(
            AdminBootstrapConfig::DEFAULT_EMAIL,
            AdminBootstrapConfig::resolveInitialEmail(null)
        );
        $this->assertSame(
            'head@scheduling.example.edu',
            AdminBootstrapConfig::resolveInitialEmail('  head@scheduling.example.edu  ')
        );

        $this->expectException(RuntimeException::class);
        AdminBootstrapConfig::resolveInitialEmail('not-an-email');
    }

    public function test_database_seeder_does_not_contain_universal_bcrypt_password(): void
    {
        $seeder = file_get_contents(dirname(__DIR__, 2).'/database/seeders/DatabaseSeeder.php');

        $this->assertIsString($seeder);
        $this->assertStringNotContainsString("bcrypt('password')", $seeder);
        $this->assertStringContainsString('AdminBootstrapConfig::resolveInitialPassword', $seeder);
    }
}
