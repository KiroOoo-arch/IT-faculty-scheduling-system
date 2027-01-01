<?php

namespace Tests\Unit;

use App\Exceptions\DemoDatabaseTargetException;
use App\Support\DemoDatabaseTargetGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * DB-free unit tests for `DemoDatabaseTargetGuard`.
 *
 * Proves that every forbidden, default, cached, URL-overridden, or mismatched
 * target (including missing/mismatched host and port expectations) is rejected
 * BEFORE any database probe/connection callback is invoked, and that live
 * identity, server_addr/server_port, and superuser mismatches fail closed.
 */
class DemoDatabaseTargetGuardTest extends TestCase
{
    /** @return array<string, mixed> */
    private function validContext(array $overrides = []): array
    {
        return array_merge([
            'expected_db' => 'itfss_track_a_demo',
            'expected_user' => 'itfss_track_a_runtime',
            'expected_host' => '127.0.0.1',
            'expected_port' => '5432',
            'default_connection' => 'pgsql',
            'configured_db' => 'itfss_track_a_demo',
            'configured_user' => 'itfss_track_a_runtime',
            'configured_host' => '127.0.0.1',
            'configured_port' => '5432',
            'configured_url' => '',
            'config_cached' => false,
            'env' => [
                'DB_URL' => '',
                'DATABASE_URL' => '',
            ],
            'require_expected_user' => true,
        ], $overrides);
    }

    /** @return array<string, mixed> */
    private function validLiveResponse(array $overrides = []): array
    {
        return array_merge([
            'db' => 'itfss_track_a_demo',
            'usr' => 'itfss_track_a_runtime',
            'is_superuser' => false,
            'server_addr' => '127.0.0.1',
            'server_port' => 5432,
        ], $overrides);
    }

    /** @return array<string, array{0: string}> */
    public static function forbiddenDatabasesProvider(): array
    {
        return [
            'default development db' => ['scheduling_system'],
            'uppercase default db' => ['SCHEDULING_SYSTEM'],
            'disposable 20261019' => ['scheduling_system_test_disposable_20261019'],
            'disposable 20261017' => ['scheduling_system_test_disposable_20261017'],
            'disposable 20261018' => ['scheduling_system_test_disposable_20261018'],
            'integ05 test db' => ['it_faculty_sched_integ05_test'],
            'preserved MFA reference db' => ['itfss_demo_20261228'],
            'rehearsal db' => ['its_migration_rehearsal_20261014'],
            'laravel default' => ['laravel'],
            'postgres default' => ['postgres'],
        ];
    }

    #[Test]
    #[DataProvider('forbiddenDatabasesProvider')]
    public function it_refuses_forbidden_databases_before_opening_any_connection(string $forbiddenDb): void
    {
        $probeCalled = false;
        $probe = static function () use (&$probeCalled): array {
            $probeCalled = true;

            return ['db' => 'should_never_run', 'usr' => 'none', 'is_superuser' => false, 'server_addr' => '127.0.0.1', 'server_port' => 5432];
        };

        try {
            DemoDatabaseTargetGuard::verify(
                $this->validContext([
                    'expected_db' => $forbiddenDb,
                    'configured_db' => $forbiddenDb,
                ]),
                $probe
            );
            $this->fail("Expected forbidden database {$forbiddenDb} to be rejected.");
        } catch (DemoDatabaseTargetException) {
            $this->assertFalse($probeCalled, 'Live DB probe must never run for a forbidden database.');
        }
    }

