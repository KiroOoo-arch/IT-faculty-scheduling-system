<?php

namespace App\Support;

use App\Exceptions\DemoDatabaseTargetException;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Fail-closed database target guard for Track A instructor-demo execution.
 *
 * Enforces explicit target database, host, port, and non-superuser runtime role
 * selection before any demo bootstrap write or Track A demo API request can
 * touch PostgreSQL. Refuses default, development, preserved-reference, and
 * forbidden test database names before opening any connection, and verifies
 * live `current_database()`, `current_user`, `pg_roles.rolsuper`,
 * `host(inet_server_addr())`, and `inet_server_port()` afterward.
 *
 * Error messages never include passwords, credentials, DSNs, or connection
 * strings.
 */
final class DemoDatabaseTargetGuard
{
    public const EXPECTED_DRIVER = 'pgsql';

    /**
     * Databases that Track A demo commands and demo API mode must never target.
     *
     * Includes the default development database (`scheduling_system`),
     * forbidden disposable/integration test databases, the preserved
     * MFA-enabled reference demo database (`itfss_demo_20261228`), the
     * migration rehearsal database, and generic default PostgreSQL/Laravel
     * database names.
     *
     * @var list<string>
     */
    public const FORBIDDEN_DATABASES = [
        'scheduling_system',
        'scheduling_system_test_disposable_20261019',
        'scheduling_system_test_disposable_20261017',
        'scheduling_system_test_disposable_20261018',
        'it_faculty_sched_integ05_test',
        'its_migration_rehearsal_20261014',
        'itfss_demo_20261228',
        'laravel',
        'postgres',
        'template0',
        'template1',
    ];

    /**
     * Built-in/administrative role names refused as demo runtime users.
     *
     * @var list<string>
     */
    public const FORBIDDEN_ROLES = [
        'postgres',
        'root',
        'supabase_admin',
        'rdsadmin',
    ];

    /** Read-only PostgreSQL identity, server address/port, and superuser check. */
    public const LIVE_IDENTITY_SQL = 'SELECT current_database() AS db, current_user AS usr, '
        .'(SELECT rolsuper FROM pg_roles WHERE rolname = current_user) AS is_superuser, '
        .'host(inet_server_addr()) AS server_addr, inet_server_port() AS server_port';

    private const TRUE_VALUES = ['1', 'true', 'yes', 'on'];

    /**
     * Whether Track A strict demo database guard mode is enabled.
     *
     * @param  array<string, mixed>|null  $env
     */
    public static function isDemoModeEnabled(?array $env = null): bool
    {
        $raw = self::readEnvValue('ITFSS_DEMO_MODE', $env);

        if ($raw === null) {
            return false;
        }

        return in_array(strtolower(trim($raw)), self::TRUE_VALUES, true);
    }

