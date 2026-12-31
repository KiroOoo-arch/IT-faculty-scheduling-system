<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Faculty;
use App\Models\MfaRecoveryCode;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\ScheduleSession;
use App\Models\Section;
use App\Models\Subject;
use App\Models\TermsAcceptance;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Isolated CI-only seeder for the Phase 1 Playwright E2E suite.
 *
 * Fails closed unless every CI environment, PostgreSQL target, and runtime
 * secret check passes. Creates only disposable `.invalid` identities and
 * minimal BIT/ELEC records. Contains no force flag, no fallback database, and
 * no hardcoded credentials or MFA secrets.
 */
class E2ePlaywrightSeeder extends Seeder
{
    private const EXPECTED_DATABASE = 'itfss_e2e_ci';

    private const EXPECTED_USER = 'itfss_e2e_user';

    private const EXPECTED_GITHUB_REPOSITORY = 'KiroOoo-arch/IT-faculty-scheduling-system';

    // Matches MfaController::enroll()'s generateSecretKey(32), the CI workflow's
    // 32-character Base32 generator, and PragmaRX\Google2FA\Support\Base32's
    // power-of-two length requirement (>= 16 characters).
    private const EXPECTED_TOTP_SECRET_LENGTH = 32;

    private const ALLOWED_HOSTS = ['127.0.0.1'];

    private const DENYLISTED_DATABASES = [
        'scheduling_system',
        'itfss_demo_20261228',
        'scheduling_system_demo',
        'postgres',
        'laravel',
        'template0',
        'template1',
    ];

    private const DENYLISTED_ROLES = [
        'postgres',
        'root',
        'supabase_admin',
        'rdsadmin',
        'itfss_e2e_bootstrap',
        'itfss_e2e_migrator',
    ];

    private const TRUE_VALUES = ['1', 'true', 'yes', 'on'];

