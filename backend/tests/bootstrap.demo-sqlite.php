<?php

/**
 * Fail-closed bootstrap for `phpunit.demo-sqlite.xml`.
 *
 * Guarantees that Track A's isolated demo unit and feature tests execute
 * strictly against an in-process SQLite `:memory:` database and can NEVER
 * inherit PostgreSQL credentials or open a PostgreSQL connection.
 */

require __DIR__.'/../vendor/autoload.php';

$values = static function (string $key): array {
    $found = [];

    foreach ([$_SERVER, $_ENV] as $bag) {
        if (array_key_exists($key, $bag) && $bag[$key] !== null && (string) $bag[$key] !== '') {
            $found[] = (string) $bag[$key];
        }
    }

    $environment = getenv($key);

    if ($environment !== false && $environment !== '') {
        $found[] = (string) $environment;
    }

    return array_values(array_unique($found));
};

$problems = [];

if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $problems[] = 'pdo_sqlite PDO driver is not loaded (invoke php with -d extension=pdo_sqlite).';
}

if ($values('DB_CONNECTION') !== ['sqlite']) {
    $problems[] = 'DB_CONNECTION must resolve strictly to "sqlite" across $_SERVER, $_ENV, and getenv().';
}

if ($values('DB_DATABASE') !== [':memory:']) {
    $problems[] = 'DB_DATABASE must resolve strictly to ":memory:" across $_SERVER, $_ENV, and getenv().';
}

foreach (['DB_URL', 'DATABASE_URL', 'DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD'] as $pgKey) {
    if ($values($pgKey) !== []) {
        $problems[] = "{$pgKey} must be unset or empty during isolated SQLite test execution.";
    }
}

if ($problems !== []) {
    fwrite(STDERR, "REFUSING TO RUN TRACK A SQLITE SUITE:\n");

    foreach ($problems as $problem) {
        fwrite(STDERR, "  - {$problem}\n");
    }

    fwrite(STDERR, "No test was loaded and no PostgreSQL database was contacted.\n");

    exit(1);
}