    /**
     * Validate static configuration and live PostgreSQL server identity.
     *
     * All name, host, port, role, cache, and URL-override checks execute BEFORE
     * the live probe callable is invoked, so a forbidden or mismatched target
     * never triggers a database connection attempt.
     *
     * @param  array{
     *   expected_db: ?string,
     *   expected_user?: ?string,
     *   expected_host: ?string,
     *   expected_port: mixed,
     *   default_connection: ?string,
     *   configured_db: ?string,
     *   configured_user: ?string,
     *   configured_host: ?string,
     *   configured_port: mixed,
     *   configured_url?: ?string,
     *   config_cached: bool,
     *   env?: array<string, mixed>|null,
     *   require_expected_user?: bool,
     * }  $context
     * @param  callable(): array{db: ?string, usr: ?string, is_superuser: mixed, server_addr?: mixed, server_port?: mixed}|null  $liveIdentityProbe
     * @return array{database: string, user: string, is_superuser: bool, server_addr: string, server_port: int}
     */
    public static function verify(array $context, ?callable $liveIdentityProbe = null, ?callable $dnsResolver = null): array
    {
        if (($context['config_cached'] ?? false) === true) {
            throw new DemoDatabaseTargetException(
                'Laravel configuration is cached; run php artisan config:clear so demo DB safety checks evaluate live environment settings.'
            );
        }

        $env = $context['env'] ?? null;

        // Reject any DB_URL / DATABASE_URL override in config or environment so
        // discrete DB_HOST / DB_PORT / DB_DATABASE / DB_USERNAME settings cannot
        // be silently hijacked.
        $configuredUrl = trim((string) ($context['configured_url'] ?? ''));
        if ($configuredUrl !== '' || self::hasAnyNonEmptyEnvValue('DB_URL', $env) || self::hasAnyNonEmptyEnvValue('DATABASE_URL', $env)) {
            throw new DemoDatabaseTargetException(
                'DB_URL and DATABASE_URL overrides must be unset or empty in Track A demo mode.'
            );
        }

        $driver = strtolower(trim((string) ($context['default_connection'] ?? '')));
        if ($driver !== self::EXPECTED_DRIVER) {
            throw new DemoDatabaseTargetException(
                'Track A demo database target requires DB_CONNECTION=pgsql.'
            );
        }

        $expectedDb = trim((string) ($context['expected_db'] ?? ''));
        if ($expectedDb === '') {
            throw new DemoDatabaseTargetException(
                'An explicit expected demo database name is required before connecting.'
            );
        }

        self::assertDatabaseNameAllowed($expectedDb, 'Expected demo database');

        $configuredDb = trim((string) ($context['configured_db'] ?? ''));
        if ($configuredDb === '') {
            throw new DemoDatabaseTargetException(
                'DB_DATABASE must be explicitly configured and non-empty.'
            );
        }

        self::assertDatabaseNameAllowed($configuredDb, 'Configured DB_DATABASE');

        if ($configuredDb !== $expectedDb) {
            throw new DemoDatabaseTargetException(
                'Configured DB_DATABASE does not match the explicitly expected demo database.'
            );
        }

        $expectedHost = self::normalizeHost($context['expected_host'] ?? null);
        if ($expectedHost === null) {
            throw new DemoDatabaseTargetException(
                'An explicit expected demo PostgreSQL host (ITFSS_DEMO_EXPECTED_HOST) is required before connecting.'
            );
        }

        $configuredHost = self::normalizeHost($context['configured_host'] ?? null);
        if ($configuredHost === null) {
            throw new DemoDatabaseTargetException(
                'DB_HOST must be explicitly configured and non-empty.'
            );
        }

        if (! self::hostsMatchConfigured($expectedHost, $configuredHost)) {
            throw new DemoDatabaseTargetException(
                'Configured DB_HOST does not match the explicitly expected demo PostgreSQL host.'
            );
        }

        $expectedPort = self::parsePort($context['expected_port'] ?? null);
        if ($expectedPort === null) {
            throw new DemoDatabaseTargetException(
                'An explicit valid expected demo PostgreSQL port (ITFSS_DEMO_EXPECTED_PORT, 1-65535) is required before connecting.'
            );
        }

        $configuredPort = self::parsePort($context['configured_port'] ?? null);
        if ($configuredPort === null) {
            throw new DemoDatabaseTargetException(
                'DB_PORT must be explicitly configured as a valid TCP port (1-65535).'
            );
        }

        if ($configuredPort !== $expectedPort) {
            throw new DemoDatabaseTargetException(
                'Configured DB_PORT does not match the explicitly expected demo PostgreSQL port.'
            );
        }

        $configuredUser = trim((string) ($context['configured_user'] ?? ''));
        if ($configuredUser === '') {
            throw new DemoDatabaseTargetException(
                'DB_USERNAME must be explicitly configured with a dedicated non-superuser runtime role.'
            );
        }

        self::assertRoleNameAllowed($configuredUser, 'Configured DB_USERNAME');

        $requireExpectedUser = (bool) ($context['require_expected_user'] ?? false);
        $expectedUser = trim((string) ($context['expected_user'] ?? ''));

        if ($requireExpectedUser && $expectedUser === '') {
            throw new DemoDatabaseTargetException(
                'An explicit expected demo runtime role (ITFSS_DEMO_EXPECTED_USER) is required in demo mode.'
            );
        }

        if ($expectedUser !== '') {
            self::assertRoleNameAllowed($expectedUser, 'Expected demo runtime role');

            if ($configuredUser !== $expectedUser) {
                throw new DemoDatabaseTargetException(
                    'Configured DB_USERNAME does not match the explicitly expected demo runtime role.'
                );
            }
        }

        $targetUser = $expectedUser !== '' ? $expectedUser : $configuredUser;

        // Live server identity probe executes ONLY after every static check passes.
        $probe = $liveIdentityProbe ?? static fn (): array => self::queryLiveIdentity();
        $live = $probe();

        $liveDb = trim((string) ($live['db'] ?? ''));
        $liveUser = trim((string) ($live['usr'] ?? ''));
        $isSuperuser = self::normalizeBool($live['is_superuser'] ?? null);

        if ($liveDb === '' || $liveDb !== $expectedDb) {
            throw new DemoDatabaseTargetException(
                'Live PostgreSQL current_database() does not match the expected demo database.'
            );
        }

        self::assertDatabaseNameAllowed($liveDb, 'Live PostgreSQL database');

        if ($liveUser === '' || $liveUser !== $targetUser) {
            throw new DemoDatabaseTargetException(
                'Live PostgreSQL current_user does not match the expected demo runtime role.'
            );
        }

        self::assertRoleNameAllowed($liveUser, 'Live PostgreSQL runtime role');

        if ($isSuperuser !== false) {
            throw new DemoDatabaseTargetException(
                'Live PostgreSQL runtime role must be a verified non-superuser role.'
            );
        }

        $liveEndpoint = self::verifyLiveHostAndPort(
            $expectedHost,
            $expectedPort,
            $live['server_addr'] ?? null,
            $live['server_port'] ?? null,
            $dnsResolver
        );

        return [
            'database' => $liveDb,
            'user' => $liveUser,
            'is_superuser' => false,
            'server_addr' => $liveEndpoint['server_addr'],
            'server_port' => $liveEndpoint['server_port'],
        ];
    }