    public function run(): void
    {
        $this->assertSafeE2eEnvironment();
        $this->assertConnectedDatabaseIdentity();

        $password = $this->requirePassword();
        $totpSecret = $this->requireTotpSecret();
        $recoveryCodes = $this->requireRecoveryCodes();

        $summary = DB::transaction(function () use ($password, $totpSecret, $recoveryCodes): array {
            $currentTermsVersion = TermsAcceptance::currentVersion();
            $hashedPassword = Hash::make($password);

            $enrolledAdmin = $this->upsertAdmin('E2E Enrolled Admin', 'e2e-enrolled@itfss.invalid', $hashedPassword, $totpSecret, $currentTermsVersion);
            $this->upsertAdmin('E2E Unenrolled Admin', 'e2e-unenrolled@itfss.invalid', $hashedPassword, null, $currentTermsVersion);
            $recoveryAdmin = $this->upsertAdmin('E2E Recovery Admin', 'e2e-recovery@itfss.invalid', $hashedPassword, $totpSecret, $currentTermsVersion);
            $this->upsertAdmin('E2E Session Admin', 'e2e-session@itfss.invalid', $hashedPassword, $totpSecret, $currentTermsVersion);
            $dashboardAdmin = $this->upsertAdmin('E2E Dashboard Admin', 'e2e-dashboard@itfss.invalid', $hashedPassword, $totpSecret, $currentTermsVersion);
            $this->upsertAdmin('E2E Terms Admin', 'e2e-terms@itfss.invalid', $hashedPassword, $totpSecret, null);

            // Reset disposable recovery codes strictly for the recovery-test identity.
            $recoveryAdmin->mfaRecoveryCodes()->delete();
            $now = now();
            $codeRows = [];
            foreach ($recoveryCodes as $plainCode) {
                $codeRows[] = [
                    'user_id' => $recoveryAdmin->id,
                    'code_hash' => Hash::make($plainCode),
                    'used_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            MfaRecoveryCode::insert($codeRows);

            // Minimal BIT/ELEC departments and domain entities satisfying PostgreSQL CHECK constraints.
            $bit = Department::updateOrCreate(
                ['code' => 'BIT'],
                ['name' => 'Bachelor of Industrial Technology'],
            );
            $elec = Department::updateOrCreate(
                ['code' => 'ELEC'],
                ['name' => 'Electronics Technology'],
            );

            $bitFaculty = Faculty::updateOrCreate(
                ['employee_no' => 'E2E-FAC-001'],
                [
                    'user_id' => null,
                    'name' => 'Engr. E2E BIT Instructor',
                    'faculty_type' => 'full_time',
                    'max_teaching_load' => 24,
                    'is_active' => true,
                ],
            );
            $elecFaculty = Faculty::updateOrCreate(
                ['employee_no' => 'E2E-FAC-002'],
                [
                    'user_id' => null,
                    'name' => 'Engr. E2E ELEC Instructor',
                    'faculty_type' => 'full_time',
                    'max_teaching_load' => 24,
                    'is_active' => true,
                ],
            );

            $lectureRoom = Room::updateOrCreate(
                ['name' => 'E2E-BIT-101'],
                ['type' => 'lecture', 'capacity' => 40, 'status' => 'available'],
            );
            Room::updateOrCreate(
                ['name' => 'E2E-ELEC-LAB1'],
                ['type' => 'laboratory', 'capacity' => 35, 'status' => 'available'],
            );

            $bitSubject = Subject::updateOrCreate(
                ['code' => 'E2E-BIT101'],
                [
                    'title' => 'E2E Industrial Technology Foundations',
                    'year_level' => 1,
                    'semester_name' => '1st Semester',
                    'lecture_hours' => 3,
                    'lab_hours' => 0,
                    'lab_room_type' => null,
                    'is_active' => true,
                    'department_id' => $bit->id,
                    'classification' => 'major',
                ],
            );
            $elecSubject = Subject::updateOrCreate(
                ['code' => 'E2E-ELEC101'],
                [
                    'title' => 'E2E Basic Electronics Circuitry',
                    'year_level' => 1,
                    'semester_name' => '1st Semester',
                    'lecture_hours' => 2,
                    'lab_hours' => 3,
                    'lab_room_type' => 'laboratory',
                    'is_active' => true,
                    'department_id' => $elec->id,
                    'classification' => 'major',
                ],
            );

            $bitSection = Section::updateOrCreate(
                [
                    'name' => 'BIT-1A',
                    'academic_year' => '2026-2027',
                    'semester_name' => '1st Semester',
                ],
                [
                    'year_level' => 1,
                    'preferred_days' => [1, 2, 3, 4, 5],
                    'preferred_start_time' => '07:00:00',
                    'preferred_end_time' => '17:00:00',
                    'student_count' => 35,
                    'department_id' => $bit->id,
                ],
            );
            $elecSection = Section::updateOrCreate(
                [
                    'name' => 'ELEC-1A',
                    'academic_year' => '2026-2027',
                    'semester_name' => '1st Semester',
                ],
                [
                    'year_level' => 1,
                    'preferred_days' => [1, 2, 3, 4, 5],
                    'preferred_start_time' => '07:00:00',
                    'preferred_end_time' => '17:00:00',
                    'student_count' => 30,
                    'department_id' => $elec->id,
                ],
            );

            $bitSection->subjects()->syncWithoutDetaching([$bitSubject->id]);
            $elecSection->subjects()->syncWithoutDetaching([$elecSubject->id]);

            $bitSchedule = Schedule::firstOrCreate(
                ['section_id' => $bitSection->id, 'status' => 'published'],
                [
                    'generated_at' => $now,
                    'approved_by' => $dashboardAdmin->id,
                    'approved_at' => $now,
                ],
            );
            ScheduleSession::firstOrCreate(
                [
                    'schedule_id' => $bitSchedule->id,
                    'subject_id' => $bitSubject->id,
                    'day_of_week' => 1,
                    'start_time' => '08:00:00',
                ],
                [
                    'faculty_id' => $bitFaculty->id,
                    'room_id' => $lectureRoom->id,
                    'session_type' => 'lecture',
                    'end_time' => '10:00:00',
                ],
            );

            $elecSchedule = Schedule::firstOrCreate(
                ['section_id' => $elecSection->id, 'status' => 'draft'],
                [
                    'generated_at' => $now,
                    'approved_by' => null,
                    'approved_at' => null,
                ],
            );
            ScheduleSession::firstOrCreate(
                [
                    'schedule_id' => $elecSchedule->id,
                    'subject_id' => $elecSubject->id,
                    'day_of_week' => 2,
                    'start_time' => '10:00:00',
                ],
                [
                    'faculty_id' => $elecFaculty->id,
                    'room_id' => $lectureRoom->id,
                    'session_type' => 'lecture',
                    'end_time' => '12:00:00',
                ],
            );

            return [
                'users' => 6,
                'enrolled_sample_id' => $enrolledAdmin->id,
                'recovery_codes' => count($codeRows),
                'departments' => 2,
                'sections' => 2,
                'schedules' => 2,
            ];
        });

        $this->command?->info(
            sprintf(
                'E2ePlaywrightSeeder complete: users=%d, recovery_codes=%d, departments=%d, sections=%d, schedules=%d.',
                $summary['users'],
                $summary['recovery_codes'],
                $summary['departments'],
                $summary['sections'],
                $summary['schedules'],
            ),
        );
    }

    private function upsertAdmin(
        string $name,
        string $email,
        string $hashedPassword,
        ?string $totpSecret,
        ?string $acceptedTermsVersion,
    ): User {
        $user = User::updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => $hashedPassword,
                'role' => 'admin',
            ],
        );

        if ($totpSecret !== null) {
            $user->forceFill([
                'mfa_secret' => Crypt::encryptString($totpSecret),
                'mfa_enabled_at' => now(),
                'mfa_last_totp_step' => null,
            ])->save();
        } else {
            $user->forceFill([
                'mfa_secret' => null,
                'mfa_enabled_at' => null,
                'mfa_last_totp_step' => null,
            ])->save();
        }

        if ($acceptedTermsVersion !== null) {
            TermsAcceptance::record($user, $acceptedTermsVersion);
        } else {
            TermsAcceptance::query()->where('user_id', $user->id)->delete();
        }

        return $user;
    }

