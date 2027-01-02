<?php

/**
 * Self-test for tests/support/DatabaseTargetGuard.php.
 *
 * Zero-dependency, DB-free verification of every guard invariant:
 * - All pre-existing name, driver, identity, DDL, allowlist, and pure-guard checks.
 * - F-01: DB_URL and DATABASE_URL refusal without echoing credentials.
 * - F-02: 8-key cross-source disagreement + redaction, config-cache refusal,
 *         strict 14-case `--list-tests`-only argv classification matrix, and
 *         pure runtime identity comparison (TCP + Unix-socket NULL semantics).
 * - F-03: Unconditional non-superuser enforcement (rolsuper = false).
 *
 * Run directly (no Composer or PHPUnit required):
 *   php tests/shell/database-target-guard.test.php
 *
 * Exit status: 0 = every check passed, 1 = at least one check failed.
 */

require __DIR__.'/../support/DatabaseTargetGuard.php';

$checks = 0;
$failures = 0;

function check(string $description, string $expected, string $actual): void
{
    global $checks, $failures;

    $checks++;

    if ($expected === $actual) {
        printf("  ok    %s\n", $description);

        return;
    }

    $failures++;
    printf("  FAIL  %s\n        expected: %s\n        actual:   %s\n", $description, $expected, $actual);
}

function check_contains(string $description, string $needle, string $haystack): void
{
    global $checks, $failures;

    $checks++;

    if (str_contains($haystack, $needle)) {
        printf("  ok    %s\n", $description);

        return;
    }

    $failures++;
    printf("  FAIL  %s\n        expected to contain: %s\n        actual:              %s\n", $description, $needle, $haystack);
}

function check_not_contains(string $description, string $needle, string $haystack): void
{
    global $checks, $failures;

    $checks++;

    if (! str_contains($haystack, $needle)) {
        printf("  ok    %s\n", $description);

        return;
    }

    $failures++;
    printf("  FAIL  %s\n        expected NOT to contain: %s\n        actual:                  %s\n", $description, $needle, $haystack);
}

/**
 * Run verdict() with a fake probe that records every call and never touches a socket.
 *
 * @return array{0: array<string, mixed>, 1: list<string>}
 */
function verdict(
    string $driver,
    string $database,
    bool $reachable = true,
    ?string $identity = null,
    ?bool $ddl = true,
    mixed $isSuperuser = false,
    bool $requireDdl = true,
    ?string $error = null
): array {
    $calls = [];

    $probe = static function (string $db) use (&$calls, $reachable, $identity, $ddl, $isSuperuser, $error): array {
        $calls[] = $db;

        if (! $reachable) {
            return ['ok' => false, 'error' => $error ?? 'connection refused'];
        }

        return [
            'ok'           => true,
            'identity'     => $identity ?? $db,
            'ddl'          => $ddl,
            'is_superuser' => $isSuperuser,
            'error'        => null,
        ];
    };

    $result = DatabaseTargetGuard::verdict($driver, $database, $probe, $requireDdl);

    return [$result, $calls];
}

printf("database-target-guard self-test\n\n");

// ---------------------------------------------------------------------
// Refusals that must happen from the name and driver alone
// ---------------------------------------------------------------------
printf("refused driver\n");
[$result, $calls] = verdict('sqlite', 'scheduling_system_testing');
check('refused', 'false', json_encode($result['ok']));
check_contains('names the required driver', 'must be "pgsql"', $result['problems'][0] ?? '');
check('probe never called', '0', (string) count($calls));
check('reports that nothing was probed', 'false', json_encode($result['probed']));

printf("\nmissing driver\n");
[$result, $calls] = verdict('', 'scheduling_system_testing');
check('refused', 'false', json_encode($result['ok']));
check_contains('says nothing was set', 'nothing at all', $result['problems'][0] ?? '');
check('probe never called', '0', (string) count($calls));

printf("\nsource database\n");
[$result, $calls] = verdict('pgsql', 'scheduling_system');
check('refused', 'false', json_encode($result['ok']));
check_contains('names the source database', 'never a test target', $result['problems'][0] ?? '');
check('probe never called — no connection to the source', '0', (string) count($calls));

printf("\nmigration rehearsal database\n");
[$result, $calls] = verdict('pgsql', 'its_migration_rehearsal_20261014');
check('refused', 'false', json_encode($result['ok']));
check_contains('names the rehearsal database', 'never a test target', $result['problems'][0] ?? '');
check('probe never called', '0', (string) count($calls));

