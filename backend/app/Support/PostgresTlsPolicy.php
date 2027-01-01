<?php

namespace App\Support;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Fail-closed PostgreSQL TLS policy validator.
 *
 * Owner-settled production policy (H-2):
 * - Production PostgreSQL connections MUST use `sslmode=verify-full` and a
 *   non-empty, readable trusted CA certificate path (`DB_SSLROOTCERT`).
 * - Under `verify-full`, libpq enforces both CA chain verification and
 *   certificate hostname/SAN matching against `DB_HOST`.
 * - Unix-socket and path-like `DB_HOST` values (starting with `/` or `@`,
 *   containing `/` or `\`, Windows drive prefixes, whitespace, or any empty
 *   or path-like element in a comma-separated multi-host list) are refused
 *   because libpq does not enforce network TLS over Unix sockets.
 * - `DB_URL` and `DATABASE_URL` overrides are rejected across all environment
 *   sources (`$_SERVER`, `$_ENV`, `getenv()`) in production so query-string
 *   parameters (e.g. `?sslmode=disable`) cannot bypass policy.
 * - Outside production (local development, isolated testing), weaker modes
 *   such as `prefer` remain permitted.
 *
 * Error messages never include passwords, credentials, DSNs, or connection URLs.
 */
final class PostgresTlsPolicy
{
    public const PRODUCTION_REQUIRED_SSLMODE = 'verify-full';

    /**
     * Validate PostgreSQL TLS settings for the active environment.
     *
     * @param  array<string, mixed>  $connectionConfig
     * @param  array<string, mixed>|null  $env
     * @param  callable(string): bool|null  $isReadableFile
     */
    public static function assertValid(
        array $connectionConfig,
        string $appEnv,
        ?array $env = null,
        ?callable $isReadableFile = null
    ): void {
        if (strtolower(trim($appEnv)) !== 'production') {
            return;
        }

        $driver = strtolower(trim((string) ($connectionConfig['driver'] ?? '')));
        if ($driver !== 'pgsql') {
            return;
        }

        $configuredUrl = trim((string) ($connectionConfig['url'] ?? ''));

        if (
            $configuredUrl !== ''
            || self::hasAnyNonEmptyEnvValue('DB_URL', $env)
            || self::hasAnyNonEmptyEnvValue('DATABASE_URL', $env)
        ) {
            throw new RuntimeException(
                'Production PostgreSQL TLS policy rejects DB_URL and DATABASE_URL overrides; configure discrete DB_* variables with DB_SSLMODE=verify-full and DB_SSLROOTCERT.'
            );
        }

        $host = trim((string) ($connectionConfig['host'] ?? ''));
        self::assertTcpNetworkHost($host);

        $sslmode = strtolower(trim((string) ($connectionConfig['sslmode'] ?? '')));
        if ($sslmode !== self::PRODUCTION_REQUIRED_SSLMODE) {
            throw new RuntimeException(
                'Production PostgreSQL connections require DB_SSLMODE=verify-full; weaker or unset TLS modes are refused.'
            );
        }

        $sslrootcert = trim((string) ($connectionConfig['sslrootcert'] ?? ''));
        if ($sslrootcert === '') {
            throw new RuntimeException(
                'Production PostgreSQL TLS requires a non-empty DB_SSLROOTCERT path to a trusted CA certificate.'
            );
        }

        $checkReadable = $isReadableFile ?? static fn (string $path): bool => is_file($path) && is_readable($path);
        if (! $checkReadable($sslrootcert)) {
            throw new RuntimeException(
                'Production PostgreSQL TLS requires DB_SSLROOTCERT to point to an existing, readable CA certificate file.'
            );
        }
    }

    /**
     * Assert that DB_HOST specifies TCP network host(s) (DNS, IPv4, or IPv6)
     * and never a Unix-domain socket directory, abstract socket, or filesystem path.
     *
     * Rules (applied to every element of a comma-separated libpq host list):
     * - Must be non-empty.
     * - Must not start with `/`, `@`, or `\`.
     * - Must not contain `/`, `\`, whitespace, or control characters.
     * - Must not begin with a Windows drive prefix (`^[A-Za-z]:(?!:)`).
     */
    public static function assertTcpNetworkHost(string $host): void
    {
        $trimmed = trim($host);
        if ($trimmed === '') {
            throw new RuntimeException(
                'Production PostgreSQL TLS policy requires a non-empty DB_HOST matching the server certificate DNS/IP SAN.'
            );
        }

        foreach (explode(',', $trimmed) as $segment) {
            $part = trim($segment);
            if ($part === '') {
                throw new RuntimeException(
                    'Production PostgreSQL TLS policy rejects empty host entries in DB_HOST.'
                );
            }

            if (
                str_starts_with($part, '/')
                || str_starts_with($part, '@')
                || str_starts_with($part, '\\')
                || str_contains($part, '/')
                || str_contains($part, '\\')
                || preg_match('/^[A-Za-z]:(?!:)/', $part) === 1
                || preg_match('/[\s\x00-\x1F\x7F]/', $part) === 1
            ) {
                throw new RuntimeException(
                    'Production PostgreSQL TLS policy rejects Unix-socket and path-like DB_HOST values; configure a TCP hostname or IP address.'
                );
            }
        }
    }

    /**
     * Inspect an actual live PDO handle via PDO::ATTR_DRIVER_NAME and fail
     * closed if the driver cannot be read or is not `pgsql`.
     */
    public static function assertPdoDriverIsPgsql(PDO $pdo): void
    {
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable $e) {
            throw new RuntimeException(
                'PostgreSQL TLS policy could not verify live PDO driver identity; refusing fail-closed.',
                0,
                $e
            );
        }

        if (! is_string($driver) || strtolower(trim($driver)) !== 'pgsql') {
            throw new RuntimeException(
                'PostgreSQL TLS policy expected a live pgsql PDO driver; refusing fail-closed.'
            );
        }
    }

    /**
     * Verify both live PDO driver identity (PDO::ATTR_DRIVER_NAME === 'pgsql')
     * and production PostgreSQL TLS policy for an active connection.
     *
     * @param  array<string, mixed>  $connectionConfig
     * @param  array<string, mixed>|null  $env
     * @param  callable(string): bool|null  $isReadableFile
     */
    public static function assertLivePdoAndPolicy(
        PDO $pdo,
        array $connectionConfig,
        string $appEnv,
        ?array $env = null,
        ?callable $isReadableFile = null
    ): void {
        self::assertPdoDriverIsPgsql($pdo);

        $effectiveConfig = $connectionConfig;
        $effectiveConfig['driver'] = 'pgsql';

        self::assertValid($effectiveConfig, $appEnv, $env, $isReadableFile);
    }

    /**
     * Validate the running Laravel application's PostgreSQL TLS configuration.
     *
     * Design note: Called from AppServiceProvider::boot(), which runs during
     * CLI tooling and DB-offline readiness probes (/up). To avoid forcing an
     * eager database connection at boot, this inspects the active default
     * connection's configured driver (not just the connection name 'pgsql')
     * AND, whenever Laravel's db manager already holds an instantiated live
     * PDO for that connection, verifies PDO::ATTR_DRIVER_NAME directly.
     */
    public static function assertFromRuntime(): void
    {
        $appEnv = (string) config('app.env', 'production');
        $defaultConnection = trim((string) config('database.default', ''));

        if ($defaultConnection === '') {
            return;
        }

        $connectionConfig = config("database.connections.{$defaultConnection}", []);
        if (! is_array($connectionConfig)) {
            $connectionConfig = [];
        }

        $configuredDriver = strtolower(trim((string) ($connectionConfig['driver'] ?? '')));

        $livePdo = null;
        if (function_exists('app') && app()->resolved('db')) {
            $db = app('db');
            if (is_object($db) && method_exists($db, 'getConnections')) {
                $openConnections = $db->getConnections();
                if (is_array($openConnections) && isset($openConnections[$defaultConnection])) {
                    $conn = $openConnections[$defaultConnection];
                    if (is_object($conn) && method_exists($conn, 'getRawPdo')) {
                        $raw = $conn->getRawPdo();
                        if ($raw instanceof PDO) {
                            $livePdo = $raw;
                        }
                    }
                }
            }
        }

        if ($livePdo instanceof PDO) {
            if ($configuredDriver === 'pgsql') {
                self::assertLivePdoAndPolicy($livePdo, $connectionConfig, $appEnv);

                return;
            }

            try {
                $liveDriver = $livePdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            } catch (Throwable $e) {
                if (strtolower(trim($appEnv)) === 'production') {
                    throw new RuntimeException(
                        'PostgreSQL TLS policy could not inspect live PDO driver at runtime; refusing fail-closed.',
                        0,
                        $e
                    );
                }

                return;
            }

            if (is_string($liveDriver) && strtolower(trim($liveDriver)) === 'pgsql') {
                self::assertLivePdoAndPolicy($livePdo, $connectionConfig, $appEnv);
            }

            return;
        }

        if ($configuredDriver !== 'pgsql') {
            return;
        }

        self::assertValid($connectionConfig, $appEnv);
    }

    /**
     * Read an environment variable using Laravel's Illuminate\Support\Env
     * precedence order: $_SERVER, $_ENV, then getenv().
     *
     * @param  array<string, mixed>|null  $env
     */
    public static function readEnvValue(string $key, ?array $env = null): ?string
    {
        if ($env !== null) {
            if (! array_key_exists($key, $env) || $env[$key] === null) {
                return null;
            }

            return (string) $env[$key];
        }

        foreach ([$_SERVER, $_ENV] as $bag) {
            if (array_key_exists($key, $bag) && $bag[$key] !== null && (string) $bag[$key] !== '') {
                return (string) $bag[$key];
            }
        }

        $value = getenv($key);

        if ($value !== false && $value !== '') {
            return (string) $value;
        }

        return null;
    }

    /**
     * Return true if ANY environment source ($_SERVER, $_ENV, or getenv())
     * holds a non-empty value for the given key, so an empty higher-priority
     * value cannot hide a lower-priority URL override.
     *
     * @param  array<string, mixed>|null  $env
     */
    public static function hasAnyNonEmptyEnvValue(string $key, ?array $env = null): bool
    {
        if ($env !== null) {
            return array_key_exists($key, $env)
                && $env[$key] !== null
                && trim((string) $env[$key]) !== '';
        }

        foreach ([$_SERVER, $_ENV] as $bag) {
            if (array_key_exists($key, $bag) && $bag[$key] !== null && trim((string) $bag[$key]) !== '') {
                return true;
            }
        }

        $value = getenv($key);

        return $value !== false && trim((string) $value) !== '';
    }
}