    private function assertSafeE2eEnvironment(): void
    {
        if (app()->configurationIsCached()) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: configuration cache must be cleared so live environment settings are checked.');
        }

        if (! app()->environment('e2e')) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: APP_ENV must be strictly "e2e".');
        }

        if (strtolower((string) ($this->readEnvValue('ITFSS_E2E_MODE') ?? '')) !== 'true') {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: ITFSS_E2E_MODE must be "true".');
        }

        if (in_array(strtolower((string) ($this->readEnvValue('ITFSS_DEMO_MODE') ?? 'false')), self::TRUE_VALUES, true)) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: ITFSS_DEMO_MODE must not be enabled.');
        }

        if (
            strtolower((string) ($this->readEnvValue('CI') ?? '')) !== 'true'
            || strtolower((string) ($this->readEnvValue('GITHUB_ACTIONS') ?? '')) !== 'true'
        ) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: CI and GITHUB_ACTIONS must both be "true".');
        }

        // GitHub workflow context anchors are defense-in-depth only; environment
        // variables are spoofable and are NOT cryptographic proof of GitHub-hosted
        // execution. The authoritative safety boundary is the validated active
        // connection plus live current_database() and current_user checks below.
        $runId = trim((string) ($this->readEnvValue('GITHUB_RUN_ID') ?? ''));
        if ($runId === '' || ! preg_match('/^\d+$/', $runId)) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: GITHUB_RUN_ID must be non-empty and numeric.');
        }

        $repository = trim((string) ($this->readEnvValue('GITHUB_REPOSITORY') ?? ''));
        if ($repository !== self::EXPECTED_GITHUB_REPOSITORY) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: GITHUB_REPOSITORY does not match the expected repository.');
        }

        // Reject any DB_URL / DATABASE_URL override across all environment sources
        // and config. config/database.php reads env('DB_URL') into pgsql.url, while
        // DATABASE_URL is rejected defensively. Never print URL values or secrets.
        foreach (['DB_URL', 'DATABASE_URL'] as $urlKey) {
            if ($this->hasNonEmptyEnvValue($urlKey)) {
                throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: DB_URL and DATABASE_URL overrides must be unset or empty.');
            }
        }

        if (trim((string) config('database.connections.pgsql.url', '')) !== '') {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: database.connections.pgsql.url must be empty.');
        }

        $defaultConnection = (string) config('database.default');
        if ($defaultConnection !== 'pgsql' || DB::getDefaultConnection() !== 'pgsql') {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: default DB connection must be "pgsql".');
        }

        $driver = (string) config('database.connections.pgsql.driver');
        $database = (string) config('database.connections.pgsql.database');
        $username = (string) config('database.connections.pgsql.username');
        $host = config('database.connections.pgsql.host');
        $readConfig = config('database.connections.pgsql.read');
        $writeConfig = config('database.connections.pgsql.write');

        if ($driver !== 'pgsql') {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: pgsql driver mismatch.');
        }

        if (! empty($readConfig) || ! empty($writeConfig)) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: pgsql read/write connection overrides are not permitted.');
        }

        if ($database !== self::EXPECTED_DATABASE || in_array(strtolower($database), self::DENYLISTED_DATABASES, true)) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: configured database must be strictly "itfss_e2e_ci".');
        }

        if ($username !== self::EXPECTED_USER || in_array(strtolower($username), self::DENYLISTED_ROLES, true)) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: configured DB username must be strictly "itfss_e2e_user".');
        }

        if (! is_string($host) || ! in_array($host, self::ALLOWED_HOSTS, true)) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: DB host must be strictly 127.0.0.1.');
        }
    }

    private function assertConnectedDatabaseIdentity(): void
    {
        $connection = DB::connection();

        if ($connection->getName() !== 'pgsql' || $connection->getDriverName() !== 'pgsql') {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: active DB connection must be "pgsql".');
        }

        if ($connection->getDatabaseName() !== self::EXPECTED_DATABASE) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: active connection database must be strictly "itfss_e2e_ci".');
        }

        if (trim((string) $connection->getConfig('url')) !== '') {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: active connection URL override must be empty.');
        }

        $connectionUser = trim((string) $connection->getConfig('username'));
        if ($connectionUser !== self::EXPECTED_USER || in_array(strtolower($connectionUser), self::DENYLISTED_ROLES, true)) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: active connection username must be strictly "itfss_e2e_user".');
        }

        $connectionHost = $connection->getConfig('host');
        if (! is_string($connectionHost) || ! in_array($connectionHost, self::ALLOWED_HOSTS, true)) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: active connection host must be strictly 127.0.0.1.');
        }

        // Verify exact live database, exact restricted runtime role, least-
        // privilege pg_roles attributes, and zero role memberships in
        // pg_auth_members before performing any write.
        $identity = $connection->selectOne(
            'SELECT '
            .'current_database() AS db, '
            .'current_user AS usr, '
            .'r.rolcanlogin AS rolcanlogin, '
            .'r.rolsuper AS rolsuper, '
            .'r.rolcreatedb AS rolcreatedb, '
            .'r.rolcreaterole AS rolcreaterole, '
            .'r.rolreplication AS rolreplication, '
            .'r.rolbypassrls AS rolbypassrls, '
            .'(SELECT COUNT(*) FROM pg_catalog.pg_auth_members m WHERE m.member = r.oid) AS membership_count '
            .'FROM pg_catalog.pg_roles r '
            .'WHERE r.rolname = current_user'
        );

        if ($identity === null) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: live PostgreSQL role identity lookup returned no row.');
        }

        $connectedDb = $identity->db ?? null;
        $connectedUser = $identity->usr ?? null;

        if (! is_string($connectedDb) || $connectedDb !== self::EXPECTED_DATABASE) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: connected database identity does not equal "itfss_e2e_ci".');
        }

        if (in_array(strtolower($connectedDb), self::DENYLISTED_DATABASES, true)) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: connected database is denylisted.');
        }

        if (! is_string($connectedUser) || $connectedUser !== self::EXPECTED_USER) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: connected database user does not equal "itfss_e2e_user".');
        }

        if (in_array(strtolower($connectedUser), self::DENYLISTED_ROLES, true)) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: connected database user is denylisted.');
        }

        $expectedRoleAttributes = [
            'rolcanlogin' => true,
            'rolsuper' => false,
            'rolcreatedb' => false,
            'rolcreaterole' => false,
            'rolreplication' => false,
            'rolbypassrls' => false,
        ];

        foreach ($expectedRoleAttributes as $attribute => $expectedValue) {
            $actualValue = $this->normalizePgBool($identity->{$attribute} ?? null);
            if ($actualValue !== $expectedValue) {
                throw new RuntimeException(
                    sprintf(
                        'Refusing to run E2ePlaywrightSeeder: connected role attribute "%s" does not satisfy least-privilege policy.',
                        $attribute,
                    ),
                );
            }
        }

        $membershipCount = $identity->membership_count ?? null;
        $isValidMembershipCount = is_int($membershipCount)
            || (is_string($membershipCount) && ctype_digit($membershipCount));

        if (! $isValidMembershipCount || (int) $membershipCount !== 0) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: connected role must have no role memberships.');
        }
    }

    private function normalizePgBool(mixed $value): ?bool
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

    private function hasNonEmptyEnvValue(string $key): bool
    {
        foreach ([$_ENV, $_SERVER] as $bag) {
            if (array_key_exists($key, $bag) && $bag[$key] !== null && trim((string) $bag[$key]) !== '') {
                return true;
            }
        }

        $getenvValue = getenv($key);
        if ($getenvValue !== false && trim((string) $getenvValue) !== '') {
            return true;
        }

        $laravelEnvValue = env($key);
        if ($laravelEnvValue !== null && trim((string) $laravelEnvValue) !== '') {
            return true;
        }

        return false;
    }

    private function readEnvValue(string $key): ?string
    {
        foreach ([$_ENV, $_SERVER] as $bag) {
            if (array_key_exists($key, $bag) && $bag[$key] !== null && trim((string) $bag[$key]) !== '') {
                return trim((string) $bag[$key]);
            }
        }

        $getenvValue = getenv($key);
        if ($getenvValue !== false && trim((string) $getenvValue) !== '') {
            return trim((string) $getenvValue);
        }

        $laravelEnvValue = env($key);
        if ($laravelEnvValue !== null && trim((string) $laravelEnvValue) !== '') {
            return trim((string) $laravelEnvValue);
        }

        return null;
    }

    private function requirePassword(): string
    {
        $password = (string) env('E2E_ADMIN_PASSWORD', '');

        if (strlen($password) < 12) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: E2E_ADMIN_PASSWORD must be provided and at least 12 characters.');
        }

        return $password;
    }

    private function requireTotpSecret(): string
    {
        $secret = strtoupper(trim((string) env('E2E_TOTP_SECRET', '')));

        if (! preg_match('/^[A-Z2-7]{'.self::EXPECTED_TOTP_SECRET_LENGTH.'}$/', $secret)) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: E2E_TOTP_SECRET must be an exact 32-character Base32 secret.');
        }

        return $secret;
    }

    /**
     * @return list<string>
     */
    private function requireRecoveryCodes(): array
    {
        $raw = (string) env('E2E_RECOVERY_CODES', '');
        $codes = array_values(array_filter(array_map(
            static fn (string $value): string => strtoupper(trim($value)),
            explode(',', $raw),
        )));

        if (count($codes) !== 10) {
            throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: E2E_RECOVERY_CODES must supply exactly 10 comma-separated codes.');
        }

        foreach ($codes as $code) {
            if (! preg_match('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code)) {
                throw new RuntimeException('Refusing to run E2ePlaywrightSeeder: recovery code format must match XXXX-XXXX.');
            }
        }

        return $codes;
    }
}
