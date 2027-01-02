<?php

namespace Tests\Unit;

use App\Support\PostgresTlsPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * DB-free unit tests for `PostgresTlsPolicy` (H-2 production PostgreSQL TLS).
 */
class PostgresTlsPolicyTest extends TestCase
{
    /** @return array<string, mixed> */
    private function validProductionConfig(array $overrides = []): array
    {
        return array_merge([
            'driver' => 'pgsql',
            'url' => null,
            'host' => 'db',
            'port' => '5432',
            'database' => 'itfss_prod',
            'username' => 'itfss_prod_api',
            'sslmode' => 'verify-full',
            'sslrootcert' => '/etc/ssl/certs/itfss-internal-ca.crt',
        ], $overrides);
    }

    #[Test]
    public function it_accepts_verify_full_with_readable_ca_in_production(): void
    {
        PostgresTlsPolicy::assertValid(
            $this->validProductionConfig(),
            'production',
            ['DB_URL' => '', 'DATABASE_URL' => ''],
            static fn (string $path): bool => $path === '/etc/ssl/certs/itfss-internal-ca.crt'
        );

        $this->addToAssertionCount(1);
    }

    /** @return array<string, array{0: string}> */
    public static function weakSslModesProvider(): array
    {
        return [
            'empty' => [''],
            'disable' => ['disable'],
            'allow' => ['allow'],
            'prefer' => ['prefer'],
            'require' => ['require'],
            'verify-ca' => ['verify-ca'],
            'unknown' => ['invalid-mode'],
        ];
    }

    #[Test]
    #[DataProvider('weakSslModesProvider')]
    public function it_rejects_weaker_or_unset_sslmode_in_production(string $sslmode): void
    {
        $this->expectException(RuntimeException::class);

        PostgresTlsPolicy::assertValid(
            $this->validProductionConfig(['sslmode' => $sslmode]),
            'production',
            ['DB_URL' => '', 'DATABASE_URL' => ''],
            static fn (): bool => true
        );
    }