    /**
     * Build the verification context from the running Laravel application.
     *
     * @return array{
     *   expected_db: ?string,
     *   expected_user: ?string,
     *   expected_host: ?string,
     *   expected_port: ?string,
     *   default_connection: ?string,
     *   configured_db: ?string,
     *   configured_user: ?string,
     *   configured_host: ?string,
     *   configured_port: ?string,
     *   configured_url: ?string,
     *   config_cached: bool,
     *   require_expected_user: bool,
     * }
     */
    public static function contextFromRuntime(
        ?string $expectedDbOverride = null,
        ?string $expectedUserOverride = null,
        bool $requireExpectedUser = true,
        ?string $expectedHostOverride = null,
        ?string $expectedPortOverride = null
    ): array {
        $expectedDb = $expectedDbOverride !== null
            ? $expectedDbOverride
            : self::readEnvValue('ITFSS_DEMO_EXPECTED_DB');

        $expectedUser = $expectedUserOverride !== null
            ? $expectedUserOverride
            : self::readEnvValue('ITFSS_DEMO_EXPECTED_USER');

        $expectedHost = $expectedHostOverride !== null
            ? $expectedHostOverride
            : self::readEnvValue('ITFSS_DEMO_EXPECTED_HOST');

        $expectedPort = $expectedPortOverride !== null
            ? $expectedPortOverride
            : self::readEnvValue('ITFSS_DEMO_EXPECTED_PORT');

        return [
            'expected_db' => $expectedDb,
            'expected_user' => $expectedUser,
            'expected_host' => $expectedHost,
            'expected_port' => $expectedPort,
            'default_connection' => (string) config('database.default', ''),
            'configured_db' => (string) config('database.connections.pgsql.database', ''),
            'configured_user' => (string) config('database.connections.pgsql.username', ''),
            'configured_host' => (string) config('database.connections.pgsql.host', ''),
            'configured_port' => (string) config('database.connections.pgsql.port', ''),
            'configured_url' => (string) config('database.connections.pgsql.url', ''),
            'config_cached' => app()->configurationIsCached(),
            'require_expected_user' => $requireExpectedUser,
        ];
    }

    /**
     * Read-only live PostgreSQL server identity probe.
     *
     * Uses `host(inet_server_addr())` and `inet_server_port()` (PostgreSQL
     * returns NULL for both on Unix-domain socket connections, which this guard
     * treats as unverifiable and refuses fail-closed).
     *
     * @return array{db: ?string, usr: ?string, is_superuser: mixed, server_addr: ?string, server_port: ?int}
     */
    public static function queryLiveIdentity(): array
    {
        try {
            $pdo = DB::connection(self::EXPECTED_DRIVER)->getPdo();
            $statement = $pdo->query(self::LIVE_IDENTITY_SQL);
            $row = $statement !== false ? $statement->fetch(PDO::FETCH_ASSOC) : false;
        } catch (\Throwable) {
            throw new DemoDatabaseTargetException(
                'Unable to verify live PostgreSQL database target identity.'
            );
        }

        if (! is_array($row)) {
            throw new DemoDatabaseTargetException(
                'Live PostgreSQL identity probe returned no result.'
            );
        }

        $rawAddr = $row['server_addr'] ?? null;
        $serverAddr = is_string($rawAddr) && trim($rawAddr) !== '' ? trim($rawAddr) : null;
        $serverPort = self::parsePort($row['server_port'] ?? null);

        return [
            'db' => isset($row['db']) ? (string) $row['db'] : null,
            'usr' => isset($row['usr']) ? (string) $row['usr'] : null,
            'is_superuser' => $row['is_superuser'] ?? null,
            'server_addr' => $serverAddr,
            'server_port' => $serverPort,
        ];
    }