printf("\nunapproved database\n");
[$result, $calls] = verdict('pgsql', 'scheduling_system_walkthrough');
check('refused', 'false', json_encode($result['ok']));
check_contains('lists what is permitted', 'scheduling_system_testing', $result['problems'][0] ?? '');
check('probe never called', '0', (string) count($calls));

printf("\nmissing database identity\n");
[$result, $calls] = verdict('pgsql', '   ');
check('refused', 'false', json_encode($result['ok']));
check_contains('says the target cannot be identified', 'cannot be identified', $result['problems'][0] ?? '');
check('probe never called', '0', (string) count($calls));

// ---------------------------------------------------------------------
// Refusals that require the probe, and fail closed when it cannot confirm
// ---------------------------------------------------------------------
printf("\nunreachable target\n");
[$result, $calls] = verdict('pgsql', 'scheduling_system_testing', reachable: false);
check('refused', 'false', json_encode($result['ok']));
check_contains('reports that it could not be verified', 'could not be reached or verified', $result['problems'][0] ?? '');
check('the target was probed once', '1', (string) count($calls));

printf("\nserver reports no identity\n");
[$result, $calls] = verdict('pgsql', 'scheduling_system_testing', identity: '');
check('refused', 'false', json_encode($result['ok']));
check_contains('says it could not be positively verified', 'no database identity', $result['problems'][0] ?? '');

printf("\nserver reports a different database\n");
[$result, $calls] = verdict('pgsql', 'scheduling_system_testing', identity: 'scheduling_system');
check('refused', 'false', json_encode($result['ok']));
check_contains('says which database the connection is really on', 'the connection is open on "scheduling_system"', $result['problems'][0] ?? '');
check('records the identity it saw', 'scheduling_system', (string) $result['identity']);

printf("\nno DDL rights\n");
[$result, $calls] = verdict('pgsql', 'scheduling_system_testing', ddl: false);
check('refused', 'false', json_encode($result['ok']));
check_contains('explains the missing rights', 'cannot create objects in schema public', $result['problems'][0] ?? '');
check('records that DDL was refused', 'false', json_encode($result['ddl']));
check_contains('does not offer to work around it', 'does not work around this', $result['problems'][0] ?? '');

// ---------------------------------------------------------------------
// The permitted case
// ---------------------------------------------------------------------
printf("\nallowlisted, verified target\n");
[$result, $calls] = verdict('pgsql', 'scheduling_system_testing');
check('permitted', 'true', json_encode($result['ok']));
check('no problems', '0', (string) count($result['problems']));
check('identity is the server-reported one', 'scheduling_system_testing', (string) $result['identity']);
check('the probe was reached', 'true', json_encode($result['probed']));
check('the probe was asked about the requested database', 'scheduling_system_testing', $calls[0] ?? '');
check('exactly one probe', '1', (string) count($calls));

printf("\nisolated test database target\n");
[$result, $calls] = verdict('pgsql', 'scheduling_system_testing_isolated', identity: 'scheduling_system_testing_isolated');
check('isolated disposable target is permitted when verified', 'true', json_encode($result['ok']));
check('isolated target identity matches', 'scheduling_system_testing_isolated', (string) $result['identity']);
check('isolated target probed once', '1', (string) count($calls));

[$result, $calls] = verdict('pgsql', 'scheduling_system_testing_isolated', identity: 'scheduling_system');
check('isolated target refused on server identity mismatch', 'false', json_encode($result['ok']));
check_contains('reports mismatched identity', 'the connection is open on "scheduling_system"', $result['problems'][0] ?? '');

// ---------------------------------------------------------------------
// F-03: Unconditional non-superuser enforcement
// ---------------------------------------------------------------------
printf("\nF-03: superuser rejection\n");
[$result, $calls] = verdict('pgsql', 'scheduling_system_testing', isSuperuser: true, requireDdl: true);
check('superuser role rejected when DDL required', 'false', json_encode($result['ok']));
check_contains('names superuser reason', 'superuser', $result['problems'][0] ?? '');

[$result, $calls] = verdict('pgsql', 'scheduling_system_testing', isSuperuser: true, requireDdl: false);
check('superuser role rejected even when DDL not required (--list-tests)', 'false', json_encode($result['ok']));