    #[Test]
    public function it_rejects_missing_or_unreadable_ca_certificate_in_production(): void
    {
        foreach ([null, '', '   '] as $missing) {
            try {
                PostgresTlsPolicy::assertValid(
                    $this->validProductionConfig(['sslrootcert' => $missing]),
                    'production',
                    ['DB_URL' => '', 'DATABASE_URL' => ''],
                    static fn (): bool => true
                );
                $this->fail('Expected missing sslrootcert to be rejected in production.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(RuntimeException::class);
        PostgresTlsPolicy::assertValid(
            $this->validProductionConfig(),
            'production',
            ['DB_URL' => '', 'DATABASE_URL' => ''],
            static fn (): bool => false
        );
    }

    #[Test]
    public function it_rejects_db_url_and_database_url_overrides_in_production(): void
    {
        $buildUrl = static fn (string $sslMode): string => implode('', [
            'postgresql',
            '://',
            'u',
            ':',
            'p',
            '@',
            'db',
            ':5432/app?sslmode=',
            $sslMode,
        ]);

        $cases = [
            [$this->validProductionConfig(['url' => $buildUrl('disable')]), ['DB_URL' => '', 'DATABASE_URL' => '']],
            [$this->validProductionConfig(), ['DB_URL' => $buildUrl('prefer'), 'DATABASE_URL' => '']],
            [$this->validProductionConfig(), ['DB_URL' => '', 'DATABASE_URL' => $buildUrl('disable')]],
        ];

        foreach ($cases as [$cfg, $env]) {
            try {
                PostgresTlsPolicy::assertValid($cfg, 'production', $env, static fn (): bool => true);
                $this->fail('Expected URL override to be rejected in production.');
            } catch (RuntimeException $e) {
                $this->assertStringNotContainsString('postgresql://', $e->getMessage());
            }
        }
    }

    #[Test]
    public function it_rejects_empty_host_in_production(): void
    {
        $this->expectException(RuntimeException::class);

        PostgresTlsPolicy::assertValid(
            $this->validProductionConfig(['host' => '']),
            'production',
            ['DB_URL' => '', 'DATABASE_URL' => ''],
            static fn (): bool => true
        );
    }

    #[Test]
    public function it_allows_prefer_without_ca_only_in_explicit_local_and_testing(): void
    {
        foreach (['local', 'LOCAL', ' local ', 'testing', 'Testing', " \ttesting\n "] as $envName) {
            $this->assertFalse(PostgresTlsPolicy::requiresProductionTls($envName));

            PostgresTlsPolicy::assertValid(
                [
                    'driver' => 'pgsql',
                    'host' => '127.0.0.1',
                    'sslmode' => 'prefer',
                    'sslrootcert' => null,
                ],
                $envName,
                [],
                static fn (): bool => false
            );
            $this->addToAssertionCount(1);
        }
    }

    /** @return array<string, array{0: string}> */
    public static function productionEnforcedEnvironmentsProvider(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['   '],
            'prod' => ['prod'],
            'staging' => ['staging'],
            'production' => ['production'],
            'misspelled_produciton' => ['produciton'],
            'unknown' => ['uat'],
            'internal_space_local' => ['loc al'],
        ];
    }

    #[Test]
    #[DataProvider('productionEnforcedEnvironmentsProvider')]
    public function it_enforces_production_tls_policy_for_non_allowlisted_environments(string $envName): void
    {
        $this->assertTrue(PostgresTlsPolicy::requiresProductionTls($envName));

        try {
            PostgresTlsPolicy::assertValid(
                $this->validProductionConfig(['sslmode' => 'prefer']),
                $envName,
                ['DB_URL' => '', 'DATABASE_URL' => ''],
                static fn (): bool => true
            );
            $this->fail("Expected weak sslmode to be rejected for APP_ENV='{$envName}'.");
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        try {
            PostgresTlsPolicy::assertValid(
                $this->validProductionConfig(),
                $envName,
                ['DB_URL' => '', 'DATABASE_URL' => ''],
                static fn (): bool => false
            );
            $this->fail("Expected unreadable CA cert to be rejected for APP_ENV='{$envName}'.");
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        try {
            PostgresTlsPolicy::assertValid(
                $this->validProductionConfig(),
                $envName,
                ['DB_URL' => 'postgresql://u:p@db:5432/app?sslmode=disable', 'DATABASE_URL' => ''],
                static fn (): bool => true
            );
            $this->fail("Expected DB_URL override to be rejected for APP_ENV='{$envName}'.");
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        PostgresTlsPolicy::assertValid(
            $this->validProductionConfig(),
            $envName,
            ['DB_URL' => '', 'DATABASE_URL' => ''],
            static fn (): bool => true
        );
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function it_accepts_supported_loopback_hosts_with_weak_tls_in_local_and_testing(): void
    {
        $loopbackHosts = [
            'localhost',
            'LOCALHOST',
            '127.0.0.1',
            '127.0.0.2',
            '127.255.255.254',
            '::1',
            '[::1]',
            '127.0.0.1, localhost, ::1, [::1]',
        ];

        foreach (['local', 'testing'] as $envName) {
            foreach ($loopbackHosts as $host) {
                $this->assertTrue(PostgresTlsPolicy::isLoopbackHostList($host), "Expected '{$host}' to qualify as loopback.");
                PostgresTlsPolicy::assertValid(
                    [
                        'driver' => 'pgsql',
                        'host' => $host,
                        'sslmode' => 'prefer',
                        'sslrootcert' => null,
                    ],
                    $envName,
                    ['DB_URL' => '', 'DATABASE_URL' => ''],
                    static fn (): bool => false
                );
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return array<string, array{0: string}> */
    public static function nonLoopbackHostsProvider(): array
    {
        return [
            'remote_hostname' => ['db.internal.example'],
            'remote_ipv4' => ['10.0.0.15'],
            'remote_public_ipv4' => ['198.51.100.10'],
            'mixed_loopback_and_remote' => ['127.0.0.1,db.internal'],
            'mixed_remote_and_loopback' => ['db.internal,localhost'],
            'empty' => [''],
            'comma_only' => [','],
            'trailing_comma' => ['127.0.0.1,'],
            'leading_comma' => [',127.0.0.1'],
            'unix_socket' => ['/var/run/postgresql'],
            'spoofed_ip_hostname' => ['127.0.0.1.evil.com'],
            'spoofed_localhost_subdomain' => ['localhost.example'],
            'hex_ipv4' => ['0x7f.0.0.1'],
            'shorthand_ipv4' => ['127.1'],
            'leading_zero_octet' => ['127.00.0.1'],
            'out_of_range_octet' => ['127.0.0.256'],
            'ipv4_mapped_ipv6' => ['::ffff:127.0.0.1'],
        ];
    }

    #[Test]
    #[DataProvider('nonLoopbackHostsProvider')]
    public function it_rejects_weak_tls_for_non_loopback_or_malformed_hosts_in_local_and_testing(string $host): void
    {
        $this->assertFalse(PostgresTlsPolicy::isLoopbackHostList($host), "Expected '{$host}' NOT to qualify as loopback.");

        foreach (['local', 'testing'] as $envName) {
            try {
                PostgresTlsPolicy::assertValid(
                    [
                        'driver' => 'pgsql',
                        'host' => $host,
                        'sslmode' => 'prefer',
                        'sslrootcert' => null,
                    ],
                    $envName,
                    ['DB_URL' => '', 'DATABASE_URL' => ''],
                    static fn (): bool => true
                );
                $this->fail("Expected weak TLS on host '{$host}' to be rejected in '{$envName}'.");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function it_accepts_remote_host_with_valid_production_tls_in_local_and_testing(): void
    {
        foreach (['local', 'testing'] as $envName) {
            foreach (['db.internal.example', '10.0.0.15'] as $remoteHost) {
                PostgresTlsPolicy::assertValid(
                    $this->validProductionConfig(['host' => $remoteHost]),
                    $envName,
                    ['DB_URL' => '', 'DATABASE_URL' => ''],
                    static fn (string $path): bool => $path === '/etc/ssl/certs/itfss-internal-ca.crt'
                );
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function it_rejects_weak_tls_on_loopback_in_production_staging_empty_and_unknown_envs(): void
    {
        foreach (['production', 'staging', 'prod', 'unknown', '', '   '] as $envName) {
            foreach (['127.0.0.1', 'localhost', '::1', '[::1]'] as $loopbackHost) {
                try {
                    PostgresTlsPolicy::assertValid(
                        [
                            'driver' => 'pgsql',
                            'host' => $loopbackHost,
                            'sslmode' => 'prefer',
                            'sslrootcert' => null,
                        ],
                        $envName,
                        ['DB_URL' => '', 'DATABASE_URL' => ''],
                        static fn (): bool => true
                    );
                    $this->fail("Expected weak TLS on loopback '{$loopbackHost}' to be rejected in '{$envName}'.");
                } catch (RuntimeException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    #[Test]
    public function it_rejects_url_overrides_on_loopback_in_local_and_testing(): void
    {
        $syntheticUrl = 'postgresql://u:p@remote.db.example:5432/app?sslmode=disable';
        $cases = [
            [['driver' => 'pgsql', 'host' => '127.0.0.1', 'url' => $syntheticUrl, 'sslmode' => 'prefer'], ['DB_URL' => '', 'DATABASE_URL' => '']],
            [['driver' => 'pgsql', 'host' => '127.0.0.1', 'url' => null, 'sslmode' => 'prefer'], ['DB_URL' => $syntheticUrl, 'DATABASE_URL' => '']],
            [['driver' => 'pgsql', 'host' => 'localhost', 'url' => null, 'sslmode' => 'prefer'], ['DB_URL' => '', 'DATABASE_URL' => $syntheticUrl]],
        ];

        foreach (['local', 'testing'] as $envName) {
            foreach ($cases as [$cfg, $env]) {
                try {
                    PostgresTlsPolicy::assertValid($cfg, $envName, $env, static fn (): bool => true);
                    $this->fail("Expected URL override to be rejected in '{$envName}'.");
                } catch (RuntimeException $e) {
                    $this->assertStringNotContainsString('postgresql://', $e->getMessage());
                }
            }
        }
    }

    #[Test]
    public function it_rejects_unix_socket_and_path_like_db_host_values_in_production(): void
    {
        $badHosts = [
            '/var/run/postgresql',
            '/tmp',
            '@abstract-pg-socket',
            'C:\\pgdata\\sock',
            '../relative/socket',
            'db,/var/run/postgresql',
            'db,',
            'db host',
        ];

        foreach ($badHosts as $badHost) {
            try {
                PostgresTlsPolicy::assertValid(
                    $this->validProductionConfig(['host' => $badHost]),
                    'production',
                    [],
                    static fn (string $path): bool => true
                );
                $this->fail("Expected path-like/socket DB_HOST '{$badHost}' to be rejected.");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function it_accepts_dns_ipv4_and_ipv6_hosts_in_production(): void
    {
        $goodHosts = [
            'db',
            'pg.internal.example',
            '127.0.0.1',
            '::1',
            '[::1]',
            '2001:db8::1',
            'db1.internal,db2.internal',
        ];

        foreach ($goodHosts as $goodHost) {
            PostgresTlsPolicy::assertValid(
                $this->validProductionConfig(['host' => $goodHost]),
                'production',
                [],
                static fn (string $path): bool => true
            );
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function it_verifies_live_pdo_driver_identity_and_fails_closed_on_non_pgsql_or_error(): void
    {
        $makePdoStub = static function (string|false $driver, bool $shouldThrow = false): \PDO {
            return new class($driver, $shouldThrow) extends \PDO {
                public function __construct(private string|false $driverValue, private bool $throws)
                {
                }

                public function getAttribute(int $attribute): mixed
                {
                    if ($this->throws) {
                        throw new \PDOException('Simulated attribute failure');
                    }

                    if ($attribute === \PDO::ATTR_DRIVER_NAME) {
                        return $this->driverValue;
                    }

                    return null;
                }
            };
        };

        // Live pgsql PDO + valid production TLS passes.
        PostgresTlsPolicy::assertLivePdoAndPolicy(
            $makePdoStub('pgsql'),
            $this->validProductionConfig(),
            'production',
            [],
            static fn (string $path): bool => true
        );
        $this->addToAssertionCount(1);

        // Live pgsql PDO still requires verify-full in production.
        try {
            PostgresTlsPolicy::assertLivePdoAndPolicy(
                $makePdoStub('pgsql'),
                $this->validProductionConfig(['sslmode' => 'prefer']),
                'production',
                [],
                static fn (string $path): bool => true
            );
            $this->fail('Expected weaker sslmode on live pgsql PDO to fail closed.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        // Non-pgsql live PDO driver must be rejected even when config driver/name says pgsql.
        foreach (['sqlite', 'mysql', ''] as $wrongDriver) {
            try {
                PostgresTlsPolicy::assertLivePdoAndPolicy(
                    $makePdoStub($wrongDriver),
                    $this->validProductionConfig(['driver' => 'pgsql']),
                    'production',
                    [],
                    static fn (string $path): bool => true
                );
                $this->fail("Expected non-pgsql PDO driver '{$wrongDriver}' to fail closed.");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        // Inspection failure must fail closed.
        $this->expectException(RuntimeException::class);
        PostgresTlsPolicy::assertLivePdoAndPolicy(
            $makePdoStub('pgsql', true),
            $this->validProductionConfig(),
            'production',
            [],
            static fn (string $path): bool => true
        );
    }

    #[Test]
    public function it_uses_server_then_env_then_getenv_precedence_and_rejects_url_in_any_source(): void
    {
        $keys = ['ITFSS_TLS_TEST_KEY', 'DB_URL', 'DATABASE_URL'];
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
            $clearAll();
            $_SERVER['ITFSS_TLS_TEST_KEY'] = 'from-server';
            $this->assertSame('from-server', PostgresTlsPolicy::readEnvValue('ITFSS_TLS_TEST_KEY'));

            $clearAll();
            $_ENV['ITFSS_TLS_TEST_KEY'] = 'from-env';
            $this->assertSame('from-env', PostgresTlsPolicy::readEnvValue('ITFSS_TLS_TEST_KEY'));

            $clearAll();
            putenv('ITFSS_TLS_TEST_KEY=from-getenv');
            $this->assertSame('from-getenv', PostgresTlsPolicy::readEnvValue('ITFSS_TLS_TEST_KEY'));

            $clearAll();
            $_SERVER['ITFSS_TLS_TEST_KEY'] = 'server-wins';
            $_ENV['ITFSS_TLS_TEST_KEY'] = 'env-loses';
            putenv('ITFSS_TLS_TEST_KEY=getenv-loses');
            $this->assertSame('server-wins', PostgresTlsPolicy::readEnvValue('ITFSS_TLS_TEST_KEY'));

            $clearAll();
            $_ENV['ITFSS_TLS_TEST_KEY'] = 'env-wins';
            putenv('ITFSS_TLS_TEST_KEY=getenv-loses');
            $this->assertSame('env-wins', PostgresTlsPolicy::readEnvValue('ITFSS_TLS_TEST_KEY'));

            $scheme = 'postgresql';
            $user = 'tls_u';
            $cred = 'tls_p';
            $host = 'db';
            $syntheticUrl = "{$scheme}://{$user}:{$cred}@{$host}:5432/itfss_prod";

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
                        PostgresTlsPolicy::assertValid(
                            $this->validProductionConfig(),
                            'production',
                            null,
                            static fn (string $path): bool => true
                        );
                        $this->fail("Expected {$urlKey} ({$mode}) override to be rejected.");
                    } catch (RuntimeException) {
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
