<?php

namespace Tests\Unit;

use ArrayAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;
use RuntimeException;
use Tests\TestCase as AppTestCase;

require_once __DIR__.'/../support/DatabaseTargetGuard.php';

/**
 * Unit and DB-free subprocess regression tests for DatabaseTargetGuard,
 * the PostgreSQL guard bootstraps, and TestCase::setUpTraits() runtime
 * PDO identity enforcement (F-01 through F-04).
 *
 * Every test here runs without a live PostgreSQL database except the
 * explicitly opt-in live DDL-denial test (skipped unless an underprivileged
 * PostgreSQL role is explicitly configured).
 */
class GuardIntegrationTest extends PhpUnitTestCase
{
    private array $server = [];

    private array $env = [];

    /** @var ?array{driver: string, db: string, usr: string, server_addr: ?string, server_port: ?int, is_superuser: bool} */
    private ?array $savedVerifiedTarget = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->server = [
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE'   => 'scheduling_system_testing_isolated',
            'DB_HOST'       => '127.0.0.1',
            'DB_PORT'       => '5432',
            'DB_USERNAME'   => 'its_test_runner',
            'DB_PASSWORD'   => 'ephemeral-test-pass',
            'DB_URL'        => '',
            'DATABASE_URL'  => '',
        ];