    #[Test]
    public function it_refuses_cached_config_url_overrides_and_static_host_port_errors_before_connecting(): void
    {
        $probeCalled = false;
        $probe = static function () use (&$probeCalled): array {
            $probeCalled = true;

            return ['db' => 'itfss_track_a_demo', 'usr' => 'itfss_track_a_runtime', 'is_superuser' => false, 'server_addr' => '127.0.0.1', 'server_port' => 5432];
        };

        $badContexts = [
            $this->validContext(['config_cached' => true]),
            $this->validContext(['configured_url' => 'postgresql://demo_user:placeholder@127.0.0.1:5432/other']),
            $this->validContext(['env' => ['DB_URL' => 'postgresql://demo_user:placeholder@127.0.0.1:5432/other', 'DATABASE_URL' => '']]),
            $this->validContext(['env' => ['DB_URL' => '', 'DATABASE_URL' => 'postgresql://demo_user:placeholder@127.0.0.1:5432/other']]),
            $this->validContext(['default_connection' => 'sqlite']),
            $this->validContext(['expected_db' => '']),
            $this->validContext(['configured_db' => 'other_db']),
            $this->validContext(['expected_host' => '']),
            $this->validContext(['expected_host' => null]),
            $this->validContext(['configured_host' => '']),
            $this->validContext(['configured_host' => '10.0.0.99']),
            $this->validContext(['expected_port' => '']),
            $this->validContext(['expected_port' => null]),
            $this->validContext(['expected_port' => '0']),
            $this->validContext(['expected_port' => '70000']),
            $this->validContext(['expected_port' => 'not-a-port']),
            $this->validContext(['configured_port' => '']),
            $this->validContext(['configured_port' => '55439']),
            $this->validContext(['expected_user' => '', 'require_expected_user' => true]),
            $this->validContext(['configured_user' => 'postgres', 'expected_user' => 'postgres']),
            $this->validContext(['configured_user' => 'root', 'expected_user' => 'root']),
            $this->validContext(['configured_user' => 'wrong_role']),
        ];

        foreach ($badContexts as $index => $context) {
            try {
                DemoDatabaseTargetGuard::verify($context, $probe);
                $this->fail("Expected invalid context #{$index} to be refused.");
            } catch (DemoDatabaseTargetException $e) {
                $this->assertStringNotContainsString('postgresql://', $e->getMessage());
            }
        }

        $this->assertFalse($probeCalled, 'Live DB probe must never run when static checks fail.');
    }

