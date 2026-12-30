<?php

namespace App\Support;

use App\Exceptions\DemoDatabaseTargetException;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Fail-closed database target guard for Track A instructor-demo execution.
 *
 * Enforces explicit target database and non-superuser runtime role selection
 * before any demo bootstrap write or Track A demo API request can touch
 * PostgreSQL. Refuses default, development, preserved-reference, and forbidden
 * test database names before opening any connection, and verifies live
 * `current_database()`, `current_user`, and `pg_roles.rolsuper` afterward.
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

    /** Read-only PostgreSQL identity & superuser check. */
    public const LIVE_IDENTITY_SQL = 'SELECT current_database() AS db, current_user AS usr, '
        .'(SELECT rolsuper FROM pg_roles WHERE rolname = current_user) AS is_superuser';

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
     * All name, role, cache, and URL-override checks execute BEFORE the live
     * probe callable is invoked, so a forbidden target never triggers a
     * database connection attempt.
     *
     * @param  array{
     *   expected_db: ?string,
     *   expected_user?: ?string,
     *   default_connection: ?string,
     *   configured_db: ?string,
     *   configured_user: ?string,
     *   configured_url?: ?string,
     *   config_cached: bool,
     *   env?: array<string, mixed>|null,
     *   require_expected_user?: bool,
     * }  $context
     * @param  callable(): array{db: ?string, usr: ?string, is_superuser: mixed}|null  $liveIdentityProbe
     * @return array{database: string, user: string, is_superuser: bool}
     */
    public static function verify(array $context, ?callable $liveIdentityProbe = null): array
    {
        if (($context['config_cached'] ?? false) === true) {
            throw new DemoDatabaseTargetException(
                'Laravel configuration is cached; run php artisan config:clear so demo DB safety checks evaluate live environment settings.'
            );
        }

        $env = $context['env'] ?? null;

        // Reject any DB_URL / DATABASE_URL override in config or environment so
        // discrete DB_DATABASE / DB_USERNAME settings cannot be silently hijacked.
        $configuredUrl = trim((string) ($context['configured_url'] ?? ''));
        $envDbUrl = self::readEnvValue('DB_URL', $env);
        $envDatabaseUrl = self::readEnvValue('DATABASE_URL', $env);

        if ($configuredUrl !== '' || ($envDbUrl !== null && trim($envDbUrl) !== '') || ($envDatabaseUrl !== null && trim($envDatabaseUrl) !== '')) {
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

        return [
            'database' => $liveDb,
            'user' => $liveUser,
            'is_superuser' => false,
        ];
    }

    /**
     * Build the verification context from the running Laravel application.
     *
     * @return array{
     *   expected_db: ?string,
     *   expected_user: ?string,
     *   default_connection: ?string,
     *   configured_db: ?string,
     *   configured_user: ?string,
     *   configured_url: ?string,
     *   config_cached: bool,
     *   require_expected_user: bool,
     * }
     */
    public static function contextFromRuntime(
        ?string $expectedDbOverride = null,
        ?string $expectedUserOverride = null,
        bool $requireExpectedUser = true
    ): array {
        $expectedDb = $expectedDbOverride !== null
            ? $expectedDbOverride
            : self::readEnvValue('ITFSS_DEMO_EXPECTED_DB');

        $expectedUser = $expectedUserOverride !== null
            ? $expectedUserOverride
            : self::readEnvValue('ITFSS_DEMO_EXPECTED_USER');

        return [
            'expected_db' => $expectedDb,
            'expected_user' => $expectedUser,
            'default_connection' => (string) config('database.default', ''),
            'configured_db' => (string) config('database.connections.pgsql.database', ''),
            'configured_user' => (string) config('database.connections.pgsql.username', ''),
            'configured_url' => (string) config('database.connections.pgsql.url', ''),
            'config_cached' => app()->configurationIsCached(),
            'require_expected_user' => $requireExpectedUser,
        ];
    }

    /**
     * Read-only live PostgreSQL server identity probe.
     *
     * @return array{db: ?string, usr: ?string, is_superuser: mixed}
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

        return [
            'db' => isset($row['db']) ? (string) $row['db'] : null,
            'usr' => isset($row['usr']) ? (string) $row['usr'] : null,
            'is_superuser' => $row['is_superuser'] ?? null,
        ];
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
    private static function readEnvValue(string $key, ?array $env = null): ?string
    {
        if ($env !== null) {
            if (! array_key_exists($key, $env) || $env[$key] === null) {
                return null;
            }

            return (string) $env[$key];
        }

        foreach ([$_ENV, $_SERVER] as $bag) {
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
