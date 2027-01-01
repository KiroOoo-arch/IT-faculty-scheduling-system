<?php

/**
 * Bootstrap for the Laravel integration & isolated PostgreSQL suites, gated by DatabaseTargetGuard.
 *
 * Fail-closed policy:
 * - Refuses any non-empty DB_URL or DATABASE_URL override.
 * - Refuses cross-source disagreement across $_SERVER, $_ENV, and getenv() for
 *   all 8 database environment keys (without echoing sensitive values).
 * - Refuses execution when bootstrap/cache/config.php is present.
 * - Refuses non-allowlisted databases, refused databases, superuser roles
 *   (rolsuper = true), and missing DDL rights on schema public for every
 *   invocation except a positively identified `--list-tests`-only command.
 * - Records the verified server identity so TestCase::setUpTraits() verifies
 *   Laravel's actual runtime PDO connection before any database trait runs.
 */

declare(strict_types=1);

use Dotenv\Dotenv;
use Illuminate\Support\Env;

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/support/DatabaseTargetGuard.php';

$backendRoot = dirname(__DIR__);
$cacheProblems = DatabaseTargetGuard::configCacheProblems($backendRoot);

// Mirror Laravel v13.29.0 LoadEnvironmentVariables::bootstrap() (L20-33, L41-58, L84-91):
// skip dotenv when config is cached (refused below), select .env.<APP_ENV> if present
// else .env, and load via Env::getRepository() (ServerConst + EnvConst + Putenv, immutable).
if ($cacheProblems === []) {
    $rawAppEnv = Env::get('APP_ENV');
    $appEnv = is_string($rawAppEnv) && $rawAppEnv !== '' ? $rawAppEnv : null;
    $envFileName = DatabaseTargetGuard::selectEnvironmentFile($backendRoot, $appEnv);

    if (is_file($backendRoot . DIRECTORY_SEPARATOR . $envFileName)) {
        Dotenv::create(Env::getRepository(), $backendRoot, $envFileName)->safeLoad();
    }
}

$problems = array_merge(
    $cacheProblems,
    DatabaseTargetGuard::environmentProblems($_SERVER, $_ENV, static fn (string $key): string|false => getenv($key))
);

if ($problems !== []) {
    fwrite(STDERR, "REFUSING TO RUN TESTS:\n");

    foreach ($problems as $problem) {
        fwrite(STDERR, '  - ' . $problem . "\n");
    }

    fwrite(STDERR, "No test was loaded and no database was contacted.\n");

    exit(1);
}

$getenv = static fn (string $key): string|false => getenv($key);
$connection = DatabaseTargetGuard::resolveEnv('DB_CONNECTION', $_SERVER, $_ENV, $getenv);
$database   = DatabaseTargetGuard::resolveEnv('DB_DATABASE', $_SERVER, $_ENV, $getenv);

if ($connection === '' || $database === '') {
    fwrite(STDERR, "REFUSING TO RUN TESTS:\n");
    fwrite(STDERR, '  - DB_CONNECTION and DB_DATABASE must be set; they resolve to ' . $connection . ' and ' . $database . ".\n");
    fwrite(STDERR, "No test was loaded and no database was contacted.\n");

    exit(1);
}

// ---------------------------------------------------------------------------
// Single read-only probe capturing full server identity, rolsuper, and DDL.
// ---------------------------------------------------------------------------
$opened = null;

$probe = static function (string $database) use ($connection, $getenv, &$opened): array {
    if ($opened === null) {
        $host     = DatabaseTargetGuard::resolveEnv('DB_HOST', $_SERVER, $_ENV, $getenv, '127.0.0.1');
        $port     = DatabaseTargetGuard::resolveEnv('DB_PORT', $_SERVER, $_ENV, $getenv, '5432');
        $username = DatabaseTargetGuard::resolveEnv('DB_USERNAME', $_SERVER, $_ENV, $getenv, 'root');
        $password = DatabaseTargetGuard::resolveEnv('DB_PASSWORD', $_SERVER, $_ENV, $getenv, '');

        $dsn = match ($connection) {
            'pgsql' => 'pgsql:host=' . $host . ';port=' . $port . ';dbname=' . $database,
            default  => throw new RuntimeException('DB_CONNECTION is not "pgsql".'),
        };

        try {
            $pdo = new PDO($dsn, $username, $password, [
                PDO::ATTR_TIMEOUT => 5,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);

            $identityRow = $pdo->query(DatabaseTargetGuard::FULL_IDENTITY_SQL)->fetch(PDO::FETCH_ASSOC);
            $ddl         = $pdo->query(DatabaseTargetGuard::DDL_SQL)->fetchColumn();
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        if (! is_array($identityRow)) {
            return ['ok' => false, 'error' => 'identity query returned no row'];
        }

        $serverAddr = is_string($identityRow['server_addr'] ?? null) && trim($identityRow['server_addr']) !== ''
            ? trim($identityRow['server_addr'])
            : null;
        $rawPort = $identityRow['server_port'] ?? null;
        $serverPort = ($rawPort === null || $rawPort === '' || (int) $rawPort === 0) ? null : (int) $rawPort;

        $opened = [
            'ok'           => true,
            'identity'     => is_string($identityRow['db'] ?? null) ? trim($identityRow['db']) : '',
            'usr'          => is_string($identityRow['usr'] ?? null) ? trim($identityRow['usr']) : '',
            'server_addr'  => $serverAddr,
            'server_port'  => $serverPort,
            'is_superuser' => DatabaseTargetGuard::normalizeBool($identityRow['is_superuser'] ?? null),
            'ddl'          => DatabaseTargetGuard::normalizeBool($ddl),
            'error'        => null,
        ];
    }

    return $opened;
};

// Every guarded PostgreSQL invocation requires DDL except positively
// identified `--list-tests`-only invocations.
$requireDdl = DatabaseTargetGuard::selectionRequiresDdl($_SERVER['argv'] ?? []);

$result = DatabaseTargetGuard::verdict($connection, $database, $probe, $requireDdl);

if ($result['ok'] !== true) {
    fwrite(STDERR, 'REFUSING TO RUN TESTS (guard verdict: not permitted):' . "\n");

    foreach ($result['problems'] ?? [] as $problem) {
        fwrite(STDERR, '  - ' . $problem . "\n");
    }

    if ($result['probed'] === true) {
        fwrite(STDERR, '  - identity: ' . var_export($result['identity'], true) . "\n");
        fwrite(STDERR, '  - is_superuser: ' . var_export($result['is_superuser'], true) . "\n");
        fwrite(STDERR, '  - ddl: ' . var_export($result['ddl'], true) . "\n");
    }

    fwrite(STDERR, 'No test was loaded and no database was written to.' . "\n");

    exit(1);
}

DatabaseTargetGuard::recordVerifiedTarget([
    'driver'       => $connection,
    'db'           => (string) $opened['identity'],
    'usr'          => (string) $opened['usr'],
    'server_addr'  => $opened['server_addr'],
    'server_port'  => $opened['server_port'],
    'is_superuser' => false,
]);

fwrite(STDOUT, 'Guard OK: ' . $database . ' (identity verified; non-superuser; DDL required = ' . var_export($requireDdl, true) . ")\n");