        $this->env = $this->server;
        $this->savedVerifiedTarget = \DatabaseTargetGuard::verifiedTarget();
        \DatabaseTargetGuard::resetVerifiedTarget();
    }

    protected function tearDown(): void
    {
        if ($this->savedVerifiedTarget !== null) {
            \DatabaseTargetGuard::recordVerifiedTarget($this->savedVerifiedTarget);
        } else {
            \DatabaseTargetGuard::resetVerifiedTarget();
        }
        $this->savedVerifiedTarget = null;
        parent::tearDown();
    }


    /** A probe that always succeeds as a non-superuser with DDL and reports the requested database. */
    private static function okProbe(): \Closure
    {
        return static function (string $database): array {
            return [
                'ok'           => true,
                'identity'     => $database,
                'ddl'          => true,
                'is_superuser' => false,
                'error'        => null,
            ];
        };
    }

    /** A probe that always reports a non-superuser with no DDL rights. */
    private static function noDdlProbe(): \Closure
    {
        return static function (string $database): array {
            return [
                'ok'           => true,
                'identity'     => $database,
                'ddl'          => false,
                'is_superuser' => false,
                'error'        => null,
            ];
        };
    }

    // ------------------------------------------------------------------
    // Restored pre-existing regression tests (adapted for rolsuper=false)
    // ------------------------------------------------------------------

    public function testAllowedDatabaseWithoutDdlPassesIdentityOnly(): void
    {
        $result = \DatabaseTargetGuard::verdict(
            'pgsql',
            'scheduling_system_testing',
            self::noDdlProbe(),
            requireDdl: false
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('scheduling_system_testing', $result['identity']);
        $this->assertTrue($result['probed']);
    }

    public function testAllowedDatabaseWithDdlPassesWhenRoleHasDdl(): void
    {
        $result = \DatabaseTargetGuard::verdict(
            'pgsql',
            'scheduling_system_testing',
            self::okProbe(),
            requireDdl: true
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('scheduling_system_testing', $result['identity']);
        $this->assertTrue($result['probed']);
    }

    public function testIsolatedTestDatabasePassesWhenVerified(): void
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

    public function testAllowedDatabaseWithoutDdlFailsWhenDdlRequired(): void
    {
        $result = \DatabaseTargetGuard::verdict(
            'pgsql',
            'scheduling_system_testing',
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
            'scheduling_system_testing',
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

    // ------------------------------------------------------------------
    // F-01: Forbidden URL overrides (DB_URL, DATABASE_URL)
    // ------------------------------------------------------------------

    public function testNonEmptyDbUrlIsRefusedWithoutLeakingCredentials(): void
    {
        $scheme = 'postgresql';
        $user = 'prod_user';
        $credential = 'SuperSecret123';
        $host = 'prod.db';
        $port = '5432';
        $database = 'scheduling_system';
        $dbUrl = $scheme.'://'.$user.':'.$credential.'@'.$host.':'.$port.'/'.$database;
        $this->server['DB_URL'] = $dbUrl;

        $problems = \DatabaseTargetGuard::environmentProblems(
            $this->server,
            $this->env,
            static fn (string $key): string|false => false
        );

        $this->assertNotEmpty($problems);
        $joined = implode(' ', $problems);
        $this->assertStringContainsString('DB_URL', $joined);
        $this->assertStringNotContainsString($credential, $joined);
    }

    public function testNonEmptyDatabaseUrlIsRefusedWithoutLeakingCredentials(): void
    {
        $scheme = 'postgresql';
        $user = 'prod_user';
        $credential = 'SuperSecret456';
        $host = 'prod.db';
        $port = '5432';
        $database = 'scheduling_system';
        $databaseUrl = $scheme.'://'.$user.':'.$credential.'@'.$host.':'.$port.'/'.$database;
        $this->env['DATABASE_URL'] = $databaseUrl;

        $problems = \DatabaseTargetGuard::environmentProblems(
            $this->server,
            $this->env,
            static fn (string $key): string|false => false
        );

        $this->assertNotEmpty($problems);
        $joined = implode(' ', $problems);
        $this->assertStringContainsString('DATABASE_URL', $joined);
        $this->assertStringNotContainsString($credential, $joined);
    }

    // ------------------------------------------------------------------
    // F-02: 8-key environment agreement & redaction
    // ------------------------------------------------------------------

    public function testConsistentEnvironmentPasses(): void
    {
        $problems = \DatabaseTargetGuard::environmentProblems(
            $this->server,
            $this->env,
            static fn (string $key): string|false => false
        );

        $this->assertSame([], $problems);
    }

    public function testSplitDbHostPortUserAndPasswordAreRefused(): void
    {
        $this->env['DB_HOST'] = '10.0.0.88';
        $this->env['DB_PORT'] = '55439';
        $this->env['DB_USERNAME'] = 'other_role';
        $this->env['DB_PASSWORD'] = 'DifferentSecretPass!';

        $problems = \DatabaseTargetGuard::environmentProblems(
            $this->server,
            $this->env,
            static fn (string $key): string|false => false
        );

        $this->assertCount(4, $problems);
        $joined = implode("\n", $problems);
        $this->assertStringContainsString('DB_HOST', $joined);
        $this->assertStringContainsString('DB_PORT', $joined);
        $this->assertStringContainsString('DB_USERNAME', $joined);
        $this->assertStringContainsString('DB_PASSWORD', $joined);
        $this->assertStringContainsString('values redacted', $joined);
        $this->assertStringNotContainsString('DifferentSecretPass!', $joined);
        $this->assertStringNotContainsString('ephemeral-test-pass', $joined);
    }

    // ------------------------------------------------------------------
    // Control 2: Complete 14-case argv classification matrix
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: list<string>, 1: bool}>
     */
    public static function argvClassificationProvider(): array
    {
        return [
            '01_bare_list_tests'              => [['phpunit', '--list-tests'], true],
            '02_short_config_list_tests'      => [['phpunit', '-c', 'phpunit.xml', '--list-tests'], true],
            '03_long_config_list_tests'       => [['phpunit', '--configuration', 'phpunit.xml', '--list-tests'], true],
            '04_eq_config_colors_list_tests'  => [['phpunit', '--configuration=phpunit.xml', '--list-tests', '--colors=never'], true],
            '05_display_flags_list_tests'     => [['phpunit', '--list-tests', '--no-output', '--no-progress', '--no-results'], true],
            '06_full_suite_requires_ddl'      => [['phpunit'], false],
            '07_filtered_run_requires_ddl'    => [['phpunit', '--filter', 'IsolatedE2ETest'], false],
            '08_positional_path_rejected'     => [['phpunit', '--list-tests', 'tests/Feature/SomeTest.php'], false],
            '09_list_tests_with_filter'       => [['phpunit', '--list-tests', '--filter', 'Foo'], false],
            '10_list_tests_xml_rejected'      => [['phpunit', '--list-tests-xml', '/tmp/tests.xml'], false],
            '11_duplicate_list_tests'         => [['phpunit', '--list-tests', '--list-tests'], false],
            '12_list_groups_rejected'         => [['phpunit', '--list-groups'], false],
            '13_option_terminator_rejected'   => [['phpunit', '--list-tests', '--'], false],
            '14_unknown_flag_rejected'        => [['phpunit', '--list-tests', '--unknown-flag'], false],
            '15_empty_argv_fails_closed'      => [[], false],
            '16_list_suites_rejected'         => [['phpunit', '--list-suites'], false],
            '17_unreadable_filter_closed'     => [['phpunit', '--filter', '[invalid'], false],
            '18_exclude_filter_closed'        => [['phpunit', '--filter', 'DepartmentPreflightTest', '--exclude-filter', 'DepartmentPreflightTest'], false],
        ];
    }

    #[DataProvider('argvClassificationProvider')]
    public function testArgvClassificationMatrix(array $argv, bool $expectedListOnly): void
    {
        $this->assertSame($expectedListOnly, \DatabaseTargetGuard::isListTestsOnlyInvocation($argv));
        $this->assertSame(! $expectedListOnly, \DatabaseTargetGuard::selectionRequiresDdl($argv));
    }

    // ------------------------------------------------------------------
    // F-03: Superuser rejection in verdict()
    // ------------------------------------------------------------------

    public function testSuperuserRoleIsAlwaysRejected(): void
    {
        $probe = static fn (string $db): array => [
            'ok'           => true,
            'identity'     => $db,
            'ddl'          => true,
            'is_superuser' => true,
        ];

        $strict = \DatabaseTargetGuard::verdict('pgsql', 'scheduling_system_testing', $probe, true);
        $this->assertFalse($strict['ok']);
        $this->assertStringContainsString('superuser', implode(' ', $strict['problems']));

        $listOnly = \DatabaseTargetGuard::verdict('pgsql', 'scheduling_system_testing', $probe, false);
        $this->assertFalse($listOnly['ok']);
    }

    public function testNonSuperuserDatabaseOwnerWithDdlPasses(): void
    {
        $probe = static fn (string $db): array => [
            'ok'           => true,
            'identity'     => $db,
            'ddl'          => true,
            'is_superuser' => false,
        ];

        $verdict = \DatabaseTargetGuard::verdict('pgsql', 'scheduling_system_testing', $probe, true);
        $this->assertTrue($verdict['ok']);
        $this->assertFalse($verdict['is_superuser']);
        $this->assertTrue($verdict['ddl']);
    }

    // ------------------------------------------------------------------
    // Control 3: Runtime PDO identity & WeakMap caching (DB-free stubs)
    // ------------------------------------------------------------------

    private function makeStubPdo(): PDO
    {
        return new class extends PDO
        {
            public function __construct()
            {
                // Intentionally does not open a database connection.
            }
        };
    }

    private function recordTcpTarget(): void
    {
        \DatabaseTargetGuard::recordVerifiedTarget([
            'driver'       => 'pgsql',
            'db'           => 'scheduling_system_testing',
            'usr'          => 'its_test_runner',
            'server_addr'  => '127.0.0.1',
            'server_port'  => 55439,
            'is_superuser' => false,
        ]);
    }

    public function testDefaultPdoIdentityAndWeakMapCacheReuse(): void
    {
        $this->recordTcpTarget();
        $pdo = $this->makeStubPdo();
        $calls = 0;

        $resolver = static function (object $conn) use (&$calls): array {
            $calls++;

            return [
                'db'           => 'scheduling_system_testing',
                'usr'          => 'its_test_runner',
                'server_addr'  => '127.0.0.1',
                'server_port'  => 55439,
                'is_superuser' => false,
            ];
        };

        $entries = [['name' => 'pgsql', 'driver' => 'pgsql', 'pdo' => $pdo]];
        \DatabaseTargetGuard::assertRuntimeConnectionsMatch($entries, $resolver);
        \DatabaseTargetGuard::assertRuntimeConnectionsMatch($entries, $resolver);

        $this->assertSame(1, $calls, 'Same PDO instance must hit WeakMap cache on second call.');
    }

    public function testDifferentPdoInstanceIsReverifiedAndMismatchFails(): void
    {
        $this->recordTcpTarget();
        $pdo1 = $this->makeStubPdo();
        $pdo2 = $this->makeStubPdo();
        $calls = 0;

        $resolver = static function (object $conn) use (&$calls, $pdo1): array {
            $calls++;

            return [
                'db'           => $conn === $pdo1 ? 'scheduling_system_testing' : 'scheduling_system',
                'usr'          => 'its_test_runner',
                'server_addr'  => '127.0.0.1',
                'server_port'  => 55439,
                'is_superuser' => false,
            ];
        };

        \DatabaseTargetGuard::assertRuntimeConnectionsMatch([['name' => 'pgsql', 'driver' => 'pgsql', 'pdo' => $pdo1]], $resolver);
        $this->assertSame(1, $calls);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('runtime database "scheduling_system" does not match approved "scheduling_system_testing"');
        \DatabaseTargetGuard::assertRuntimeConnectionsMatch([['name' => 'pgsql', 'driver' => 'pgsql', 'pdo' => $pdo2]], $resolver);
    }

    public function testAdditionalConnectionsToTransactAreVerified(): void
    {
        $this->recordTcpTarget();
        $primaryPdo = $this->makeStubPdo();
        $secondaryPdo = $this->makeStubPdo();

        $resolver = static fn (object $conn): array => [
            'db'           => $conn === $primaryPdo ? 'scheduling_system_testing' : 'its_migration_rehearsal_20261014',
            'usr'          => 'its_test_runner',
            'server_addr'  => '127.0.0.1',
            'server_port'  => 55439,
            'is_superuser' => false,
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('secondary_pg');
        \DatabaseTargetGuard::assertRuntimeConnectionsMatch([
            ['name' => 'pgsql', 'driver' => 'pgsql', 'pdo' => $primaryPdo],
            ['name' => 'secondary_pg', 'driver' => 'pgsql', 'pdo' => $secondaryPdo],
        ], $resolver);
    }

    public function testRuntimeSuperuserIdentityIsRejected(): void
    {
        $this->recordTcpTarget();
        $pdo = $this->makeStubPdo();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('superuser');
        \DatabaseTargetGuard::assertRuntimeConnectionsMatch(
            [['name' => 'pgsql', 'driver' => 'pgsql', 'pdo' => $pdo]],
            static fn (): array => [
                'db'           => 'scheduling_system_testing',
                'usr'          => 'its_test_runner',
                'server_addr'  => '127.0.0.1',
                'server_port'  => 55439,
                'is_superuser' => true,
            ]
        );
    }

    public function testMissingIdentityFieldsFailClosed(): void
    {
        $this->recordTcpTarget();
        $pdo = $this->makeStubPdo();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no identity fields');
        \DatabaseTargetGuard::assertRuntimeConnectionsMatch(
            [['name' => 'pgsql', 'driver' => 'pgsql', 'pdo' => $pdo]],
            static fn (): array => []
        );
    }

    public function testIdentityQueryExceptionFailsClosed(): void
    {
        $this->recordTcpTarget();
        $pdo = $this->makeStubPdo();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('runtime identity query failed');
        \DatabaseTargetGuard::assertRuntimeConnectionsMatch(
            [['name' => 'pgsql', 'driver' => 'pgsql', 'pdo' => $pdo]],
            static function (): array {
                throw new RuntimeException('simulated socket disconnect');
            }
        );
    }

    public function testUnixSocketNullAddressIsNotWildcard(): void
    {
        // Approved TCP target must reject NULL runtime server_addr
        $this->recordTcpTarget();
        $tcpPdo = $this->makeStubPdo();

        try {
            \DatabaseTargetGuard::assertRuntimeConnectionsMatch(
                [['name' => 'pgsql', 'driver' => 'pgsql', 'pdo' => $tcpPdo]],
                static fn (): array => [
                    'db'           => 'scheduling_system_testing',
                    'usr'          => 'its_test_runner',
                    'server_addr'  => null,
                    'server_port'  => null,
                    'is_superuser' => false,
                ]
            );
            $this->fail('Expected RuntimeException when runtime server_addr is NULL against TCP target.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('server_addr', $e->getMessage());
        }

        // Approved Unix-socket (NULL) target accepts NULL and rejects TCP
        \DatabaseTargetGuard::recordVerifiedTarget([
            'driver'       => 'pgsql',
            'db'           => 'scheduling_system_testing',
            'usr'          => 'its_test_runner',
            'server_addr'  => null,
            'server_port'  => null,
            'is_superuser' => false,
        ]);

        $unixPdo = $this->makeStubPdo();
        \DatabaseTargetGuard::assertRuntimeConnectionsMatch(
            [['name' => 'pgsql', 'driver' => 'pgsql', 'pdo' => $unixPdo]],
            static fn (): array => [
                'db'           => 'scheduling_system_testing',
                'usr'          => 'its_test_runner',
                'server_addr'  => null,
                'server_port'  => null,
                'is_superuser' => false,
            ]
        );
        $this->assertTrue(true);
    }

    /**
     * Build a DB-free PDO stub that records identity queries into $events and
     * returns $identityRow from PDO::query()->fetch(PDO::FETCH_ASSOC).
     *
     * @param  array<string, mixed>  $identityRow
     * @param  list<string>  $events
     */
    private function makeIdentityStubPdo(array $identityRow, array &$events, string $label = 'pdo_identity_query'): PDO
    {
        return new class($identityRow, $events, $label) extends PDO
        {
            /** @var array<string, mixed> */
            private array $row;

            /** @var list<string> */
            private array $events;

            private string $label;

            /**
             * @param  array<string, mixed>  $row
             * @param  list<string>  $events
             */
            public function __construct(array $row, array &$events, string $label)
            {
                $this->row = $row;
                $this->events = &$events;
                $this->label = $label;
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                $this->events[] = $this->label;

                return new class($this->row) extends PDOStatement
                {
                    /** @var array<string, mixed> */
                    private array $row;

                    /** @param  array<string, mixed>  $row */
                    public function __construct(array $row)
                    {
                        $this->row = $row;
                    }

                    public function fetch(
                        int $mode = PDO::FETCH_DEFAULT,
                        int $cursorOrientation = PDO::FETCH_ORI_NEXT,
                        int $cursorOffset = 0
                    ): mixed {
                        return $this->row;
                    }
                };
            }
        };
    }

    /**
     * Build a minimal Laravel-like container fake providing 'db' and 'config'
     * for invoking the production Tests\TestCase::setUpTraits() without booting
     * a real application or opening a PostgreSQL connection.
     *
     * @param  array<string, array{driver: string, write: PDO, read?: PDO}>  $connections
     */
    private function makeFakeApp(string $defaultConnection, array $connections): object
    {
        $config = new class($defaultConnection)
        {
            public function __construct(private readonly string $defaultConnection) {}

            public function get(string $key, mixed $default = null): mixed
            {
                return $key === 'database.default' ? $this->defaultConnection : $default;
            }
        };

        $dbManager = new class($connections)
        {
            /** @param  array<string, array{driver: string, write: PDO, read?: PDO}>  $connections */
            public function __construct(private readonly array $connections) {}

            public function connection(?string $name = null): object
            {
                if ($name === null || ! array_key_exists($name, $this->connections)) {
                    throw new RuntimeException('Unknown fake connection: '.(string) $name);
                }

                $spec = $this->connections[$name];
                $driver = $spec['driver'];
                $write = $spec['write'];
                $read = $spec['read'] ?? $write;

                return new class($driver, $write, $read)
                {
                    public function __construct(
                        private readonly string $driver,
                        private readonly PDO $write,
                        private readonly PDO $read,
                    ) {}

                    public function getDriverName(): string
                    {
                        return $this->driver;
                    }

                    public function getPdo(): PDO
                    {
                        return $this->write;
                    }

                    public function getReadPdo(): PDO
                    {
                        return $this->read;
                    }
                };
            }
        };

        return new class($config, $dbManager) implements ArrayAccess
        {
            public function __construct(
                private readonly object $config,
                private readonly object $dbManager,
            ) {}

            public function make(string $abstract): mixed
            {
                return match ($abstract) {
                    'db'     => $this->dbManager,
                    'config' => $this->config,
                    default  => throw new RuntimeException('Unexpected container binding: '.$abstract),
                };
            }

            public function offsetExists(mixed $offset): bool
            {
                return $offset === 'config' || $offset === 'db';
            }

            public function offsetGet(mixed $offset): mixed
            {
                return $this->make((string) $offset);
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
                // No-op for read-only test fake.
            }

            public function offsetUnset(mixed $offset): void
            {
                // No-op for read-only test fake.
            }
        };
    }

    /**
     * Build a fixture subclass that inherits the production Tests\TestCase::setUpTraits()
     * unchanged and uses RefreshDatabase with refreshDatabase() overridden to record execution.
     *
     * @param  list<string>  $events
     * @param  list<string|null>|null  $overrideConnections
     */
    private function makeLifecycleFixture(array &$events, object $fakeApp, ?array $overrideConnections = null): AppTestCase
    {
        $fixture = new class('lifecycle_probe') extends AppTestCase
        {
            use RefreshDatabase;

            /** @var list<string> */
            private array $events = [];

            /** @var list<string|null>|null */
            private ?array $overrideConnections = null;

            /**
             * @param  list<string>  $events
             * @param  list<string|null>|null  $overrideConnections
             */
            public function configureFixture(array &$events, ?array $overrideConnections = null): void
            {
                $this->events = &$events;
                $this->overrideConnections = $overrideConnections;
            }

            public function setFakeApp(object $app): void
            {
                $this->app = $app;
            }

            public function invokeSetUpTraits(): array
            {
                return $this->setUpTraits();
            }

            public function refreshDatabase(): void
            {
                $this->events[] = 'refreshDatabase';
            }

            protected function connectionsToTransact(): array
            {
                return $this->overrideConnections ?? [null];
            }
        };

        $fixture->configureFixture($events, $overrideConnections);
        $fixture->setFakeApp($fakeApp);

        return $fixture;
    }

    public function testValidationRunsBeforeDatabaseTraitsExecute(): void
    {
        // Exercises the real production Tests\TestCase::setUpTraits() via a
        // subclass that inherits it unchanged and uses RefreshDatabase.
        $this->recordTcpTarget();

        // 1. Passing guard validates runtime PDO strictly BEFORE parent::setUpTraits() invokes refreshDatabase().
        $events = [];
        $goodPdo = $this->makeIdentityStubPdo([
            'db'           => 'scheduling_system_testing',
            'usr'          => 'its_test_runner',
            'server_addr'  => '127.0.0.1',
            'server_port'  => 55439,
            'is_superuser' => false,
        ], $events, 'pdo_identity_query');

        $goodFixture = $this->makeLifecycleFixture(
            $events,
            $this->makeFakeApp('pgsql', ['pgsql' => ['driver' => 'pgsql', 'write' => $goodPdo]])
        );
        $usedTraits = $goodFixture->invokeSetUpTraits();

        $this->assertArrayHasKey(RefreshDatabase::class, $usedTraits);
        $this->assertSame(['pdo_identity_query', 'refreshDatabase'], $events);

        // 2. Failing guard aborts inside Tests\TestCase::setUpTraits() before refreshDatabase() can execute.
        $failEvents = [];
        $badPdo = $this->makeIdentityStubPdo([
            'db'           => 'scheduling_system',
            'usr'          => 'its_test_runner',
            'server_addr'  => '127.0.0.1',
            'server_port'  => 55439,
            'is_superuser' => false,
        ], $failEvents, 'pdo_identity_query');

        $badFixture = $this->makeLifecycleFixture(
            $failEvents,
            $this->makeFakeApp('pgsql', ['pgsql' => ['driver' => 'pgsql', 'write' => $badPdo]])
        );

        try {
            $badFixture->invokeSetUpTraits();
            $this->fail('Expected RuntimeException on mismatched runtime PDO.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('scheduling_system', $e->getMessage());
            $this->assertSame(['pdo_identity_query'], $failEvents, 'refreshDatabase() must never run after a guard refusal.');
        }
    }

    public function testSetUpTraitsHonorsOverriddenConnectionsToTransactMethod(): void
    {
        $this->recordTcpTarget();
        $events = [];

        $primaryPdo = $this->makeIdentityStubPdo([
            'db'           => 'scheduling_system_testing',
            'usr'          => 'its_test_runner',
            'server_addr'  => '127.0.0.1',
            'server_port'  => 55439,
            'is_superuser' => false,
        ], $events, 'primary_query');

        $secondaryBadPdo = $this->makeIdentityStubPdo([
            'db'           => 'scheduling_system',
            'usr'          => 'its_test_runner',
            'server_addr'  => '127.0.0.1',
            'server_port'  => 55439,
            'is_superuser' => false,
        ], $events, 'secondary_query');

        $fixture = $this->makeLifecycleFixture(
            $events,
            $this->makeFakeApp('pgsql', [
                'pgsql'           => ['driver' => 'pgsql', 'write' => $primaryPdo],
                'pgsql_secondary' => ['driver' => 'pgsql', 'write' => $secondaryBadPdo],
            ]),
            ['pgsql', 'pgsql_secondary']
        );

        try {
            $fixture->invokeSetUpTraits();
            $this->fail('Expected RuntimeException when secondary connection from connectionsToTransact() mismatches.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('pgsql_secondary', $e->getMessage());
            $this->assertSame(['primary_query', 'secondary_query'], $events);
        }
    }

    public function testSetUpTraitsValidatesDistinctReadPdoAndDeduplicatesIdenticalReadPdo(): void
    {
        $this->recordTcpTarget();

        // 1. Identical read/write PDO triggers only a single identity query.
        $sameEvents = [];
        $sharedPdo = $this->makeIdentityStubPdo([
            'db'           => 'scheduling_system_testing',
            'usr'          => 'its_test_runner',
            'server_addr'  => '127.0.0.1',
            'server_port'  => 55439,
            'is_superuser' => false,
        ], $sameEvents, 'shared_query');

        $sameFixture = $this->makeLifecycleFixture(
            $sameEvents,
            $this->makeFakeApp('pgsql', [
                'pgsql' => ['driver' => 'pgsql', 'write' => $sharedPdo, 'read' => $sharedPdo],
            ])
        );
        $sameFixture->invokeSetUpTraits();
        $this->assertSame(['shared_query', 'refreshDatabase'], $sameEvents);

        // 2. Distinct read PDO pointing at a refused database is rejected before refreshDatabase().
        $splitEvents = [];
        $writePdo = $this->makeIdentityStubPdo([
            'db'           => 'scheduling_system_testing',
            'usr'          => 'its_test_runner',
            'server_addr'  => '127.0.0.1',
            'server_port'  => 55439,
            'is_superuser' => false,
        ], $splitEvents, 'write_query');

        $badReadPdo = $this->makeIdentityStubPdo([
            'db'           => 'scheduling_system',
            'usr'          => 'its_test_runner',
            'server_addr'  => '127.0.0.1',
            'server_port'  => 55439,
            'is_superuser' => false,
        ], $splitEvents, 'read_query');

        $splitFixture = $this->makeLifecycleFixture(
            $splitEvents,
            $this->makeFakeApp('pgsql', [
                'pgsql' => ['driver' => 'pgsql', 'write' => $writePdo, 'read' => $badReadPdo],
            ])
        );

        try {
            $splitFixture->invokeSetUpTraits();
            $this->fail('Expected RuntimeException when distinct read PDO mismatches approved target.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('pgsql:read', $e->getMessage());
            $this->assertSame(['write_query', 'read_query'], $splitEvents);
        }
    }

    public function testWeakMapCacheDoesNotReuseAcrossDifferentTargets(): void
    {
        $this->recordTcpTarget();
        $pdo = $this->makeStubPdo();
        $calls = 0;

        $resolver = static function () use (&$calls): array {
            $calls++;

            return [
                'db'           => 'scheduling_system_testing',
                'usr'          => 'its_test_runner',
                'server_addr'  => '127.0.0.1',
                'server_port'  => 55439,
                'is_superuser' => false,
            ];
        };

        \DatabaseTargetGuard::assertRuntimeConnectionsMatch(
            [['name' => 'pgsql', 'driver' => 'pgsql', 'pdo' => $pdo]],
            $resolver
        );
        $this->assertSame(1, $calls);

        // Switching the recorded target invalidates the cached signature for the same PDO object.
        \DatabaseTargetGuard::recordVerifiedTarget([
            'driver'       => 'pgsql',
            'db'           => 'scheduling_system_testing_isolated',
            'usr'          => 'its_test_runner',
            'server_addr'  => '127.0.0.1',
            'server_port'  => 55439,
            'is_superuser' => false,
        ]);

        try {
            \DatabaseTargetGuard::assertRuntimeConnectionsMatch(
                [['name' => 'pgsql', 'driver' => 'pgsql', 'pdo' => $pdo]],
                $resolver
            );
            $this->fail('Expected RuntimeException when target signature changes for a previously cached PDO.');
        } catch (RuntimeException) {
            $this->assertSame(2, $calls, 'Changed target signature must force a fresh runtime identity query.');
        }
    }

    public function testResolveEnvMatchesLaravelPrecedenceAndEmptySemantics(): void
    {
        $getenv = static fn (string $k): string|false => match ($k) {
            'DB_HOST' => 'from_getenv',
            'DB_PORT' => '5432',
            default   => false,
        };

        // 1. $_SERVER takes precedence over $_ENV and getenv().
        $this->assertSame('from_server', \DatabaseTargetGuard::resolveEnv(
            'DB_HOST',
            ['DB_HOST' => 'from_server'],
            ['DB_HOST' => 'from_env'],
            $getenv,
            'default_host'
        ));

        // 2. $_ENV takes precedence over getenv().
        $this->assertSame('from_env', \DatabaseTargetGuard::resolveEnv(
            'DB_HOST',
            [],
            ['DB_HOST' => 'from_env'],
            $getenv,
            'default_host'
        ));

        // 3. Explicit empty string '' in $_SERVER stops fallback to $_ENV, getenv(), and $default.
        $this->assertSame('', \DatabaseTargetGuard::resolveEnv(
            'DB_HOST',
            ['DB_HOST' => ''],
            ['DB_HOST' => 'from_env'],
            $getenv,
            'default_host'
        ));

        // 4. Explicit '0' is defined and never falls back to $default.
        $this->assertSame('0', \DatabaseTargetGuard::resolveEnv(
            'DB_PORT',
            ['DB_PORT' => '0'],
            [],
            static fn (): string|false => false,
            '5432'
        ));

        // 5. Missing in all sources returns $default.
        $this->assertSame('127.0.0.1', \DatabaseTargetGuard::resolveEnv(
            'DB_HOST',
            [],
            [],
            static fn (): string|false => false,
            '127.0.0.1'
        ));

        // 6. Laravel Env::getOption() transforms: (empty), (null), outer quotes, and non-scalar skipping.
        $this->assertSame('', \DatabaseTargetGuard::resolveEnv(
            'DB_HOST',
            ['DB_HOST' => '(empty)'],
            ['DB_HOST' => 'from_env'],
            $getenv,
            'default_host'
        ));
        $this->assertSame('127.0.0.1', \DatabaseTargetGuard::resolveEnv(
            'DB_HOST',
            ['DB_HOST' => '"127.0.0.1"'],
            [],
            static fn (): string|false => false,
            'default_host'
        ));
        $this->assertSame('from_env', \DatabaseTargetGuard::resolveEnv(
            'DB_HOST',
            ['DB_HOST' => ['non-scalar']],
            ['DB_HOST' => 'from_env'],
            $getenv,
            'default_host'
        ));
    }

    public function testEnvironmentProblemsRefusesEmptyVsNonEmptyDisagreement(): void
    {
        $problems = \DatabaseTargetGuard::environmentProblems(
            ['DB_HOST' => '', 'DB_URL' => ''],
            ['DB_HOST' => '127.0.0.1', 'DB_URL' => ''],
            static fn (): string|false => false
        );

        $this->assertCount(1, $problems);
        $this->assertStringContainsString('DB_HOST', $problems[0]);
        $this->assertStringContainsString('<empty>', $problems[0]);
    }

    public function testSelectEnvironmentFileMirrorsLaravelAppEnvFallback(): void
    {
        $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'itfss_env_select_'.bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);

        try {
            $this->assertSame('.env', \DatabaseTargetGuard::selectEnvironmentFile($tmpDir, null));
            $this->assertSame('.env', \DatabaseTargetGuard::selectEnvironmentFile($tmpDir, 'testing'));

            file_put_contents($tmpDir.DIRECTORY_SEPARATOR.'.env.testing', '');
            $this->assertSame('.env.testing', \DatabaseTargetGuard::selectEnvironmentFile($tmpDir, 'testing'));
            $this->assertSame('.env', \DatabaseTargetGuard::selectEnvironmentFile($tmpDir, 'staging'));
        } finally {
            @unlink($tmpDir.DIRECTORY_SEPARATOR.'.env.testing');
            @rmdir($tmpDir);
        }
    }

    // ------------------------------------------------------------------
    // F-04: DB-free subprocess tests of both PostgreSQL bootstraps
    // ------------------------------------------------------------------

    /**
     * Run a bootstrap file in an isolated PHP child process with a fully
     * specified 8-key DB environment map so any local .env cannot inject values.
     *
     * @param  array<string, string>  $overrides
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runBootstrapSubprocess(string $bootstrapRelativePath, array $overrides): array
    {
        $bootstrapPath = realpath(__DIR__.'/../'.$bootstrapRelativePath);
        $this->assertNotFalse($bootstrapPath, "Bootstrap not found: {$bootstrapRelativePath}");

        $env = array_merge([
            'PATH'          => (string) (getenv('PATH') ?: ''),
            'SYSTEMROOT'    => (string) (getenv('SYSTEMROOT') ?: ''),
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE'   => 'scheduling_system_testing',
            'DB_HOST'       => '127.0.0.1',
            'DB_PORT'       => '5432',
            'DB_USERNAME'   => 'its_test_runner',
            'DB_PASSWORD'   => 'ephemeral-pass',
            'DB_URL'        => '',
            'DATABASE_URL'  => '',
        ], $overrides);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = proc_open([PHP_BINARY, $bootstrapPath], $descriptors, $pipes, dirname(__DIR__, 2), $env);
        $this->assertIsResource($proc);

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exit = proc_close($proc);

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function bootstrapUrlOverrideProvider(): array
    {
        return [
            'pgsql_guard_DB_URL'        => ['bootstrap.pgsql-guard.php', 'DB_URL'],
            'pgsql_guard_DATABASE_URL'  => ['bootstrap.pgsql-guard.php', 'DATABASE_URL'],
            'integration_DB_URL'        => ['bootstrap.laravel-integration.php', 'DB_URL'],
            'integration_DATABASE_URL'  => ['bootstrap.laravel-integration.php', 'DATABASE_URL'],
        ];
    }

    #[DataProvider('bootstrapUrlOverrideProvider')]
    public function testBootstrapRefusesUrlOverrideWithoutTouchingDatabase(string $bootstrap, string $urlKey): void
    {
        $scheme = 'postgresql';
        $user = 'prod';
        $credential = 'SecretUrlPass77';
        $host = 'prod.invalid';
        $port = '5432';
        $database = 'scheduling_system';
        $overrideUrl = $scheme.'://'.$user.':'.$credential.'@'.$host.':'.$port.'/'.$database;
        $res = $this->runBootstrapSubprocess($bootstrap, [$urlKey => $overrideUrl]);

        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString($urlKey, $res['stderr']);
        $this->assertStringContainsString('No test was loaded and no database was contacted', $res['stderr']);
        $this->assertStringNotContainsString($credential, $res['stderr']);
    }

    public function testBootstrapRefusesSourceDatabaseBeforeProbing(): void
    {
        $res = $this->runBootstrapSubprocess('bootstrap.pgsql-guard.php', [
            'DB_DATABASE' => 'scheduling_system',
        ]);

        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('scheduling_system', $res['stderr']);
        $this->assertStringContainsString('never a test target', $res['stderr']);
    }

    // ------------------------------------------------------------------
    // Control 5: Live DDL-denial test (opt-in only; requires separate role)
    // ------------------------------------------------------------------

    public function testLiveDdlDisabledRoleIsRejectedWhenUnderprivilegedRoleConfigured(): void
    {
        $role = getenv('ITFSS_LIVE_UNDERPRIVILEGED_PG_ROLE');
        $pass = getenv('ITFSS_LIVE_UNDERPRIVILEGED_PG_PASSWORD');
        $port = getenv('ITFSS_LIVE_PG_PORT');

        if ($role === false || $role === '' || $pass === false || $pass === '' || $port === false || $port === '') {
            $this->markTestSkipped(
                'Live DDL-denial verification requires separate owner authorization and an intentionally underprivileged '
                .'non-superuser PostgreSQL role (no CREATE on schema public) provided via '
                .'ITFSS_LIVE_UNDERPRIVILEGED_PG_ROLE, ITFSS_LIVE_UNDERPRIVILEGED_PG_PASSWORD, and ITFSS_LIVE_PG_PORT.'
            );
        }

        $res = $this->runBootstrapSubprocess('bootstrap.pgsql-guard.php', [
            'DB_HOST'     => '127.0.0.1',
            'DB_PORT'     => (string) $port,
            'DB_USERNAME' => (string) $role,
            'DB_PASSWORD' => (string) $pass,
            'DB_DATABASE' => 'scheduling_system_testing',
        ]);

        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('cannot create objects in schema public', $res['stderr']);
    }

    /**
     * F-03 / Finding 4: When no verified PostgreSQL target identity has been
     * recorded (simulating --no-configuration or --bootstrap vendor/autoload.php),
     * Tests\TestCase::setUpTraits() must fail closed BEFORE RefreshDatabase or
     * any migration trait can run when PostgreSQL is configured.
     */
    public function testSetUpTraitsFailsClosedForPgsqlWithoutVerifiedTargetBeforeTraits(): void
    {
        \DatabaseTargetGuard::resetVerifiedTarget();

        $events = [];
        $fakeConfig = new class(['database.default' => 'pgsql', 'database.connections.pgsql.driver' => 'pgsql']) {
            public function __construct(private array $values) {}
            public function get(string $key, mixed $default = null): mixed
            {
                return $this->values[$key] ?? $default;
            }
        };

        $fakeApp = new class($fakeConfig) implements \ArrayAccess {
            public function __construct(private object $config) {}
            public function resolved(string $abstract): bool { return false; }
            public function offsetExists(mixed $offset): bool { return $offset === 'config'; }
            public function offsetGet(mixed $offset): mixed { return $this->config; }
            public function offsetSet(mixed $offset, mixed $value): void {}
            public function offsetUnset(mixed $offset): void {}
        };

        $fixture = new class('unbootstrappedPgsql') extends \Tests\TestCase {
            public array $events = [];
            public function injectFixture(object $app, array &$events): void
            {
                $this->app = $app;
                $this->events = &$events;
            }
            protected function refreshDatabase(): void
            {
                $this->events[] = 'refreshDatabase';
            }
            public function invokeSetUpTraits(): array
            {
                return $this->setUpTraits();
            }
        };
        $fixture->injectFixture($fakeApp, $events);

        try {
            $fixture->invokeSetUpTraits();
            $this->fail('Expected unbootstrapped pgsql setUpTraits() to throw RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('guarded PostgreSQL bootstrap', $e->getMessage());
            $this->assertSame([], $events, 'RefreshDatabase must never run before guard failure.');
        }
    }

    /**
     * F-03 / Finding 4: SQLite suites have no recorded PostgreSQL target and
     * must remain completely unaffected by the unbootstrapped pgsql fail-closed gate.
     */
    public function testSetUpTraitsAllowsSqliteWhenNoPostgresTargetIsRecorded(): void
    {
        \DatabaseTargetGuard::resetVerifiedTarget();

        $fakeConfig = new class(['database.default' => 'sqlite', 'database.connections.sqlite.driver' => 'sqlite']) {
            public function __construct(private array $values) {}
            public function get(string $key, mixed $default = null): mixed
            {
                return $this->values[$key] ?? $default;
            }
        };

        $fakeApp = new class($fakeConfig) implements \ArrayAccess {
            public function __construct(private object $config) {}
            public function resolved(string $abstract): bool { return false; }
            public function offsetExists(mixed $offset): bool { return $offset === 'config'; }
            public function offsetGet(mixed $offset): mixed { return $this->config; }
            public function offsetSet(mixed $offset, mixed $value): void {}
            public function offsetUnset(mixed $offset): void {}
        };

        $fixture = new class('sqliteWithoutPgGuard') extends \Tests\TestCase {
            public function injectFixture(object $app): void
            {
                $this->app = $app;
            }
            public function invokeSetUpTraits(): array
            {
                return $this->setUpTraits();
            }
        };
        $fixture->injectFixture($fakeApp);

        $traits = $fixture->invokeSetUpTraits();
        $this->assertIsArray($traits);
    }

    /**
     * Minor B: phpunit.xml and phpunit.phase2_test.xml must force APP_ENV=testing.
     */
    public function testPgPhpunitConfigsForceAppEnvTesting(): void
    {
        $backendRoot = dirname(__DIR__, 2);
        foreach (['phpunit.xml', 'phpunit.phase2_test.xml'] as $file) {
            $xml = simplexml_load_file($backendRoot . DIRECTORY_SEPARATOR . $file);
            $this->assertNotFalse($xml, "Failed to parse {$file}.");
            $nodes = $xml->xpath('//php/env[@name="APP_ENV"]');
            $this->assertCount(1, $nodes, "Expected single APP_ENV entry in {$file}.");
            $this->assertSame('testing', (string) $nodes[0]['value'], "Expected APP_ENV=testing in {$file}.");
            $this->assertSame('true', (string) $nodes[0]['force'], "Expected APP_ENV force=true in {$file}.");
        }
    }
}
