<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * DB-free, container-free regression tests for `docker/backend/entrypoint.sh` (F-2).
 *
 * Invokes the POSIX `sh` entrypoint directly with a controlled environment and
 * a harmless `true` stub for `exec "$@"`, verifying alignment with Laravel's
 * `Illuminate\Support\Env` APP_DEBUG parsing and `PostgresTlsPolicy`.
 */
class DockerBackendEntrypointTest extends TestCase
{
    private string $entrypointPath;

    private string $shBinary;

    private string $tempCaFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entrypointPath = realpath(__DIR__.'/../../../docker/backend/entrypoint.sh')
            ?: (__DIR__.'/../../../docker/backend/entrypoint.sh');
        $this->assertFileExists($this->entrypointPath);

        $this->shBinary = $this->resolveShBinary();

        $tmp = tempnam(sys_get_temp_dir(), 'itfss-ca-');
        $this->assertNotFalse($tmp, 'Failed to create temporary CA file.');
        file_put_contents($tmp, "-----BEGIN CERTIFICATE-----\nTEST\n-----END CERTIFICATE-----\n");
        $this->tempCaFile = $tmp;
    }

    protected function tearDown(): void
    {
        if (isset($this->tempCaFile) && is_file($this->tempCaFile)) {
            @unlink($this->tempCaFile);
        }

        parent::tearDown();
    }

    private function resolveShBinary(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            foreach ([
                'C:\\Program Files\\Git\\bin\\sh.exe',
                'C:\\Program Files\\Git\\usr\\bin\\sh.exe',
            ] as $candidate) {
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        return '/bin/sh';
    }

    /**
     * @param  array<string, string|null>  $overrides  Pass null to explicitly unset a key.
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runEntrypoint(array $overrides = [], ?string $cwd = null): array
    {
        $env = [
            'PATH' => PHP_OS_FAMILY === 'Windows'
                ? 'C:\\Program Files\\Git\\usr\\bin;C:\\Program Files\\Git\\bin;'.(getenv('SystemRoot') ?: 'C:\\Windows').'\\System32'
                : '/usr/local/bin:/usr/bin:/bin',
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_KEY' => 'base64:synthetic-unit-test-app-key-placeholder-0000',
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => 'db.internal.example',
            'DB_DATABASE' => 'itfss_test',
            'DB_USERNAME' => 'itfss_app',
            'DB_PASSWORD' => 'synthetic-unit-test-only',
            'DB_SSLMODE' => 'verify-full',
            'DB_SSLROOTCERT' => $this->tempCaFile,
            'AI_ENGINE_URL' => 'http://127.0.0.1:8001',
            'AI_ENGINE_AUTH_TOKEN' => 'synthetic-unit-test-token',
        ];

        foreach ($overrides as $key => $value) {
            if ($value === null) {
                unset($env[$key]);
            } else {
                $env[$key] = $value;
            }
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $cmd = [$this->shBinary, $this->entrypointPath, 'sh', '-c', 'printf ENTRYPOINT_OK'];
        $proc = proc_open($cmd, $descriptors, $pipes, $cwd ?? dirname($this->entrypointPath), $env);
        $this->assertIsResource($proc, 'Failed to launch sh for entrypoint test.');

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($proc);

        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    /** @return array<string, array{0: string|null}> */
    public static function laravelFalseDebugValuesProvider(): array
    {
        return [
            'unset' => [null],
            'empty' => [''],
            'false_lower' => ['false'],
            'false_upper' => ['FALSE'],
            'false_mixed' => ['False'],
            'paren_false' => ['(false)'],
            'paren_false_upper' => ['(FALSE)'],
            'zero' => ['0'],
            'empty_keyword' => ['empty'],
            'paren_empty' => ['(empty)'],
            'null_keyword' => ['null'],
            'paren_null' => ['(null)'],
            'double_quoted_empty' => ['""'],
            'single_quoted_empty' => ["''"],
            'double_quoted_zero' => ['"0"'],
            'single_quoted_zero' => ["'0'"],
        ];
    }

    #[Test]
    #[DataProvider('laravelFalseDebugValuesProvider')]
    public function it_accepts_canonical_laravel_false_app_debug_values_in_production(?string $debugVal): void
    {
        $res = $this->runEntrypoint(['APP_ENV' => 'production', 'APP_DEBUG' => $debugVal]);
        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame('ENTRYPOINT_OK', $res['stdout']);
    }

    /** @return array<string, array{0: string}> */
    public static function truthyOrAmbiguousDebugValuesProvider(): array
    {
        return [
            'true_lower' => ['true'],
            'true_upper' => ['TRUE'],
            'paren_true' => ['(true)'],
            'one' => ['1'],
            'yes' => ['yes'],
            'no' => ['no'],
            'on' => ['on'],
            'off' => ['off'],
            'arbitrary' => ['debug'],
            'whitespace_only' => ['   '],
            'whitespace_padded_false' => [' false '],
            'double_quoted_false' => ['"false"'],
            'single_quoted_false' => ["'false'"],
            'double_zero' => ['00'],
        ];
    }

    #[Test]
    #[DataProvider('truthyOrAmbiguousDebugValuesProvider')]
    public function it_rejects_truthy_or_ambiguous_app_debug_outside_local_and_testing(string $debugVal): void
    {
        foreach (['production', 'staging', '', 'unknown'] as $envName) {
            $res = $this->runEntrypoint([
                'APP_ENV' => $envName,
                'APP_DEBUG' => $debugVal,
            ]);
            $this->assertSame(2, $res['exitCode'], "Expected APP_DEBUG='{$debugVal}' to fail in APP_ENV='{$envName}'.");
            $this->assertStringContainsString('APP_DEBUG', $res['stderr']);
        }
    }

    #[Test]
    public function it_allows_app_debug_true_in_explicit_local_and_testing(): void
    {
        foreach (['local', 'testing'] as $envName) {
            $res = $this->runEntrypoint([
                'APP_ENV' => $envName,
                'APP_DEBUG' => 'true',
                'DB_HOST' => '127.0.0.1',
                'DB_SSLMODE' => 'prefer',
                'DB_SSLROOTCERT' => null,
            ]);
            $this->assertSame(0, $res['exitCode'], $res['stderr']);
            $this->assertSame('ENTRYPOINT_OK', $res['stdout']);
        }
    }

    #[Test]
    public function it_enforces_the_postgresql_tls_acceptance_matrix(): void
    {
        // 1. production + loopback + prefer -> reject
        $res = $this->runEntrypoint([
            'APP_ENV' => 'production',
            'DB_HOST' => '127.0.0.1',
            'DB_SSLMODE' => 'prefer',
            'DB_SSLROOTCERT' => null,
        ]);
        $this->assertSame(2, $res['exitCode']);

        // 2. production + remote + verify-full + readable CA -> accept
        $res = $this->runEntrypoint([
            'APP_ENV' => 'production',
            'DB_HOST' => 'db.internal.example',
            'DB_SSLMODE' => 'verify-full',
            'DB_SSLROOTCERT' => $this->tempCaFile,
        ]);
        $this->assertSame(0, $res['exitCode'], $res['stderr']);

        // 3 & 4. local / testing + loopback + prefer, no CA -> accept
        foreach (['local', 'testing'] as $envName) {
            foreach (['127.0.0.1', 'localhost', '::1', '[::1]', '127.0.0.1,localhost'] as $host) {
                $res = $this->runEntrypoint([
                    'APP_ENV' => $envName,
                    'DB_HOST' => $host,
                    'DB_SSLMODE' => 'prefer',
                    'DB_SSLROOTCERT' => null,
                ]);
                $this->assertSame(0, $res['exitCode'], "Expected {$envName} + {$host} + prefer to succeed: {$res['stderr']}");
            }
        }

        // 5. local + remote DNS/IP + prefer, no CA -> reject
        foreach (['db.internal.example', '10.0.0.15'] as $remoteHost) {
            $res = $this->runEntrypoint([
                'APP_ENV' => 'local',
                'DB_HOST' => $remoteHost,
                'DB_SSLMODE' => 'prefer',
                'DB_SSLROOTCERT' => null,
            ]);
            $this->assertSame(2, $res['exitCode'], "Expected local + {$remoteHost} + prefer to fail.");
        }

        // 6. testing + remote DNS/IP + verify-full + readable CA -> accept
        $res = $this->runEntrypoint([
            'APP_ENV' => 'testing',
            'DB_HOST' => 'db.internal.example',
            'DB_SSLMODE' => 'verify-full',
            'DB_SSLROOTCERT' => $this->tempCaFile,
        ]);
        $this->assertSame(0, $res['exitCode'], $res['stderr']);

        // 7. staging / unknown / empty + loopback + prefer -> reject
        foreach (['staging', 'unknown', ''] as $badEnv) {
            $res = $this->runEntrypoint([
                'APP_ENV' => $badEnv,
                'DB_HOST' => '127.0.0.1',
                'DB_SSLMODE' => 'prefer',
                'DB_SSLROOTCERT' => null,
            ]);
            $this->assertSame(2, $res['exitCode'], "Expected APP_ENV='{$badEnv}' + loopback + prefer to fail.");
        }

        // 8. local + mixed loopback,remote list + prefer -> reject
        $res = $this->runEntrypoint([
            'APP_ENV' => 'local',
            'DB_HOST' => '127.0.0.1,db.internal.example',
            'DB_SSLMODE' => 'prefer',
            'DB_SSLROOTCERT' => null,
        ]);
        $this->assertSame(2, $res['exitCode']);

        // 9. local + loopback + non-empty DB_URL or DATABASE_URL -> reject
        foreach (['DB_URL', 'DATABASE_URL'] as $urlVar) {
            $res = $this->runEntrypoint([
                'APP_ENV' => 'local',
                'DB_HOST' => '127.0.0.1',
                'DB_SSLMODE' => 'prefer',
                'DB_SSLROOTCERT' => null,
                $urlVar => 'postgresql://u:p@remote.db.example:5432/app?sslmode=disable',
            ]);
            $this->assertSame(2, $res['exitCode'], "Expected {$urlVar} override in local loopback to fail.");
        }
    }

    #[Test]
    public function it_preserves_required_variable_and_unrelated_entrypoint_guards(): void
    {
        // Missing required variable fails closed.
        $res = $this->runEntrypoint(['APP_KEY' => '']);
        $this->assertSame(2, $res['exitCode']);
        $this->assertStringContainsString('APP_KEY', $res['stderr']);

        // Literal wildcard and catch-all TRUSTED_PROXIES fail closed.
        foreach (['*', '0.0.0.0/0'] as $badProxy) {
            $res = $this->runEntrypoint(['TRUSTED_PROXIES' => $badProxy]);
            $this->assertSame(2, $res['exitCode'], "Expected TRUSTED_PROXIES='{$badProxy}' to fail closed.");
            $this->assertStringNotContainsString('ENTRYPOINT_OK', $res['stdout']);
            $this->assertStringContainsString('TRUSTED_PROXIES', $res['stderr']);
        }

        // Unreadable AI_ENGINE_CA_BUNDLE fails closed.
        $res = $this->runEntrypoint(['AI_ENGINE_CA_BUNDLE' => '/nonexistent/path/ca.pem']);
        $this->assertSame(2, $res['exitCode']);
        $this->assertStringContainsString('AI_ENGINE_CA_BUNDLE', $res['stderr']);

        // Non-pgsql DB_CONNECTION skips PostgreSQL TLS checks.
        $res = $this->runEntrypoint([
            'DB_CONNECTION' => 'sqlite',
            'DB_SSLMODE' => null,
            'DB_SSLROOTCERT' => null,
        ]);
        $this->assertSame(0, $res['exitCode'], $res['stderr']);
    }

    /** @param callable(string): void $fn */
    private function withGlobbingTempDir(callable $fn): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'itfss-glob-test-'.bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir, 0700, true), 'Failed to create temporary globbing test directory.');
        $file = $dir.DIRECTORY_SEPARATOR.'a.txt';
        $this->assertNotFalse(file_put_contents($file, 'glob-fixture'));

        try {
            $fn($dir);
        } finally {
            if (is_file($file)) {
                @unlink($file);
            }
            if (is_dir($dir)) {
                @rmdir($dir);
            }
        }
    }

    #[Test]
    public function it_rejects_wildcard_and_catch_all_trusted_proxies_even_with_matching_files_in_cwd(): void
    {
        $this->withGlobbingTempDir(function (string $dir): void {
            foreach (['*', '**', '0.0.0.0/0', '::/0', 'REMOTE_ADDR', '10.0.0.1,*'] as $badProxy) {
                $res = $this->runEntrypoint(['TRUSTED_PROXIES' => $badProxy], $dir);
                $this->assertSame(
                    2,
                    $res['exitCode'],
                    "Expected TRUSTED_PROXIES='{$badProxy}' to be rejected even with files in cwd."
                );
                $this->assertStringNotContainsString('ENTRYPOINT_OK', $res['stdout']);
                $this->assertStringContainsString('TRUSTED_PROXIES', $res['stderr']);
                $this->assertStringNotContainsString('a.txt', $res['stderr']);
            }
        });
    }

    #[Test]
    public function it_accepts_explicit_trusted_proxies_and_comma_db_host_from_globbing_cwd(): void
    {
        $this->withGlobbingTempDir(function (string $dir): void {
            // Valid explicit IP and CIDR proxy list succeeds.
            $res = $this->runEntrypoint(['TRUSTED_PROXIES' => '10.0.0.1,192.168.0.0/16'], $dir);
            $this->assertSame(0, $res['exitCode'], $res['stderr']);
            $this->assertSame('ENTRYPOINT_OK', $res['stdout']);

            // Comma-separated loopback DB_HOST succeeds in local with relaxed TLS.
            $res = $this->runEntrypoint([
                'APP_ENV' => 'local',
                'DB_HOST' => '127.0.0.1,localhost',
                'DB_SSLMODE' => 'prefer',
                'DB_SSLROOTCERT' => null,
            ], $dir);
            $this->assertSame(0, $res['exitCode'], $res['stderr']);
            $this->assertSame('ENTRYPOINT_OK', $res['stdout']);

            // Mixed loopback + remote DB_HOST fails closed in local with relaxed TLS.
            $res = $this->runEntrypoint([
                'APP_ENV' => 'local',
                'DB_HOST' => '127.0.0.1,db.internal.example',
                'DB_SSLMODE' => 'prefer',
                'DB_SSLROOTCERT' => null,
            ], $dir);
            $this->assertSame(2, $res['exitCode']);
            $this->assertStringNotContainsString('ENTRYPOINT_OK', $res['stdout']);
        });
    }
}