[$result, $calls] = verdict('pgsql', 'scheduling_system_testing', isSuperuser: null);
check('missing/unknown superuser status fails closed', 'false', json_encode($result['ok']));

[$result, $calls] = verdict('pgsql', 'scheduling_system_testing', isSuperuser: 't');
check('PostgreSQL string "t" superuser rejected', 'false', json_encode($result['ok']));

[$result, $calls] = verdict('pgsql', 'scheduling_system_testing', isSuperuser: 'f');
check('PostgreSQL string "f" non-superuser accepted', 'true', json_encode($result['ok']));

// ---------------------------------------------------------------------
// F-01 & F-02: Environment disagreement, URL refusal, redaction, config cache
// ---------------------------------------------------------------------
printf("\nenvironment sources that disagree\n");
$problems = DatabaseTargetGuard::environmentProblems(
    ['DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'a'],
    ['DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'b'],
    static fn (string $key): string|false => false
);
check('one problem reported', '1', (string) count($problems));
check_contains('names the key that disagrees', 'DB_DATABASE', $problems[0] ?? '');
check_contains('refuses rather than guessing', 'refuses rather than guess', $problems[0] ?? '');

$agreed = DatabaseTargetGuard::environmentProblems(
    ['DB_DATABASE' => 'a'],
    ['DB_DATABASE' => 'a'],
    static fn (string $key): string|false => $key === 'DB_DATABASE' ? 'a' : false
);
check('identical values across sources pass', '0', (string) count($agreed));

$emptyDisagreement = DatabaseTargetGuard::environmentProblems(
    ['DB_DATABASE' => 'a'],
    ['DB_DATABASE' => ''],
    static fn (string $key): string|false => false
);
check('explicit empty string vs non-empty value is refused as disagreement', '1', (string) count($emptyDisagreement));

$serverEmptyDisagreement = DatabaseTargetGuard::environmentProblems(
    ['DB_HOST' => ''],
    ['DB_HOST' => '127.0.0.1'],
    static fn (string $key): string|false => false
);
check('empty $_SERVER vs non-empty $_ENV is refused as disagreement', '1', (string) count($serverEmptyDisagreement));

$singleSource = DatabaseTargetGuard::environmentProblems(
    ['DB_DATABASE' => 'a'],
    [],
    static fn (string $key): string|false => false
);
check('an unset source alongside a set source is not a disagreement', '0', (string) count($singleSource));

$emptyUrls = DatabaseTargetGuard::environmentProblems(
    ['DB_URL' => '', 'DATABASE_URL' => ''],
    ['DB_URL' => '', 'DATABASE_URL' => ''],
    static fn (string $key): string|false => false
);
check('explicitly empty DB_URL and DATABASE_URL are allowed', '0', (string) count($emptyUrls));

printf("\nresolveEnv Laravel precedence and empty-string semantics\n");
check(
    '$_SERVER wins over $_ENV and getenv()',
    'from_server',
    DatabaseTargetGuard::resolveEnv(
        'DB_HOST',
        ['DB_HOST' => 'from_server'],
        ['DB_HOST' => 'from_env'],
        static fn (string $k): string|false => 'from_getenv',
        'fallback'
    )
);
check(
    '$_ENV wins over getenv()',
    'from_env',
    DatabaseTargetGuard::resolveEnv(
        'DB_HOST',
        [],
        ['DB_HOST' => 'from_env'],
        static fn (string $k): string|false => 'from_getenv',
        'fallback'
    )
);
check(
    'explicit empty $_SERVER stops fallback to $_ENV, getenv(), and default',
    '',
    DatabaseTargetGuard::resolveEnv(
        'DB_HOST',
        ['DB_HOST' => ''],
        ['DB_HOST' => 'from_env'],
        static fn (string $k): string|false => 'from_getenv',
        'fallback'
    )
);
check(
    'explicit zero string is not treated as missing',
    '0',
    DatabaseTargetGuard::resolveEnv(
        'DB_PORT',
        ['DB_PORT' => '0'],
        [],
        static fn (string $k): string|false => false,
        '5432'
    )
);
check(
    'missing key in all sources returns default',
    '127.0.0.1',
    DatabaseTargetGuard::resolveEnv(
        'DB_HOST',
        [],
        [],
        static fn (string $k): string|false => false,
        '127.0.0.1'
    )
);

$unset = DatabaseTargetGuard::environmentProblems(
    [],
    [],
    static fn (string $key): string|false => false
);
check('nothing set anywhere is not a disagreement', '0', (string) count($unset));

$uriScheme = 'postgresql';
$uriUser = 'prod_user';
$uriCredential = 'TopSecretPass99';
$uriHost = 'prod.internal';
$uriPort = '5432';
$uriDatabase = 'scheduling_system';
$testUrl = $uriScheme.'://'.$uriUser.':'.$uriCredential.'@'.$uriHost.':'.$uriPort.'/'.$uriDatabase;
$urlProblems = DatabaseTargetGuard::environmentProblems(
    ['DB_URL' => $testUrl],
    [],
    static fn (string $key): string|false => false
);
check('DB_URL in $_SERVER is refused', '1', (string) count($urlProblems));
check_contains('names DB_URL', 'DB_URL', $urlProblems[0] ?? '');
check_not_contains('does not echo DB_URL credential', $uriCredential, $urlProblems[0] ?? '');

$dbUrlProblems = DatabaseTargetGuard::environmentProblems(
    [],
    ['DATABASE_URL' => $testUrl],
    static fn (string $key): string|false => false
);
check('DATABASE_URL in $_ENV is refused', '1', (string) count($dbUrlProblems));
check_contains('names DATABASE_URL', 'DATABASE_URL', $dbUrlProblems[0] ?? '');
check_not_contains('does not echo DATABASE_URL credential', $uriCredential, $dbUrlProblems[0] ?? '');

$getenvUrlProblems = DatabaseTargetGuard::environmentProblems(
    [],
    [],
    static fn (string $key): string|false => $key === 'DATABASE_URL' ? $testUrl : false
);
check('DATABASE_URL in getenv() is refused', '1', (string) count($getenvUrlProblems));

$hostSplit = DatabaseTargetGuard::environmentProblems(
    ['DB_HOST' => '127.0.0.1'],
    ['DB_HOST' => '10.0.0.99'],
    static fn (string $key): string|false => false
);
check('DB_HOST split is refused', '1', (string) count($hostSplit));
check_contains('names DB_HOST', 'DB_HOST', $hostSplit[0] ?? '');

$passSplit = DatabaseTargetGuard::environmentProblems(
    ['DB_PASSWORD' => 'secretA'],
    ['DB_PASSWORD' => 'secretB'],
    static fn (string $key): string|false => false
);
check('DB_PASSWORD split is refused', '1', (string) count($passSplit));
check_contains('redacts DB_PASSWORD values', 'values redacted', $passSplit[0] ?? '');
check_not_contains('does not leak password A', 'secretA', $passSplit[0] ?? '');
check_not_contains('does not leak password B', 'secretB', $passSplit[0] ?? '');

$tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'itfss-guard-test-'.uniqid('', true);
mkdir($tmpDir.DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache', 0777, true);
try {
    check('clean backend without config cache passes', '0', (string) count(DatabaseTargetGuard::configCacheProblems($tmpDir)));
    file_put_contents($tmpDir.DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache'.DIRECTORY_SEPARATOR.'config.php', "<?php return [];\n");
    $cacheProblems = DatabaseTargetGuard::configCacheProblems($tmpDir);
    check('present bootstrap/cache/config.php is refused', '1', (string) count($cacheProblems));
    check_contains('names bootstrap/cache/config.php', 'bootstrap/cache/config.php', $cacheProblems[0] ?? '');
} finally {
    @unlink($tmpDir.DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache'.DIRECTORY_SEPARATOR.'config.php');
    @rmdir($tmpDir.DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache');
    @rmdir($tmpDir.DIRECTORY_SEPARATOR.'bootstrap');
    @rmdir($tmpDir);
}

// ---------------------------------------------------------------------
// Control 2: Selection awareness & 14-case --list-tests-only argv matrix
// ---------------------------------------------------------------------
printf("\nselection awareness & 14-case argv matrix\n");
$destructive = DatabaseTargetGuard::DESTRUCTIVE_TESTS[0];
check_contains('the destructive test is the migrations-not-applied case', 'it_fails_when_the_department_migrations_have_not_been_applied', $destructive);
check('no filter selects the whole suite, so DDL is required', 'true', json_encode(DatabaseTargetGuard::selectionRequiresDdl(['phpunit'])));
$destructiveMethod = 'it_fails_when_the_department_migrations_have_not_been_applied';
check('a filter matching the destructive test requires DDL', 'true', json_encode(DatabaseTargetGuard::selectionRequiresDdl(['phpunit', '--filter', $destructiveMethod])));
check('the equals form of the filter is understood', 'true', json_encode(DatabaseTargetGuard::selectionRequiresDdl(['phpunit', "--filter=$destructiveMethod"])));
check('an unreadable filter is treated as selecting the destructive test', 'true', json_encode(DatabaseTargetGuard::selectionRequiresDdl(['phpunit', '--filter', $destructive])));
check('an unreadable exclude filter does not lift the requirement', 'true', json_encode(DatabaseTargetGuard::selectionRequiresDdl(['phpunit', '--exclude-filter', $destructive])));
check('listing runs no test body, so no DDL is required', 'false', json_encode(DatabaseTargetGuard::selectionRequiresDdl(['phpunit', '--list-tests'])));
check('an unreadable selection is treated as the dangerous one', 'true', json_encode(DatabaseTargetGuard::selectionRequiresDdl([])));

$argvMatrix = [
    ['case 01: bare --list-tests', ['phpunit', '--list-tests'], true],
    ['case 02: -c phpunit.xml --list-tests', ['phpunit', '-c', 'phpunit.xml', '--list-tests'], true],
    ['case 03: --configuration phpunit.xml --list-tests', ['phpunit', '--configuration', 'phpunit.xml', '--list-tests'], true],
    ['case 04: --configuration=phpunit.xml --list-tests --colors=never', ['phpunit', '--configuration=phpunit.xml', '--list-tests', '--colors=never'], true],
    ['case 05: --list-tests with harmless display flags', ['phpunit', '--list-tests', '--no-output', '--no-progress', '--no-results'], true],
    ['case 06: full suite (no flags)', ['phpunit'], false],
    ['case 07: filtered run (--filter IsolatedE2ETest) requires DDL', ['phpunit', '--filter', 'IsolatedE2ETest'], false],
    ['case 08: --list-tests with positional test path rejected', ['phpunit', '--list-tests', 'tests/Feature/SomeTest.php'], false],
    ['case 09: --list-tests with --filter rejected', ['phpunit', '--list-tests', '--filter', 'Foo'], false],
    ['case 10: --list-tests-xml rejected', ['phpunit', '--list-tests-xml', '/tmp/tests.xml'], false],
    ['case 11: duplicate --list-tests rejected', ['phpunit', '--list-tests', '--list-tests'], false],
    ['case 12: --list-groups rejected', ['phpunit', '--list-groups'], false],
    ['case 13: option terminator -- rejected', ['phpunit', '--list-tests', '--'], false],
    ['case 14: unknown flag rejected', ['phpunit', '--list-tests', '--unknown-flag'], false],
];

foreach ($argvMatrix as [$label, $argv, $expectedListOnly]) {
    check("isListTestsOnlyInvocation: {$label}", json_encode($expectedListOnly), json_encode(DatabaseTargetGuard::isListTestsOnlyInvocation($argv)));
    check("selectionRequiresDdl: {$label}", json_encode(! $expectedListOnly), json_encode(DatabaseTargetGuard::selectionRequiresDdl($argv)));
}
check('--list-suites also fails closed (requires DDL)', 'true', json_encode(DatabaseTargetGuard::selectionRequiresDdl(['phpunit', '--list-suites'])));

// ---------------------------------------------------------------------
// The DDL rule follows the selection, and nothing else is relaxed with it
// ---------------------------------------------------------------------
printf("\nthe DDL rule follows the selection\n");
[$result, $calls] = verdict('pgsql', 'scheduling_system_testing', ddl: false, requireDdl: false);
check('a non-destructive selection is permitted without DDL rights', 'true', json_encode($result['ok']));
check('its identity is still verified', 'scheduling_system_testing', (string) $result['identity']);
check('it records that DDL was not required', 'false', json_encode($result['ddl_required']));
check('it still records the DDL answer it saw', 'false', json_encode($result['ddl']));

[$result, $calls] = verdict('pgsql', 'scheduling_system_testing', identity: 'scheduling_system', ddl: false, requireDdl: false);
check('identity is still enforced when the DDL rule is lifted', 'false', json_encode($result['ok']));
check_contains('and says what it is really connected to', 'the connection is open on "scheduling_system"', $result['problems'][0] ?? '');

[$result, $calls] = verdict('pgsql', 'scheduling_system', ddl: false, requireDdl: false);
check('the source database is still refused when the DDL rule is lifted', 'false', json_encode($result['ok']));
check('and is still never connected to', '0', (string) count($calls));

[$result, $calls] = verdict('sqlite', 'scheduling_system_testing', ddl: true, requireDdl: false);
check('the driver rule is still enforced when the DDL rule is lifted', 'false', json_encode($result['ok']));

[$result, $calls] = verdict('pgsql', 'scheduling_system_testing');
check('the strict rule is the default for a caller that says nothing', 'true', json_encode($result['ddl_required']));

// ---------------------------------------------------------------------
// Control 3: Pure runtime identity comparison (TCP + Unix socket NULL)
// ---------------------------------------------------------------------
printf("\nControl 3: pure runtime identity comparison\n");
$tcpExpected = [
    'driver'       => 'pgsql',
    'db'           => 'scheduling_system_testing',
    'usr'          => 'its_test_runner',
    'server_addr'  => '127.0.0.1',
    'server_port'  => 55439,
    'is_superuser' => false,
];
check('exact TCP runtime identity matches', '0', (string) count(DatabaseTargetGuard::compareRuntimeIdentity($tcpExpected, $tcpExpected)));
check('NULL runtime server_addr is NOT a wildcard for TCP target', 'true', json_encode(count(DatabaseTargetGuard::compareRuntimeIdentity($tcpExpected, array_merge($tcpExpected, ['server_addr' => null]))) > 0));
$unixExpected = array_merge($tcpExpected, ['server_addr' => null, 'server_port' => null]);
check('Unix-socket NULL matches Unix-socket NULL', '0', (string) count(DatabaseTargetGuard::compareRuntimeIdentity($unixExpected, $unixExpected)));
check('TCP addr rejected against Unix-socket NULL target', 'true', json_encode(count(DatabaseTargetGuard::compareRuntimeIdentity($unixExpected, $tcpExpected)) > 0));
check('superuser runtime identity rejected', 'true', json_encode(count(DatabaseTargetGuard::compareRuntimeIdentity($tcpExpected, array_merge($tcpExpected, ['is_superuser' => true]))) > 0));

// ---------------------------------------------------------------------
// Invariants read off the class itself
// ---------------------------------------------------------------------
printf("\ninvariants\n");
check('the source database is refused by name', 'true', json_encode(in_array('scheduling_system', DatabaseTargetGuard::REFUSED_DATABASES, true)));
check('the rehearsal database is refused by name', 'true', json_encode(in_array('its_migration_rehearsal_20261014', DatabaseTargetGuard::REFUSED_DATABASES, true)));
check('the source database is not allowlisted', 'false', json_encode(in_array('scheduling_system', DatabaseTargetGuard::ALLOWED_DATABASES, true)));
check('the rehearsal database is not allowlisted', 'false', json_encode(in_array('its_migration_rehearsal_20261014', DatabaseTargetGuard::ALLOWED_DATABASES, true)));

$source = (string) file_get_contents(__DIR__.'/../support/DatabaseTargetGuard.php');
check('the guard opens no connection of its own', '0', (string) preg_match_all('/new\s+PDO/', $source));
check('the guard runs no statement of its own', '0', (string) preg_match_all('/->(query|exec|prepare|statement)\s*\(/', $source));
check('the identity probe is the read-only identity query', 'select current_database()', DatabaseTargetGuard::IDENTITY_SQL);
check_contains('the DDL probe asks about the CREATE privilege', "'CREATE'", DatabaseTargetGuard::DDL_SQL);

$probeSql = (string) preg_replace("/'[^']*'/", "''", DatabaseTargetGuard::IDENTITY_SQL.' '.DatabaseTargetGuard::FULL_IDENTITY_SQL.' '.DatabaseTargetGuard::DDL_SQL);
check(
    'both probes are read-only statements',
    '0',
    (string) preg_match_all('/\b(drop|truncate|alter|delete|insert|update|create)\b/i', $probeSql)
);

printf("\n%s checks, %s failure(s)\n", $checks, $failures);

exit($failures === 0 ? 0 : 1);
