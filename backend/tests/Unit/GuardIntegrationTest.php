<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

// DatabaseTargetGuard lives in the global namespace and is mapped by Composer's
// PSR-4 autoloader as Tests\Support\DatabaseTargetGuard -> tests/support/DatabaseTargetGuard.php.
// require_once loads it once; PHP then finds the already-loaded class when
// \DatabaseTargetGuard is referenced below, so the autoloader is never re-triggered.
require_once __DIR__ . '/../support/DatabaseTargetGuard.php';

/**
 * Guard integration regression tests.
 *
 * These tests verify DatabaseTargetGuard behavior without connecting to a
 * database. The probe callback is injected, so no SQL is ever executed.
 * Coverage:
 *
 *   - Refused databases (source, migration rehearsal) are rejected before the
 *     allowlist is consulted.
 *   - Databases not on the allowlist are rejected.
 *   - Environment-source disagreement causes refusal.
 *   - Missing driver or database name causes refusal.
 *   - Allowed databases pass name-based checks and proceed to the probe.
 *   - Destructive selections require DDL rights; non-destructive selections do
 *     not.
 *   - Listing options (--list-tests, etc.) are treated as non-destructive.
 *
 * No database connection is opened in any test.
 */
class GuardIntegrationTest extends TestCase
{
    /** @var array<string> */
    private $server;
    /** @var array<string> */
    private $env;

    protected function setUp(): void
    {
        parent::setUp();

        $this->server = [
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE'   => 'scheduling_system_testing_isolated',
            'DB_URL'        => '',
        ];
        $this->env = [];
    }

    /** A probe that always succeeds and reports the requested database. */
    private static function okProbe(): \Closure
    {
        return static function (string $database): array {
            return [
                'ok'      => true,
                'identity'=> $database,
                'ddl'     => true,
                'error'   => null,
            ];
        };
    }

    /** A probe that always reports no DDL rights. */
    private static function noDdlProbe(): \Closure
    {
        return static function (string $database): array {
            return [
                'ok'      => true,
                'identity'=> $database,
                'ddl'     => false,
                'error'   => null,
            ];
        };
    }

    public function testAllowedDatabaseWithoutDdlPassesIdentityOnly(): void
    {
        $result = \DatabaseTargetGuard::verdict(
            'pgsql',
            'scheduling_system_testing_isolated',
            self::noDdlProbe(),
            requireDdl: false
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('scheduling_system_testing_isolated', $result['identity']);
        $this->assertTrue($result['probed']);
    }

    public function testAllowedDatabaseWithDdlPassesWhenRoleHasDdl(): void
    {
        $result = \DatabaseTargetGuard::verdict(
            'pgsql',
            'scheduling_system_testing_isolated',
            self::okProbe(),
            requireDdl: true
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('scheduling_system_testing_isolated', $result['identity']);
        $this->assertTrue($result['probed']);
    }

    public function testAllowedDatabaseWithoutDdlFailsWhenDdlRequired(): void
    {
        $result = \DatabaseTargetGuard::verdict(
            'pgsql',
            'scheduling_system_testing_isolated',
            self::noDdlProbe(),
            requireDdl: true
        );

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['problems']);
        $this->assertTrue($result['probed']);
        $this->assertTrue($result['ddl_required']);
    }

    public function testRefusedDatabaseIsRejectedBeforeAllowlist(): void
    {
        $result = \DatabaseTargetGuard::verdict(
            'pgsql',
            'scheduling_system',
            self::okProbe(),
            requireDdl: true
        );

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['problems']);
        $this->assertFalse($result['probed']);
    }

    public function testMigrationRehearsalDatabaseIsRejected(): void
    {
        $result = \DatabaseTargetGuard::verdict(
            'pgsql',
            'its_migration_rehearsal_20261014',
            self::okProbe(),
            requireDdl: true
        );

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['problems']);
        $this->assertFalse($result['probed']);
    }

    public function testDatabaseNotOnAllowlistIsRejected(): void
    {
        $result = \DatabaseTargetGuard::verdict(
            'pgsql',
            'some_other_database',
            self::okProbe(),
            requireDdl: true
        );

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['problems']);
        $this->assertFalse($result['probed']);
    }

    public function testForbiddenDatabaseIsRejected(): void
    {
        $result = \DatabaseTargetGuard::verdict(
            'pgsql',
            'scheduling_system_test_disposable_20261019',
            self::okProbe(),
            requireDdl: true
        );

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['problems']);
        $this->assertFalse($result['probed']);
    }

    public function testEmptyDatabaseNameIsRejected(): void
    {
        $result = \DatabaseTargetGuard::verdict(
            'pgsql',
            '',
            self::okProbe(),
            requireDdl: true
        );

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['problems']);
        $this->assertFalse($result['probed']);
    }

    public function testWrongDriverIsRejected(): void
    {
        $result = \DatabaseTargetGuard::verdict(
            'mysql',
            'scheduling_system_testing_isolated',
            self::okProbe(),
            requireDdl: true
        );

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['problems']);
        $this->assertFalse($result['probed']);
    }

    public function testEnvironmentDisagreementCausesRefusal(): void
    {
        $server = $this->server;
        $server['DB_DATABASE'] = 'different_database';
        $this->env['DB_DATABASE'] = 'yet_another_database';

        $problems = \DatabaseTargetGuard::environmentProblems(
            $server,
            $this->env,
            static fn (string $key): ?string => null
        );

        $this->assertNotEmpty($problems);
    }

    public function testEnvironmentAgreementPasses(): void
    {
        $problems = \DatabaseTargetGuard::environmentProblems(
            $this->server,
            $this->env,
            static fn (string $key): ?string => null
        );

        $this->assertEmpty($problems);
    }

    public function testListingOptionsAreNonDestructive(): void
    {
        $this->assertFalse(
            \DatabaseTargetGuard::selectionRequiresDdl(['--list-tests'])
        );
        $this->assertFalse(
            \DatabaseTargetGuard::selectionRequiresDdl(['--list-suites'])
        );
        $this->assertFalse(
            \DatabaseTargetGuard::selectionRequiresDdl(['--list-groups'])
        );
    }

    public function testEmptySelectionRequiresDdl(): void
    {
        // No filter means the whole suite is selected, which includes
        // destructive tests.
        $this->assertTrue(
            \DatabaseTargetGuard::selectionRequiresDdl([])
        );
    }

    public function testFilterSelectingDestructiveTestRequiresDdl(): void
    {
        $this->assertTrue(
            \DatabaseTargetGuard::selectionRequiresDdl(['--filter', 'DepartmentPreflightTest'])
        );
    }

    public function testFilterSelectingNonDestructiveTestDoesNotRequireDdl(): void
    {
        $this->assertFalse(
            \DatabaseTargetGuard::selectionRequiresDdl(['--filter', 'IsolatedE2ETest'])
        );
    }

    public function testExcludeFilterRemovesDestructiveTest(): void
    {
        $this->assertFalse(
            \DatabaseTargetGuard::selectionRequiresDdl([
                '--filter', 'DepartmentPreflightTest',
                '--exclude-filter', 'DepartmentPreflightTest',
            ])
        );
    }

    public function testUnreadableFilterFailsClosed(): void
    {
        // A filter the guard cannot parse is treated as selecting everything,
        // including destructive tests.
        $this->assertTrue(
            \DatabaseTargetGuard::selectionRequiresDdl(['--filter', '[invalid'])
        );
    }
}