    /**
     * Verify live PostgreSQL `host(inet_server_addr())` and `inet_server_port()`
     * against the expected host and port. Fails closed on NULL/empty/unverifiable
     * values (including Unix-domain socket connections).
     *
     * Loopback policy:
     * - If `$expectedHost` is an IP literal (e.g. `127.0.0.1` or `::1`),
     *   `$liveServerAddr` must match that exact normalized IP (`inet_pton`).
     * - If `$expectedHost` is `localhost`, `$liveServerAddr` must be a
     *   loopback IP (`127.0.0.1` or `::1`).
     * - If `$expectedHost` is a non-loopback DNS hostname, `$liveServerAddr`
     *   must be a non-empty valid IP address.
     *
     * @return array{server_addr: string, server_port: int}
     */
    public static function verifyLiveHostAndPort(
        string $expectedHost,
        int $expectedPort,
        mixed $liveServerAddr,
        mixed $liveServerPort,
        ?callable $dnsResolver = null
    ): array {
        $normalizedExpectedHost = self::normalizeHost($expectedHost);
        if ($normalizedExpectedHost === null || $expectedPort < 1 || $expectedPort > 65535) {
            throw new DemoDatabaseTargetException(
                'Expected PostgreSQL host and port must be valid before verifying live identity.'
            );
        }

        if (! is_string($liveServerAddr) || trim($liveServerAddr) === '') {
            throw new DemoDatabaseTargetException(
                'Live PostgreSQL server address (inet_server_addr()) is unavailable or NULL (Unix-socket connections are refused).'
            );
        }

        $liveAddr = trim($liveServerAddr);
        $slashPos = strpos($liveAddr, '/');
        if ($slashPos !== false) {
            $liveAddr = substr($liveAddr, 0, $slashPos);
        }

        if (filter_var($liveAddr, FILTER_VALIDATE_IP) === false) {
            throw new DemoDatabaseTargetException(
                'Live PostgreSQL server address (inet_server_addr()) is not a valid IP address.'
            );
        }

        $livePacked = @inet_pton($liveAddr);
        if ($livePacked === false) {
            throw new DemoDatabaseTargetException(
                'Live PostgreSQL server address could not be normalized.'
            );
        }

        if ($normalizedExpectedHost === 'localhost') {
            $loopbackV4 = inet_pton('127.0.0.1');
            $loopbackV6 = inet_pton('::1');
            if ($livePacked !== $loopbackV4 && $livePacked !== $loopbackV6) {
                throw new DemoDatabaseTargetException(
                    'Live PostgreSQL inet_server_addr() does not match expected loopback host.'
                );
            }
        } elseif (filter_var($normalizedExpectedHost, FILTER_VALIDATE_IP) !== false) {
            $expectedPacked = @inet_pton($normalizedExpectedHost);
            if ($expectedPacked === false || $livePacked !== $expectedPacked) {
                throw new DemoDatabaseTargetException(
                    'Live PostgreSQL inet_server_addr() does not match the expected PostgreSQL host.'
                );
            }
        } else {
            $resolvedPacked = self::resolveHostAddresses($normalizedExpectedHost, $dnsResolver);
            if ($resolvedPacked === []) {
                throw new DemoDatabaseTargetException(
                    'Live PostgreSQL expected host could not be resolved to any valid IP address.'
                );
            }
            if (! in_array($livePacked, $resolvedPacked, true)) {
                throw new DemoDatabaseTargetException(
                    'Live PostgreSQL inet_server_addr() does not match any resolved IP address for the expected PostgreSQL host.'
                );
            }
        }

        $livePort = self::parsePort($liveServerPort);
        if ($livePort === null) {
            throw new DemoDatabaseTargetException(
                'Live PostgreSQL server port (inet_server_port()) is unavailable or NULL.'
            );
        }

        if ($livePort !== $expectedPort) {
            throw new DemoDatabaseTargetException(
                'Live PostgreSQL inet_server_port() does not match the expected PostgreSQL port.'
            );
        }

        return [
            'server_addr' => $liveAddr,
            'server_port' => $livePort,
        ];
    }

