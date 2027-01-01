<?php

/**
 * The target guard for tests that run against PostgreSQL.
 *
 * Every guarded PostgreSQL test execution requires DDL rights on an explicitly
 * allowlisted disposable database owned by a non-superuser role, with the sole
 * exception of a positively identified `--list-tests`-only invocation.
 *
 * This class is a pure decision and runtime-verification helper: it opens no
 * PDO connections of its own and executes no SQL statements directly (probes
 * and runtime identity resolvers are injected by the bootstraps and TestCase).
 */
final class DatabaseTargetGuard
{
    /** The only driver a guarded PostgreSQL test run may use. */
    public const EXPECTED_DRIVER = 'pgsql';

    /**
     * Databases a guarded PostgreSQL test run may target: disposable test
     * databases named by the project's own PHPUnit configurations.
     */
    public const ALLOWED_DATABASES = [
        'scheduling_system_testing',
        'scheduling_system_testing_isolated',
        'scheduling_system_phase2_test_20261011',
    ];

    /**
     * Databases that are never a test target, whatever any other list says: the
     * source database and the migration rehearsal database.
     */
    public const REFUSED_DATABASES = [
        'scheduling_system',
        'its_migration_rehearsal_20261014',
    ];

    /**
     * Historical reference constant retained for backward compatibility with
     * callers inspecting the canonical destructive test name. Under the
     * fail-closed policy, EVERY guarded PostgreSQL execution requires DDL
     * unless positively classified as `--list-tests`-only.
     */
    public const DESTRUCTIVE_TESTS = [
        'Tests\\Feature\\DepartmentPreflightTest::it_fails_when_the_department_migrations_have_not_been_applied',
    ];

    /**
     * Environment keys that must never carry a non-empty value during guarded
     * PostgreSQL test runs because Laravel's ConfigurationUrlParser would
     * override discrete host/port/database/user/password settings at runtime.
     */
    public const FORBIDDEN_URL_KEYS = ['DB_URL', 'DATABASE_URL'];

    /** Environment keys that must not disagree across $_SERVER, $_ENV, and getenv(). */
    public const AGREEMENT_KEYS = [
        'DB_CONNECTION',
        'DB_DATABASE',
        'DB_HOST',
        'DB_PORT',
        'DB_USERNAME',
        'DB_PASSWORD',
        'DB_URL',
        'DATABASE_URL',
    ];

    /** Environment keys whose values must never be echoed in error output. */
    public const SENSITIVE_KEYS = ['DB_PASSWORD', 'DB_URL', 'DATABASE_URL'];

    /** Read-only: the database name as the server itself reports it. */
    public const IDENTITY_SQL = 'select current_database()';

    /**
     * Read-only: full runtime connection identity verified by both the
     * bootstrap probe and TestCase::setUpTraits() on Laravel's live PDO.
     */
    public const FULL_IDENTITY_SQL =
        'SELECT current_database() AS db, '
        .'current_user AS usr, '
        .'host(inet_server_addr()) AS server_addr, '
        .'inet_server_port() AS server_port, '
        .'(SELECT rolsuper FROM pg_roles WHERE rolname = current_user) AS is_superuser';

    /**
     * Read-only: whether the connected role can create objects in schema
     * `public` — required for migrate:fresh and DDL lifecycle tests.
     */
    public const DDL_SQL = "select has_schema_privilege(current_user, 'public', 'CREATE')";

    /**
     * Verified target identity recorded by the active PostgreSQL bootstrap.
     * Null when no PostgreSQL guard bootstrap has run (e.g. SQLite suites).
     *
     * @var array{driver: string, db: string, usr: string, server_addr: ?string, server_port: ?int, is_superuser: bool}|null
     */
    private static ?array $verifiedTarget = null;

    /**
     * Collision-free per-PDO runtime verification cache (PHP 8.0+ WeakMap).
     * Keys are actual PDO object instances, never spl_object_id().
     *
     * @var \WeakMap<object, string>|null
     */
    private static ?\WeakMap $verifiedPdos = null;

    /**
     * Read a single key from a PHP superglobal bag ($_SERVER or $_ENV) with the
     * exact scalar-filtering semantics of phpdotenv v5.7.0 ServerConstAdapter
     * and EnvConstAdapter (src/Repository/Adapter/{Server,Env}ConstAdapter.php:39-58).
     *
     * Returns null when absent, null, or non-scalar; returns '' for an explicit
     * empty string and '0' for '0'/0 (distinct from null/missing).
     */
    private static function readArrayEnvSource(string $key, array $bag): ?string
    {
        if (! array_key_exists($key, $bag) || ! is_scalar($bag[$key])) {
            return null;
        }

        $raw = $bag[$key];

        if ($raw === false) {
            return 'false';
        }

        if ($raw === true) {
            return 'true';
        }

        return (string) $raw;
    }

