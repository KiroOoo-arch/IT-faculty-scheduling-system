<?php

namespace Tests\Unit;

use Database\Seeders\BitElecDemoPlaceholderSeeder;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * DB-free tests proving BitElecDemoPlaceholderSeeder enforces live PostgreSQL
 * host/port identity verification fail-closed BEFORE any seeder write executes,
 * in both Track A demo mode and testing-mode pgsql.
 */
class DemoSeederTargetGuardTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'ITFSS_DEMO_MODE',
            'ITFSS_DEMO_EXPECTED_DB',
            'ITFSS_DEMO_EXPECTED_USER',
            'ITFSS_DEMO_EXPECTED_HOST',
            'ITFSS_DEMO_EXPECTED_PORT',
            'DB_URL',
            'DATABASE_URL',
        ] as $key) {
            $this->savedEnv[$key] = [
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'getenv' => getenv($key),
            ];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $prev) {
            if ($prev['env'] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $prev['env'];
            }
            if ($prev['server'] === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $prev['server'];
            }
            if ($prev['getenv'] === false) {
                putenv($key);
            } else {
                putenv($key.'='.$prev['getenv']);
            }
        }
        parent::tearDown();
    }

    private function setEnvVar(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }

    private function configureDemoPgsqlEnv(array $overrides = []): void
    {
        $defaults = [
            'ITFSS_DEMO_MODE' => 'true',
            'ITFSS_DEMO_EXPECTED_DB' => 'itfss_track_a_demo',
            'ITFSS_DEMO_EXPECTED_USER' => 'itfss_track_a_runtime',
            'ITFSS_DEMO_EXPECTED_HOST' => '127.0.0.1',
            'ITFSS_DEMO_EXPECTED_PORT' => '5432',
            'DB_URL' => '',
            'DATABASE_URL' => '',
        ];

        foreach (array_merge($defaults, $overrides) as $k => $v) {
            $this->setEnvVar($k, (string) $v);
        }

        config([
            'app.env' => 'local',
            'database.default' => 'pgsql',
            'database.connections.pgsql.database' => 'itfss_track_a_demo',
            'database.connections.pgsql.username' => 'itfss_track_a_runtime',
            'database.connections.pgsql.host' => '127.0.0.1',
            'database.connections.pgsql.port' => '5432',
            'database.connections.pgsql.url' => '',
        ]);
    }

    private function configureTestingPgsqlEnv(array $envOverrides = [], array $configOverrides = []): void
    {
        $defaults = [
            'ITFSS_DEMO_MODE' => 'false',
            'ITFSS_DEMO_EXPECTED_HOST' => '127.0.0.1',
            'ITFSS_DEMO_EXPECTED_PORT' => '55439',
            'DB_URL' => '',
            'DATABASE_URL' => '',
        ];

        foreach (array_merge($defaults, $envOverrides) as $k => $v) {
            $this->setEnvVar($k, (string) $v);
        }

        config(array_merge([
            'app.env' => 'testing',
            'database.default' => 'pgsql',
            'database.connections.pgsql.driver' => 'pgsql',
            'database.connections.pgsql.database' => 'scheduling_system_testing',
            'database.connections.pgsql.username' => 'its_test_runner',
            'database.connections.pgsql.host' => '127.0.0.1',
            'database.connections.pgsql.port' => '55439',
            'database.connections.pgsql.url' => '',
        ], $configOverrides));
    }

    /** @param array<string, mixed> $liveRow */
    private function makeProbeOnlySeeder(bool &$writeAttempted, bool &$probeCalled, array $liveRow, bool $haltAfterSeedRooms = false): BitElecDemoPlaceholderSeeder
    {
        return new class($writeAttempted, $probeCalled, $liveRow, $haltAfterSeedRooms) extends BitElecDemoPlaceholderSeeder
        {
            private bool $writeFlag;
            private bool $probeFlag;
            private bool $halt;

            /** @param array<string, mixed> $row */
            public function __construct(bool &$writeFlag, bool &$probeFlag, array $row, bool $halt)
            {
                $this->writeFlag = &$writeFlag;
                $this->probeFlag = &$probeFlag;
                $this->halt = $halt;
                $this->setLiveIdentityProbe(function () use ($row): array {
                    $this->probeFlag = true;

                    return $row;
                });
            }

            protected function seedRooms(): void
            {
                $this->writeFlag = true;
                if ($this->halt) {
                    throw new \DomainException('GUARD_PASSED_BEFORE_WRITE');
                }
            }
        };
    }

    #[Test]
    public function it_aborts_before_any_write_when_expected_host_or_port_is_missing_in_demo_mode(): void
    {
        $this->configureDemoPgsqlEnv(['ITFSS_DEMO_EXPECTED_HOST' => '']);

        $writeAttempted = false;
        $probeCalled = false;

        $seeder = $this->makeProbeOnlySeeder($writeAttempted, $probeCalled, [
            'db' => 'itfss_track_a_demo',
            'usr' => 'itfss_track_a_runtime',
            'is_superuser' => false,
            'server_addr' => '127.0.0.1',
            'server_port' => 5432,
        ]);

        try {
            $seeder->run();
            $this->fail('Expected missing ITFSS_DEMO_EXPECTED_HOST to abort seeder before writes.');
        } catch (RuntimeException) {
            $this->assertFalse($probeCalled, 'Live probe must not execute when expected host is missing.');
            $this->assertFalse($writeAttempted, 'Seeder must never attempt any write when guard fails.');
        }
    }

    #[Test]
    public function it_aborts_before_any_write_when_live_host_or_port_mismatches_or_is_null(): void
    {
        $badProbes = [
            'wrong live host' => [
                'db' => 'itfss_track_a_demo',
                'usr' => 'itfss_track_a_runtime',
                'is_superuser' => false,
                'server_addr' => '10.0.0.42',
                'server_port' => 5432,
            ],
            'wrong live port' => [
                'db' => 'itfss_track_a_demo',
                'usr' => 'itfss_track_a_runtime',
                'is_superuser' => false,
                'server_addr' => '127.0.0.1',
                'server_port' => 55439,
            ],
            'unix socket null server_addr' => [
                'db' => 'itfss_track_a_demo',
                'usr' => 'itfss_track_a_runtime',
                'is_superuser' => false,
                'server_addr' => null,
                'server_port' => 5432,
            ],
            'null server_port' => [
                'db' => 'itfss_track_a_demo',
                'usr' => 'itfss_track_a_runtime',
                'is_superuser' => false,
                'server_addr' => '127.0.0.1',
                'server_port' => null,
            ],
        ];

        foreach ($badProbes as $label => $liveRow) {
            $this->configureDemoPgsqlEnv();
            $writeAttempted = false;
            $probeCalled = false;

            $seeder = $this->makeProbeOnlySeeder($writeAttempted, $probeCalled, $liveRow);

            try {
                $seeder->run();
                $this->fail("Expected {$label} to abort seeder before any write.");
            } catch (RuntimeException) {
                $this->assertFalse($writeAttempted, "Seeder wrote during {$label} failure.");
            }
        }
    }

    #[Test]
    public function it_requires_explicit_expected_host_and_port_in_testing_mode_pgsql_before_connecting(): void
    {
        $badEnvCases = [
            'missing expected host' => ['ITFSS_DEMO_EXPECTED_HOST' => ''],
            'missing expected port' => ['ITFSS_DEMO_EXPECTED_PORT' => ''],
            'zero expected port' => ['ITFSS_DEMO_EXPECTED_PORT' => '0'],
            'out-of-range expected port' => ['ITFSS_DEMO_EXPECTED_PORT' => '70000'],
            'non-numeric expected port' => ['ITFSS_DEMO_EXPECTED_PORT' => 'not-a-port'],
            'mismatched configured host' => ['ITFSS_DEMO_EXPECTED_HOST' => '10.0.0.5'],
            'mismatched configured port' => ['ITFSS_DEMO_EXPECTED_PORT' => '5432'],
        ];

        foreach ($badEnvCases as $label => $envOverrides) {
            $this->configureTestingPgsqlEnv($envOverrides);
            $writeAttempted = false;
            $probeCalled = false;

            $seeder = $this->makeProbeOnlySeeder($writeAttempted, $probeCalled, [
                'db' => 'scheduling_system_testing',
                'usr' => 'its_test_runner',
                'is_superuser' => false,
                'server_addr' => '127.0.0.1',
                'server_port' => 55439,
            ]);

            try {
                $seeder->run();
                $this->fail("Expected testing-mode pgsql {$label} to fail closed before connecting.");
            } catch (RuntimeException) {
                $this->assertFalse($probeCalled, "Live probe must not run for {$label}.");
                $this->assertFalse($writeAttempted, "Seeder must not write for {$label}.");
            }
        }
    }

    #[Test]
    public function it_rejects_wrong_or_unavailable_live_identity_in_testing_mode_pgsql_before_writing(): void
    {
        $badLiveRows = [
            'wrong live host' => [
                'db' => 'scheduling_system_testing',
                'usr' => 'its_test_runner',
                'is_superuser' => false,
                'server_addr' => '10.0.0.99',
                'server_port' => 55439,
            ],
            'wrong live port' => [
                'db' => 'scheduling_system_testing',
                'usr' => 'its_test_runner',
                'is_superuser' => false,
                'server_addr' => '127.0.0.1',
                'server_port' => 5432,
            ],
            'unavailable null server_addr' => [
                'db' => 'scheduling_system_testing',
                'usr' => 'its_test_runner',
                'is_superuser' => false,
                'server_addr' => null,
                'server_port' => 55439,
            ],
            'unavailable null server_port' => [
                'db' => 'scheduling_system_testing',
                'usr' => 'its_test_runner',
                'is_superuser' => false,
                'server_addr' => '127.0.0.1',
                'server_port' => null,
            ],
        ];

        foreach ($badLiveRows as $label => $liveRow) {
            $this->configureTestingPgsqlEnv();
            $writeAttempted = false;
            $probeCalled = false;

            $seeder = $this->makeProbeOnlySeeder($writeAttempted, $probeCalled, $liveRow);

            try {
                $seeder->run();
                $this->fail("Expected testing-mode pgsql {$label} to fail closed before writing.");
            } catch (RuntimeException) {
                $this->assertTrue($probeCalled, "Live probe should have run for {$label}.");
                $this->assertFalse($writeAttempted, "Seeder must not write for {$label}.");
            }
        }
    }

    #[Test]
    public function it_allows_testing_mode_pgsql_when_expected_and_live_host_port_match(): void
    {
        $validCases = [
            'exact ipv4 loopback' => [
                ['ITFSS_DEMO_EXPECTED_HOST' => '127.0.0.1', 'ITFSS_DEMO_EXPECTED_PORT' => '55439'],
                ['database.connections.pgsql.host' => '127.0.0.1', 'database.connections.pgsql.port' => '55439'],
                ['db' => 'scheduling_system_testing', 'usr' => 'its_test_runner', 'is_superuser' => false, 'server_addr' => '127.0.0.1', 'server_port' => 55439],
            ],
            'localhost to ipv6 loopback' => [
                ['ITFSS_DEMO_EXPECTED_HOST' => 'localhost', 'ITFSS_DEMO_EXPECTED_PORT' => '5432'],
                ['database.connections.pgsql.host' => 'localhost', 'database.connections.pgsql.port' => '5432'],
                ['db' => 'scheduling_system_testing', 'usr' => 'its_test_runner', 'is_superuser' => false, 'server_addr' => '::1', 'server_port' => 5432],
            ],
        ];

        foreach ($validCases as $label => [$envOverrides, $cfgOverrides, $liveRow]) {
            $this->configureTestingPgsqlEnv($envOverrides, $cfgOverrides);
            $writeAttempted = false;
            $probeCalled = false;

            $seeder = $this->makeProbeOnlySeeder($writeAttempted, $probeCalled, $liveRow, haltAfterSeedRooms: true);

            try {
                $seeder->run();
                $this->fail("Expected stubbed seedRooms() sentinel for {$label}.");
            } catch (\DomainException $e) {
                $this->assertSame('GUARD_PASSED_BEFORE_WRITE', $e->getMessage());
                $this->assertTrue($probeCalled, "Live probe must run before writes for {$label}.");
                $this->assertTrue($writeAttempted, "Guard should allow execution to reach seedRooms() for {$label}.");
            }
        }
    }
}