    #[Test]
    public function it_refuses_live_database_role_superuser_and_host_port_mismatches(): void
    {
        $badLiveResponses = [
            $this->validLiveResponse(['db' => 'unexpected_db']),
            $this->validLiveResponse(['usr' => 'unexpected_role']),
            $this->validLiveResponse(['is_superuser' => true]),
            $this->validLiveResponse(['is_superuser' => 't']),
            $this->validLiveResponse(['is_superuser' => null]),
            $this->validLiveResponse(['server_addr' => '10.0.0.5']),
            $this->validLiveResponse(['server_addr' => '::1']),
            $this->validLiveResponse(['server_addr' => null]),
            $this->validLiveResponse(['server_addr' => '']),
            $this->validLiveResponse(['server_addr' => 'not-an-ip']),
            $this->validLiveResponse(['server_port' => 55439]),
            $this->validLiveResponse(['server_port' => null]),
            $this->validLiveResponse(['server_port' => 0]),
            $this->validLiveResponse(['server_port' => '']),
        ];

        foreach ($badLiveResponses as $index => $live) {
            try {
                DemoDatabaseTargetGuard::verify(
                    $this->validContext(),
                    static fn (): array => $live
                );
                $this->fail("Expected live mismatch #{$index} to fail closed.");
            } catch (DemoDatabaseTargetException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function it_handles_localhost_and_ipv6_loopback_deliberately(): void
    {
        $v4Result = DemoDatabaseTargetGuard::verify(
            $this->validContext(['expected_host' => 'localhost', 'configured_host' => 'localhost']),
            fn (): array => $this->validLiveResponse(['server_addr' => '127.0.0.1', 'server_port' => 5432])
        );
        $this->assertSame('127.0.0.1', $v4Result['server_addr']);

        $v6Result = DemoDatabaseTargetGuard::verify(
            $this->validContext(['expected_host' => 'localhost', 'configured_host' => 'localhost']),
            fn (): array => $this->validLiveResponse(['server_addr' => '::1', 'server_port' => 5432])
        );
        $this->assertSame('::1', $v6Result['server_addr']);

        $ipv6Explicit = DemoDatabaseTargetGuard::verify(
            $this->validContext(['expected_host' => '::1', 'configured_host' => '[::1]']),
            fn (): array => $this->validLiveResponse(['server_addr' => '::1', 'server_port' => 5432])
        );
        $this->assertSame('::1', $ipv6Explicit['server_addr']);

        $this->expectException(DemoDatabaseTargetException::class);
        DemoDatabaseTargetGuard::verify(
            $this->validContext(['expected_host' => 'localhost', 'configured_host' => 'localhost']),
            fn (): array => $this->validLiveResponse(['server_addr' => '192.168.1.50', 'server_port' => 5432])
        );
    }

    #[Test]
    public function it_passes_when_static_and_live_identity_match_for_non_superuser_role(): void
    {
        $result = DemoDatabaseTargetGuard::verify(
            $this->validContext(),
            fn (): array => $this->validLiveResponse()
        );

        $this->assertSame([
            'database' => 'itfss_track_a_demo',
            'user' => 'itfss_track_a_runtime',
            'is_superuser' => false,
            'server_addr' => '127.0.0.1',
            'server_port' => 5432,
        ], $result);
    }

    #[Test]
    public function it_evaluates_demo_mode_flag_deterministically(): void
    {
        $this->assertFalse(DemoDatabaseTargetGuard::isDemoModeEnabled([]));
        $this->assertFalse(DemoDatabaseTargetGuard::isDemoModeEnabled(['ITFSS_DEMO_MODE' => 'false']));
        $this->assertFalse(DemoDatabaseTargetGuard::isDemoModeEnabled(['ITFSS_DEMO_MODE' => '0']));
        $this->assertTrue(DemoDatabaseTargetGuard::isDemoModeEnabled(['ITFSS_DEMO_MODE' => 'true']));
        $this->assertTrue(DemoDatabaseTargetGuard::isDemoModeEnabled(['ITFSS_DEMO_MODE' => '1']));
    }

    #[Test]
    public function it_verifies_dns_hostnames_against_resolved_ipv4_and_ipv6_addresses(): void
    {
        $v4Resolver = static fn (string $host): array => $host === 'db.internal' ? ['10.20.0.15'] : [];
        $v4Result = DemoDatabaseTargetGuard::verify(
            $this->validContext(['expected_host' => 'db.internal', 'configured_host' => 'db.internal']),
            fn (): array => $this->validLiveResponse(['server_addr' => '10.20.0.15', 'server_port' => 5432]),
            $v4Resolver
        );
        $this->assertSame('10.20.0.15', $v4Result['server_addr']);

        $multiResolver = static fn (string $host): array => $host === 'db.internal'
            ? ['10.20.0.10', '2001:db8::5', '10.20.0.15']
            : [];
        $v6Result = DemoDatabaseTargetGuard::verify(
            $this->validContext(['expected_host' => 'db.internal', 'configured_host' => 'db.internal']),
            fn (): array => $this->validLiveResponse(['server_addr' => '2001:db8::5', 'server_port' => 5432]),
            $multiResolver
        );
        $this->assertSame('2001:db8::5', $v6Result['server_addr']);

        // Mismatched live IP for resolved DNS hostname must fail closed.
        try {
            DemoDatabaseTargetGuard::verify(
                $this->validContext(['expected_host' => 'db.internal', 'configured_host' => 'db.internal']),
                fn (): array => $this->validLiveResponse(['server_addr' => '10.99.99.99', 'server_port' => 5432]),
                $multiResolver
            );
            $this->fail('Expected mismatched resolved DNS IP to fail closed.');
        } catch (DemoDatabaseTargetException) {
            $this->addToAssertionCount(1);
        }

        // Empty DNS resolution result and resolver exceptions must fail closed.
        foreach ([
            static fn (string $host): array => [],
            static fn (string $host): array => ['not-an-ip'],
            static function (string $host): array {
                throw new \RuntimeException('DNS timeout');
            },
        ] as $idx => $badResolver) {
            try {
                DemoDatabaseTargetGuard::verify(
                    $this->validContext(['expected_host' => 'db.internal', 'configured_host' => 'db.internal']),
                    fn (): array => $this->validLiveResponse(['server_addr' => '10.20.0.15', 'server_port' => 5432]),
                    $badResolver
                );
                $this->fail("Expected failed/empty DNS resolution #{$idx} to fail closed.");
            } catch (DemoDatabaseTargetException) {
                $this->addToAssertionCount(1);
            }
        }

        // Null server address (Unix socket) must still fail closed for DNS hostnames.
        $this->expectException(DemoDatabaseTargetException::class);
        DemoDatabaseTargetGuard::verify(
            $this->validContext(['expected_host' => 'db.internal', 'configured_host' => 'db.internal']),
            fn (): array => $this->validLiveResponse(['server_addr' => null, 'server_port' => 5432]),
            $v4Resolver
        );
    }

    #[Test]
    public function it_uses_server_then_env_then_getenv_precedence_and_rejects_url_override_in_any_source(): void
    {
        $keys = ['ITFSS_DEMO_MODE', 'DB_URL', 'DATABASE_URL'];
        $savedServer = [];
        $savedEnv = [];
        $savedGetenv = [];

        foreach ($keys as $k) {
            $savedServer[$k] = array_key_exists($k, $_SERVER) ? $_SERVER[$k] : null;
            $savedEnv[$k] = array_key_exists($k, $_ENV) ? $_ENV[$k] : null;
            $g = getenv($k);
            $savedGetenv[$k] = $g === false ? null : $g;
        }

        $clearAll = static function () use ($keys): void {
            foreach ($keys as $k) {
                unset($_SERVER[$k], $_ENV[$k]);
                putenv($k);
            }
        };

        try {
            // Only in $_SERVER
            $clearAll();
            $_SERVER['ITFSS_DEMO_MODE'] = 'true';
            $this->assertTrue(DemoDatabaseTargetGuard::isDemoModeEnabled());

            // Only in $_ENV
            $clearAll();
            $_ENV['ITFSS_DEMO_MODE'] = 'true';
            $this->assertTrue(DemoDatabaseTargetGuard::isDemoModeEnabled());

            // Only in getenv()
            $clearAll();
            putenv('ITFSS_DEMO_MODE=true');
            $this->assertTrue(DemoDatabaseTargetGuard::isDemoModeEnabled());

            // Conflict: $_SERVER wins over $_ENV and getenv()
            $clearAll();
            $_SERVER['ITFSS_DEMO_MODE'] = 'false';
            $_ENV['ITFSS_DEMO_MODE'] = 'true';
            putenv('ITFSS_DEMO_MODE=true');
            $this->assertFalse(DemoDatabaseTargetGuard::isDemoModeEnabled());

            // Conflict: $_ENV wins over getenv() when $_SERVER unset
            $clearAll();
            $_ENV['ITFSS_DEMO_MODE'] = 'false';
            putenv('ITFSS_DEMO_MODE=true');
            $this->assertFalse(DemoDatabaseTargetGuard::isDemoModeEnabled());

            // URL override in ANY source (including when higher-priority source is empty) must be rejected.
            $scheme = 'postgresql';
            $user = 'demo_u';
            $cred = 'demo_p';
            $host = '127.0.0.1';
            $syntheticUrl = "{$scheme}://{$user}:{$cred}@{$host}:5432/itfss_track_a_demo";

            foreach (['DB_URL', 'DATABASE_URL'] as $urlKey) {
                foreach (['server', 'env', 'getenv', 'empty_server_nonempty_env', 'empty_both_nonempty_getenv'] as $mode) {
                    $clearAll();
                    if ($mode === 'server') {
                        $_SERVER[$urlKey] = $syntheticUrl;
                    } elseif ($mode === 'env') {
                        $_ENV[$urlKey] = $syntheticUrl;
                    } elseif ($mode === 'getenv') {
                        putenv("{$urlKey}={$syntheticUrl}");
                    } elseif ($mode === 'empty_server_nonempty_env') {
                        $_SERVER[$urlKey] = '';
                        $_ENV[$urlKey] = $syntheticUrl;
                    } elseif ($mode === 'empty_both_nonempty_getenv') {
                        $_SERVER[$urlKey] = '';
                        $_ENV[$urlKey] = '';
                        putenv("{$urlKey}={$syntheticUrl}");
                    }

                    try {
                        $ctx = $this->validContext();
                        unset($ctx['env']);
                        DemoDatabaseTargetGuard::verify($ctx, fn (): array => $this->validLiveResponse());
                        $this->fail("Expected {$urlKey} ({$mode}) override to fail closed.");
                    } catch (DemoDatabaseTargetException) {
                        $this->addToAssertionCount(1);
                    }
                }
            }
        } finally {
            foreach ($keys as $k) {
                if ($savedServer[$k] === null) {
                    unset($_SERVER[$k]);
                } else {
                    $_SERVER[$k] = $savedServer[$k];
                }
                if ($savedEnv[$k] === null) {
                    unset($_ENV[$k]);
                } else {
                    $_ENV[$k] = $savedEnv[$k];
                }
                if ($savedGetenv[$k] === null) {
                    putenv($k);
                } else {
                    putenv("{$k}={$savedGetenv[$k]}");
                }
            }
        }
    }
}