    /**
     * Read a single key via getenv() with the exact semantics of phpdotenv v5.7.0
     * PutenvAdapter::read() (src/Repository/Adapter/PutenvAdapter.php:54-64).
     */
    private static function readGetenvSource(string $key, callable $getenv): ?string
    {
        if (str_contains($key, "\0")) {
            return null;
        }

        $raw = $getenv($key);

        return is_string($raw) ? $raw : null;
    }

    /**
     * Apply the string value normalization of Laravel v13.29.0
     * Illuminate\Support\Env::getOption() (src/Illuminate/Support/Env.php:252-277):
     * 'empty'/'(empty)' and 'null'/'(null)' map to '' for string DB config keys,
     * and matching outer single/double quotes are stripped.
     */
    private static function normalizeLaravelEnvString(string $value): string
    {
        switch (strtolower($value)) {
            case 'empty':
            case '(empty)':
            case 'null':
            case '(null)':
                return '';
            case 'true':
            case '(true)':
                return 'true';
            case 'false':
            case '(false)':
                return 'false';
        }

        if (preg_match('/\A([\'"])(.*)\1\z/', $value, $matches)) {
            return $matches[2];
        }

        return $value;
    }

    /**
     * Every non-empty normalized value each environment source holds for a key,
     * in Laravel's precedence order ($_SERVER, $_ENV, getenv()), duplicates removed.
     *
     * @return list<string>
     */
    public static function valuesFor(string $key, array $server, array $env, callable $getenv): array
    {
        $values = [];

        foreach (self::definedValuesFor($key, $server, $env, $getenv) as $value) {
            if ($value !== '') {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * Every defined (including explicitly empty '') normalized value across
     * $_SERVER, $_ENV, and getenv(), duplicates removed.
     *
     * @return list<string>
     */
    public static function definedValuesFor(string $key, array $server, array $env, callable $getenv): array
    {
        $values = [];

        foreach ([
            self::readArrayEnvSource($key, $server),
            self::readArrayEnvSource($key, $env),
            self::readGetenvSource($key, $getenv),
        ] as $raw) {
            if ($raw !== null) {
                $values[] = self::normalizeLaravelEnvString($raw);
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * Resolve a single environment key matching installed Laravel v13.29.0
     * Illuminate\Support\Env::getRepository() + phpdotenv v5.7.0
     * RepositoryBuilder::DEFAULT_ADAPTERS + PutenvAdapter:
     *
     *   1. $_SERVER (ServerConstAdapter)
     *   2. $_ENV    (EnvConstAdapter)
     *   3. getenv() (PutenvAdapter)
     *   4. $default (only when absent from all three sources)
     *
     * An explicit empty string '' (or '0') in a higher-precedence source is
     * treated as DEFINED (Some('')), stopping fallback and overriding $default.
     */
    public static function resolveEnv(string $key, array $server, array $env, callable $getenv, string $default = ''): string
    {
        $fromServer = self::readArrayEnvSource($key, $server);
        if ($fromServer !== null) {
            return self::normalizeLaravelEnvString($fromServer);
        }

        $fromEnv = self::readArrayEnvSource($key, $env);
        if ($fromEnv !== null) {
            return self::normalizeLaravelEnvString($fromEnv);
        }

        $fromGetenv = self::readGetenvSource($key, $getenv);
        if ($fromGetenv !== null) {
            return self::normalizeLaravelEnvString($fromGetenv);
        }

        return $default;
    }

    /**
     * Select the environment file name using the exact fallback rule of Laravel v13.29.0
     * Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables::checkForSpecificEnvironmentFile()
     * (src/Illuminate/Foundation/Bootstrap/LoadEnvironmentVariables.php:49-58):
     * if APP_ENV is non-empty and .env.<APP_ENV> exists as a regular file under
     * $backendRoot, return ".env.<APP_ENV>"; otherwise return ".env".
     */
    public static function selectEnvironmentFile(string $backendRoot, ?string $appEnv): string
    {
        if (is_string($appEnv) && $appEnv !== '') {
            $candidate = '.env.'.$appEnv;
            $candidatePath = rtrim($backendRoot, '/\\').DIRECTORY_SEPARATOR.$candidate;

            if (is_file($candidatePath)) {
                return $candidate;
            }
        }

        return '.env';
    }

    /**
     * Check for forbidden URL overrides (DB_URL, DATABASE_URL) and cross-source
     * disagreement across $_SERVER, $_ENV, and getenv() for all AGREEMENT_KEYS.
     *
     * Because Laravel treats an explicit empty string '' as defined (stopping
     * fallback), a key that is '' in one source and non-empty in another is
     * refused as a cross-source disagreement (fail-closed). For DB_URL and
     * DATABASE_URL, explicit '' across sources is permitted while any non-empty
     * value in any source is refused. Sensitive key values (DB_PASSWORD, DB_URL,
     * DATABASE_URL) are never echoed.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public static function environmentProblems(array $server, array $env, callable $getenv, array $keys = self::AGREEMENT_KEYS): array
    {
        $problems = [];

        foreach (self::FORBIDDEN_URL_KEYS as $urlKey) {
            if (self::valuesFor($urlKey, $server, $env, $getenv) !== []) {
                $problems[] = sprintf(
                    '%s must be unset or empty during guarded PostgreSQL tests; URL overrides can redirect Laravel away from the verified target.',
                    $urlKey
                );
            }
        }

        foreach ($keys as $key) {
            $values = self::definedValuesFor($key, $server, $env, $getenv);

            if (count($values) > 1) {
                $rendered = in_array($key, self::SENSITIVE_KEYS, true)
                    ? 'values redacted'
                    : implode(', ', array_map(
                        static fn (string $v): string => $v === '' ? '<empty>' : $v,
                        $values
                    ));

                $problems[] = sprintf(
                    '%s resolves to more than one value across the environment sources (%s); the guard refuses '
                        .'rather than guess which one Laravel will read.',
                    $key,
                    $rendered
                );
            }
        }

        return $problems;
    }

    /**
     * Refuse execution if Laravel's cached configuration file exists, because a
     * cached config causes Laravel to ignore environment variables completely.
     *
     * @return list<string>
     */
    public static function configCacheProblems(string $backendRoot): array
    {
        $cacheFile = rtrim($backendRoot, '/\\').DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache'.DIRECTORY_SEPARATOR.'config.php';

        if (is_file($cacheFile)) {
            return [
                'bootstrap/cache/config.php is present; cached Laravel configuration bypasses PHPUnit environment variables. Clear the config cache before running guarded PostgreSQL tests.',
            ];
        }

        return [];
    }

    /**
     * Strictly classify whether a PHPUnit CLI argv is a positively identified
     * `--list-tests`-only invocation that cannot execute any test.
     *
     * Parses argv as exact tokens (never substring matches). Requires:
     * - non-empty argv with string executable at index 0;
     * - exact token `--list-tests` appearing once;
     * - every other token belonging solely to the small allowlist of harmless
     *   configuration/display options (`-c <val>`, `--configuration <val>`,
     *   `--configuration=<val>`, `--colors`, `--colors=never|auto|always`,
     *   `--no-output`, `--no-progress`, `--no-results`).
     *
     * Anything else (positional paths, `--filter`, `--list-tests-xml`,
     * `--list-groups`, `--list-suites`, duplicate flags, `--`, unknown
     * flags, empty argv) fails closed and returns false.
     */
    public static function isListTestsOnlyInvocation(array $argv): bool
    {
        $tokens = array_values($argv);
        $count = count($tokens);

        if ($count < 2 || ! is_string($tokens[0]) || $tokens[0] === '') {
            return false;
        }

        $sawListTests = false;
        $sawConfig = false;
        $sawColors = false;
        $seenDisplayFlags = [];

        for ($i = 1; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_string($token) || $token === '') {
                return false;
            }

            if ($token === '--') {
                return false;
            }

            if ($token === '--list-tests') {
                if ($sawListTests) {
                    return false;
                }
                $sawListTests = true;
                continue;
            }

            if ($token === '-c' || $token === '--configuration') {
                if ($sawConfig || ($i + 1) >= $count) {
                    return false;
                }
                $next = $tokens[$i + 1];
                if (! is_string($next) || $next === '' || str_starts_with($next, '-')) {
                    return false;
                }
                $sawConfig = true;
                $i++;
                continue;
            }

            if (str_starts_with($token, '--configuration=')) {
                $val = substr($token, strlen('--configuration='));
                if ($sawConfig || $val === '' || str_starts_with($val, '-')) {
                    return false;
                }
                $sawConfig = true;
                continue;
            }

            if ($token === '--colors' || preg_match('/^--colors=(never|auto|always)$/', $token) === 1) {
                if ($sawColors) {
                    return false;
                }
                $sawColors = true;
                continue;
            }

            if (in_array($token, ['--no-output', '--no-progress', '--no-results'], true)) {
                if (isset($seenDisplayFlags[$token])) {
                    return false;
                }
                $seenDisplayFlags[$token] = true;
                continue;
            }

            // Any other option, filter, list flag, or positional path fails closed.
            return false;
        }

        return $sawListTests;
    }

    /**
     * Whether this invocation requires DDL rights.
     *
     * Fail-closed policy: EVERY guarded PostgreSQL invocation requires DDL,
     * with the sole exception of a positively identified `--list-tests`-only
     * invocation.
     */
    public static function selectionRequiresDdl(array $argv): bool
    {
        return ! self::isListTestsOnlyInvocation($argv);
    }

    /**
     * Normalize PostgreSQL boolean values returned by PDO across PHP/driver
     * configurations (bool, 't'/'f', 'true'/'false', '1'/'0', 1/0).
     */
    public static function normalizeBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return match ($value) {
                1 => true,
                0 => false,
                default => null,
            };
        }

        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                't', 'true', '1', 'yes', 'on' => true,
                'f', 'false', '0', 'no', 'off' => false,
                default => null,
            };
        }

        return null;
    }

    /**
     * Decide whether this target may be used.
     *
     * The probe is only reached once every name-based check has passed.
     * Superuser roles (is_superuser !== false) are always rejected with no
     * opt-out, even when $requireDdl is false.
     *
     * @param  callable(string): array{ok: bool, identity?: ?string, ddl?: mixed, is_superuser?: mixed, usr?: ?string, server_addr?: ?string, server_port?: mixed, error?: ?string}  $probe
     * @return array{ok: bool, identity: ?string, ddl: ?bool, is_superuser: ?bool, problems: list<string>, probed: bool, ddl_required: bool}
     */
    public static function verdict(string $driver, string $database, callable $probe, bool $requireDdl = true): array
    {
        $problems = [];

        if ($driver !== self::EXPECTED_DRIVER) {
            $problems[] = sprintf(
                'the connection driver must be "%s"; it resolves to %s.',
                self::EXPECTED_DRIVER,
                $driver === '' ? 'nothing at all' : '"'.$driver.'"'
            );
        }

        $requested = trim($database);

        if ($requested === '') {
            $problems[] = 'the database name is empty, so the target cannot be identified.';
        } elseif (in_array($requested, self::REFUSED_DATABASES, true)) {
            $problems[] = sprintf(
                '"%s" is never a test target: it is the source database or the migration rehearsal database.',
                $requested
            );
        } elseif (! in_array($requested, self::ALLOWED_DATABASES, true)) {
            $problems[] = sprintf(
                '"%s" is not a disposable test database this guard permits (%s), so it is refused.',
                $requested,
                implode(', ', self::ALLOWED_DATABASES)
            );
        }

        if ($problems !== []) {
            return ['ok' => false, 'identity' => null, 'ddl' => null, 'is_superuser' => null, 'problems' => $problems, 'probed' => false, 'ddl_required' => $requireDdl];
        }

        $result = $probe($requested);

        if (($result['ok'] ?? false) !== true) {
            return [
                'ok' => false,
                'identity' => null,
                'ddl' => null,
                'is_superuser' => null,
                'problems' => ['the target could not be reached or verified: '.($result['error'] ?? 'the probe failed without saying why')],
                'probed' => true,
                'ddl_required' => $requireDdl,
            ];
        }

        $identity = trim((string) ($result['identity'] ?? ''));

        if ($identity === '') {
            return [
                'ok' => false,
                'identity' => null,
                'ddl' => null,
                'is_superuser' => null,
                'problems' => ['the connection reported no database identity, so the target could not be positively verified.'],
                'probed' => true,
                'ddl_required' => $requireDdl,
            ];
        }

        if ($identity !== $requested) {
            return [
                'ok' => false,
                'identity' => $identity,
                'ddl' => null,
                'is_superuser' => null,
                'problems' => [sprintf(
                    'the connection is open on "%s" while the requested database is "%s". Something overrode or '
                        .'cached the configuration; the guard refuses.',
                    $identity,
                    $requested
                )],
                'probed' => true,
                'ddl_required' => $requireDdl,
            ];
        }

        $isSuperuser = array_key_exists('is_superuser', $result)
            ? self::normalizeBool($result['is_superuser'])
            : null;

        if ($isSuperuser !== false) {
            $reason = $isSuperuser === true
                ? sprintf(
                    'the role connected to "%s" is a PostgreSQL superuser (rolsuper = true). Guarded tests require a dedicated non-superuser database-owner role (NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS) owning the disposable test database and schema public.',
                    $identity
                )
                : sprintf(
                    'the superuser status (rolsuper) of the role connected to "%s" could not be positively verified as false; refusing fail-closed.',
                    $identity
                );

            return [
                'ok' => false,
                'identity' => $identity,
                'ddl' => self::normalizeBool($result['ddl'] ?? null),
                'is_superuser' => $isSuperuser,
                'problems' => [$reason],
                'probed' => true,
                'ddl_required' => $requireDdl,
            ];
        }

        $ddl = self::normalizeBool($result['ddl'] ?? null);

        if ($requireDdl && $ddl !== true) {
            return [
                'ok' => false,
                'identity' => $identity,
                'ddl' => false,
                'is_superuser' => false,
                'problems' => [sprintf(
                    'the role connected to "%s" cannot create objects in schema public, so guarded PostgreSQL test execution '
                        .'(migrate:fresh, DROP TABLE) is refused. Provision a disposable database owned by a non-superuser role with '
                        .'DDL rights on schema public; the guard does not work around this.',
                    $identity
                )],
                'probed' => true,
                'ddl_required' => true,
            ];
        }

        return [
            'ok' => true,
            'identity' => $identity,
            'ddl' => $ddl === true,
            'is_superuser' => false,
            'problems' => [],
            'probed' => true,
            'ddl_required' => $requireDdl,
        ];
    }

    /**
     * Record the bootstrap-verified PostgreSQL target identity for runtime
     * enforcement in TestCase::setUpTraits().
     *
     * @param  array{driver: string, db: string, usr: string, server_addr: ?string, server_port: ?int, is_superuser: bool}  $target
     */
    public static function recordVerifiedTarget(array $target): void
    {
        self::$verifiedTarget = $target;
        self::$verifiedPdos = new \WeakMap();
    }

    /** Reset recorded target and WeakMap cache (for unit tests). */
    public static function resetVerifiedTarget(): void
    {
        self::$verifiedTarget = null;
        self::$verifiedPdos = null;
    }

    public static function hasVerifiedTarget(): bool
    {
        return self::$verifiedTarget !== null;
    }

    /**
     * Return the currently recorded bootstrap-verified PostgreSQL target
     * identity, or null if none is recorded.
     *
     * @return ?array{driver: string, db: string, usr: string, server_addr: ?string, server_port: ?int, is_superuser: bool}
     */
    public static function verifiedTarget(): ?array
    {
        return self::$verifiedTarget;
    }

    /**
     * Pure comparison of a runtime connection identity row against the
     * approved bootstrap target. Returns a list of problems (empty = match).
     *
     * Unix-domain sockets return NULL for inet_server_addr() and NULL/0 for
     * inet_server_port(): a NULL runtime address is accepted ONLY if the
     * bootstrap probe also observed NULL (never treated as a wildcard).
     *
     * @param  array{driver: string, db: string, usr: string, server_addr: ?string, server_port: ?int, is_superuser: bool}  $expected
     * @param  array{driver?: mixed, db?: mixed, usr?: mixed, server_addr?: mixed, server_port?: mixed, is_superuser?: mixed}  $actual
     * @return list<string>
     */
    public static function compareRuntimeIdentity(array $expected, array $actual): array
    {
        $problems = [];

        $driver = is_string($actual['driver'] ?? null) ? trim($actual['driver']) : '';
        if ($driver !== $expected['driver']) {
            $problems[] = sprintf('runtime driver "%s" does not match approved "%s".', $driver, $expected['driver']);
        }

        $db = is_string($actual['db'] ?? null) ? trim($actual['db']) : '';
        if ($db === '' || $db !== $expected['db']) {
            $problems[] = sprintf('runtime database "%s" does not match approved "%s".', $db, $expected['db']);
        }

        $usr = is_string($actual['usr'] ?? null) ? trim($actual['usr']) : '';
        if ($usr === '' || $usr !== $expected['usr']) {
            $problems[] = sprintf('runtime user "%s" does not match approved "%s".', $usr, $expected['usr']);
        }

        $isSuperuser = array_key_exists('is_superuser', $actual)
            ? self::normalizeBool($actual['is_superuser'])
            : null;
        if ($isSuperuser !== false) {
            $problems[] = 'runtime connection is a PostgreSQL superuser or its rolsuper status could not be verified as false.';
        }

        $expectedAddr = $expected['server_addr'];
        $rawActualAddr = $actual['server_addr'] ?? null;
        $actualAddr = is_string($rawActualAddr) && trim($rawActualAddr) !== '' ? trim($rawActualAddr) : null;

        if ($expectedAddr === null) {
            if ($actualAddr !== null) {
                $problems[] = sprintf('runtime server_addr "%s" does not match approved Unix-socket (null) endpoint.', $actualAddr);
            }
        } else {
            if ($actualAddr === null || $actualAddr !== $expectedAddr) {
                $problems[] = sprintf('runtime server_addr "%s" does not match approved "%s".', $actualAddr ?? 'null', $expectedAddr);
            }
        }

        $expectedPort = $expected['server_port'];
        $rawActualPort = $actual['server_port'] ?? null;
        $actualPort = ($rawActualPort === null || $rawActualPort === '') ? null : (int) $rawActualPort;
        if ($actualPort === 0) {
            $actualPort = null;
        }
        $normExpectedPort = ($expectedPort === null || $expectedPort === 0) ? null : (int) $expectedPort;

        if ($normExpectedPort === null) {
            if ($actualPort !== null) {
                $problems[] = sprintf('runtime server_port "%d" does not match approved Unix-socket (null) port.', $actualPort);
            }
        } else {
            if ($actualPort === null || $actualPort !== $normExpectedPort) {
                $problems[] = sprintf('runtime server_port "%s" does not match approved "%d".', $actualPort === null ? 'null' : (string) $actualPort, $normExpectedPort);
            }
        }

        return $problems;
    }

    /**
     * Verify that every actual runtime PDO connection matches the bootstrap's
     * approved PostgreSQL target. Cached per exact PDO object in a WeakMap.
     *
     * No-op when no PostgreSQL guard target has been recorded (SQLite suites).
     *
     * @param  list<array{name: string, driver: string, pdo: object}>  $connections
     * @param  callable(object): array{db?: mixed, usr?: mixed, server_addr?: mixed, server_port?: mixed, is_superuser?: mixed}  $identityResolver
     */
    public static function assertRuntimeConnectionsMatch(array $connections, callable $identityResolver): void
    {
        if (self::$verifiedTarget === null) {
            return;
        }

        if ($connections === []) {
            throw new \RuntimeException('DatabaseTargetGuard: no runtime database connections were provided for verification.');
        }

        self::$verifiedPdos ??= new \WeakMap();
        $expected = self::$verifiedTarget;
        $signature = self::targetSignature($expected);

        foreach ($connections as $entry) {
            $name = $entry['name'];
            $driver = $entry['driver'];
            $pdo = $entry['pdo'];

            if (isset(self::$verifiedPdos[$pdo]) && self::$verifiedPdos[$pdo] === $signature) {
                continue;
            }

            try {
                $row = $identityResolver($pdo);
            } catch (\Throwable $e) {
                throw new \RuntimeException(
                    sprintf('DatabaseTargetGuard: runtime identity query failed on connection "%s": %s', $name, $e->getMessage()),
                    0,
                    $e
                );
            }

            if (! is_array($row) || $row === []) {
                throw new \RuntimeException(
                    sprintf('DatabaseTargetGuard: runtime identity query returned no identity fields on connection "%s".', $name)
                );
            }

            $actual = $row;
            $actual['driver'] = $driver;

            $problems = self::compareRuntimeIdentity($expected, $actual);

            if ($problems !== []) {
                throw new \RuntimeException(
                    sprintf(
                        'DatabaseTargetGuard: runtime PDO identity mismatch on connection "%s": %s',
                        $name,
                        implode(' ', $problems)
                    )
                );
            }

            self::$verifiedPdos[$pdo] = $signature;
        }
    }

    /**
     * @param  array{driver: string, db: string, usr: string, server_addr: ?string, server_port: ?int, is_superuser: bool}  $target
     */
    private static function targetSignature(array $target): string
    {
        return implode('|', [
            $target['driver'],
            $target['db'],
            $target['usr'],
            $target['server_addr'] ?? '<unix>',
            $target['server_port'] === null ? '<null>' : (string) $target['server_port'],
            $target['is_superuser'] ? '1' : '0',
        ]);
    }
}