    public static function parsePort(mixed $value): ?int
    {
        if (is_int($value)) {
            return ($value >= 1 && $value <= 65535) ? $value : null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || ! ctype_digit($trimmed)) {
                return null;
            }

            $port = (int) $trimmed;

            return ($port >= 1 && $port <= 65535) ? $port : null;
        }

        return null;
    }

    public static function normalizeHost(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = strtolower(trim($value));
        if ($trimmed === '') {
            return null;
        }

        // Strip optional IPv6 brackets such as [::1].
        if (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']') && strlen($trimmed) > 2) {
            $trimmed = substr($trimmed, 1, -1);
        }

        return $trimmed === '' ? null : $trimmed;
    }

    private static function hostsMatchConfigured(string $expectedHost, string $configuredHost): bool
    {
        if ($expectedHost === $configuredHost) {
            return true;
        }

        if (
            filter_var($expectedHost, FILTER_VALIDATE_IP) !== false
            && filter_var($configuredHost, FILTER_VALIDATE_IP) !== false
        ) {
            $a = @inet_pton($expectedHost);
            $b = @inet_pton($configuredHost);

            return $a !== false && $b !== false && $a === $b;
        }

        return false;
    }

    public static function isForbiddenDatabase(string $database): bool
    {
        return in_array(strtolower(trim($database)), self::FORBIDDEN_DATABASES, true);
    }

    public static function isForbiddenRole(string $role): bool
    {
        return in_array(strtolower(trim($role)), self::FORBIDDEN_ROLES, true);
    }

    private static function assertDatabaseNameAllowed(string $database, string $label): void
    {
        if (self::isForbiddenDatabase($database)) {
            throw new DemoDatabaseTargetException(
                "{$label} uses a forbidden or reserved database target and is refused."
            );
        }
    }

    private static function assertRoleNameAllowed(string $role, string $label): void
    {
        if (self::isForbiddenRole($role)) {
            throw new DemoDatabaseTargetException(
                "{$label} uses a disallowed administrative/superuser role name and is refused."
            );
        }
    }

    /**
     * @param  array<string, mixed>|null  $env
     */
    /**
     * Resolve a DNS hostname to packed binary IPv4/IPv6 addresses (A and AAAA).
     * Returns an empty list on resolution failure so callers fail closed.
     *
     * @param  callable(string): array<int, string>|null  $dnsResolver
     * @return list<string>
     */
    private static function resolveHostAddresses(string $host, ?callable $dnsResolver = null): array
    {
        $candidates = [];

        if ($dnsResolver !== null) {
            try {
                $raw = $dnsResolver($host);
            } catch (\Throwable) {
                return [];
            }

            if (is_array($raw)) {
                foreach ($raw as $entry) {
                    if (is_string($entry)) {
                        $candidates[] = $entry;
                    }
                }
            }
        } else {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (is_string($record['ip'] ?? null)) {
                        $candidates[] = $record['ip'];
                    }
                    if (is_string($record['ipv6'] ?? null)) {
                        $candidates[] = $record['ipv6'];
                    }
                }
            }

            if ($candidates === []) {
                $ipv4s = @gethostbynamel($host);
                if (is_array($ipv4s)) {
                    foreach ($ipv4s as $ip) {
                        if (is_string($ip)) {
                            $candidates[] = $ip;
                        }
                    }
                }
            }
        }

        $packed = [];
        foreach ($candidates as $candidate) {
            $trimmed = trim($candidate);
            if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $bin = @inet_pton($trimmed);
            if ($bin !== false && ! in_array($bin, $packed, true)) {
                $packed[] = $bin;
            }
        }

        return $packed;
    }

    /**
     * Read an environment variable using Laravel's Illuminate\Support\Env
     * precedence order: $_SERVER (ServerConstAdapter), $_ENV (EnvConstAdapter),
     * then getenv() (PutenvAdapter).
     *
     * @param  array<string, mixed>|null  $env
     */
    private static function readEnvValue(string $key, ?array $env = null): ?string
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
    private static function hasAnyNonEmptyEnvValue(string $key, ?array $env = null): bool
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

    private static function normalizeBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if (in_array($lower, ['t', 'true', '1', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($lower, ['f', 'false', '0', 'no', 'off'], true)) {
                return false;
            }
        }

        return null;
    }
}
