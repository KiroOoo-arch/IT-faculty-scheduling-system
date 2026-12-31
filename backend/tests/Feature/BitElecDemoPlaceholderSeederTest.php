<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Faculty;
use App\Models\Room;
use App\Models\Section;
use App\Models\Subject;
use Database\Seeders\BitElecDemoPlaceholderSeeder;
use Database\Seeders\DepartmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Focused verification for the isolated synthetic BIT + ELEC demo placeholder
 * seeder (`BitElecDemoPlaceholderSeeder`).
 *
 * Covers:
 *   1. Exact 24 intended sections (12 BIT A-D + 12 ELEC AE-DE), zero BIT E sections.
 *   2. Preserved First / Second / First year-semester mapping.
 *   3. Department-exclusive major assignment and genuine shared-minor assignment.
 *   4. Synthetic ELEC subjects remain visibly synthetic and out of DepartmentSeeder.
 *   5. Repeatable idempotency without deleting pre-existing user records.
 *   6. Faculty qualification & teaching-load compatibility (`<= 24h`).
 *   7. Room type & capacity compatibility (`capacity >= student_count` and weekly minute bounds).
 *   8. Dynamic department-code resolution without assuming numeric IDs 1 / 2.
 */
class BitElecDemoPlaceholderSeederTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_creates_exactly_24_bit_and_elec_sections_with_no_bit_e_sections(): void
    {
        $this->seed(BitElecDemoPlaceholderSeeder::class);

        $bit = Department::where('code', 'BIT')->firstOrFail();
        $elec = Department::where('code', 'ELEC')->firstOrFail();

        $expectedBit = [
            'BIT-1A', 'BIT-1B', 'BIT-1C', 'BIT-1D',
            'BIT-2A', 'BIT-2B', 'BIT-2C', 'BIT-2D',
            'BIT-3A', 'BIT-3B', 'BIT-3C', 'BIT-3D',
        ];
        $expectedElec = [
            'ELEC-1AE', 'ELEC-1BE', 'ELEC-1CE', 'ELEC-1DE',
            'ELEC-2AE', 'ELEC-2BE', 'ELEC-2CE', 'ELEC-2DE',
            'ELEC-3AE', 'ELEC-3BE', 'ELEC-3CE', 'ELEC-3DE',
        ];

        $this->assertSame(24, Section::count());
        $this->assertEqualsCanonicalizing(
            $expectedBit,
            Section::where('department_id', $bit->id)->pluck('name')->all()
        );
        $this->assertEqualsCanonicalizing(
            $expectedElec,
            Section::where('department_id', $elec->id)->pluck('name')->all()
        );

        // No BIT E sections created by the 24-section demo placeholder seeder.
        $this->assertSame(
            [],
            Section::whereIn('name', ['BIT-1E', 'BIT-2E', 'BIT-3E'])->pluck('name')->all()
        );
    }

    #[Test]
    public function it_preserves_first_second_first_semester_mapping_across_both_departments(): void
    {
        $this->seed(BitElecDemoPlaceholderSeeder::class);

        foreach ([1 => '1st Semester', 2 => '2nd Semester', 3 => '1st Semester'] as $year => $semester) {
            $sections = Section::where('year_level', $year)->get();
            $this->assertCount(8, $sections, "Year {$year} must have 4 BIT + 4 ELEC sections.");

            foreach ($sections as $section) {
                $this->assertSame($semester, $section->semester_name);
                $this->assertSame(BitElecDemoPlaceholderSeeder::ACADEMIC_YEAR, $section->academic_year);

                foreach ($section->subjects as $subject) {
                    $this->assertSame($year, (int) $subject->year_level);
                    $this->assertSame($semester, $subject->semester_name);
                }
            }
        }
    }

    #[Test]
    public function it_enforces_department_exclusive_majors_and_explicit_shared_minors(): void
    {
        $this->seed(BitElecDemoPlaceholderSeeder::class);

        $bit = Department::where('code', 'BIT')->firstOrFail();
        $elec = Department::where('code', 'ELEC')->firstOrFail();

        // Synthetic ELEC majors are owned by ELEC with ELEC-only access and
        // are never injected into the reviewed production DepartmentSeeder list.
        $syntheticCodes = array_column(BitElecDemoPlaceholderSeeder::SYNTHETIC_ELEC_SUBJECTS, 'code');
        $reviewedCodes = array_keys(DepartmentSeeder::classificationMap());

        $this->assertSame([], array_values(array_intersect($syntheticCodes, $reviewedCodes)));

        foreach ($syntheticCodes as $code) {
            $subject = Subject::where('code', $code)->firstOrFail();
            $this->assertSame(Subject::CLASSIFICATION_MAJOR, $subject->classification);
            $this->assertSame($elec->id, (int) $subject->department_id);
            $this->assertSame([$elec->id], $subject->authorizedDepartmentIds());
            $this->assertStringStartsWith('DEM-E', $subject->code);
            $this->assertStringContainsString('DEMO', $subject->title);
        }

        // ELEC101 retains its reviewed minor classification; ELEC201 stays ELEC major shared with BIT.
        $elec101 = Subject::where('code', 'ELEC101')->firstOrFail();
        $this->assertSame(Subject::CLASSIFICATION_MINOR, $elec101->classification);
        $this->assertNull($elec101->department_id);
        $this->assertSame([], $elec101->authorizedDepartmentIds());

        $elec201 = Subject::where('code', 'ELEC201')->firstOrFail();
        $this->assertSame(Subject::CLASSIFICATION_MAJOR, $elec201->classification);
        $this->assertSame($elec->id, (int) $elec201->department_id);
        $this->assertEqualsCanonicalizing([$elec->id, $bit->id], $elec201->authorizedDepartmentIds());

        // Zero cross-department leakage on every section assignment.
        foreach (Section::with(['department', 'subjects.department'])->get() as $section) {
            $this->assertNotEmpty($section->subjects);

            foreach ($section->subjects as $subject) {
                $this->assertNull(
                    $subject->assignmentConflictReason($section),
                    "Unexpected department conflict for {$section->name} / {$subject->code}"
                );
            }
        }

        // BIT sections never hold synthetic ELEC majors; ELEC sections never hold BIT majors.
        $bitMajorCodes = DepartmentSeeder::MAJORS['BIT'];
        foreach (Section::where('department_id', $bit->id)->with('subjects')->get() as $section) {
            $codes = $section->subjects->pluck('code')->all();
            $this->assertSame([], array_values(array_intersect($codes, $syntheticCodes)));
        }
        foreach (Section::where('department_id', $elec->id)->with('subjects')->get() as $section) {
            $codes = $section->subjects->pluck('code')->all();
            $this->assertSame([], array_values(array_intersect($codes, $bitMajorCodes)));
        }
    }

    #[Test]
    public function it_leaves_departments_preflight_ready_with_no_unclassified_subjects(): void
    {
        $this->seed(BitElecDemoPlaceholderSeeder::class);

        $this->assertSame(
            0,
            Subject::where('classification', Subject::CLASSIFICATION_UNCLASSIFIED)->count()
        );

        $exitCode = Artisan::call('departments:preflight');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, "departments:preflight should report READY.\n\n".$output);
        $this->assertStringNotContainsString('NOT READY', $output);
        $this->assertStringContainsString('READY', $output);
    }

    #[Test]
    public function it_is_idempotent_and_preserves_preexisting_records(): void
    {
        // Pre-existing user-created record that must never be deleted by demo seeding.
        $customRoom = Room::create([
            'name' => 'CUSTOM-USER-ROOM-99',
            'type' => 'lecture',
            'capacity' => 35,
            'status' => 'available',
        ]);

        $this->seed(BitElecDemoPlaceholderSeeder::class);

        $firstCounts = [
            'departments' => Department::count(),
            'rooms' => Room::count(),
            'subjects' => Subject::count(),
            'sections' => Section::count(),
            'faculties' => Faculty::count(),
            'section_subjects' => DB::table('section_subjects')->count(),
            'faculty_subjects' => DB::table('faculty_subjects')->count(),
            'faculty_availabilities' => DB::table('faculty_availabilities')->count(),
            'subject_department_access' => DB::table('subject_department_access')->count(),
        ];

        // Second run must converge with zero duplicates and zero deletions.
        $this->seed(BitElecDemoPlaceholderSeeder::class);

        $secondCounts = [
            'departments' => Department::count(),
            'rooms' => Room::count(),
            'subjects' => Subject::count(),
            'sections' => Section::count(),
            'faculties' => Faculty::count(),
            'section_subjects' => DB::table('section_subjects')->count(),
            'faculty_subjects' => DB::table('faculty_subjects')->count(),
            'faculty_availabilities' => DB::table('faculty_availabilities')->count(),
            'subject_department_access' => DB::table('subject_department_access')->count(),
        ];

        $this->assertSame($firstCounts, $secondCounts);
        $this->assertDatabaseHas('rooms', ['id' => $customRoom->id, 'name' => 'CUSTOM-USER-ROOM-99']);
    }

    #[Test]
    public function it_resolves_department_ids_by_stable_code_regardless_of_numeric_primary_keys(): void
    {
        // Pre-seed unrelated departments first so BIT and ELEC do NOT receive IDs 1 and 2.
        Department::create(['code' => 'LEGACY1', 'name' => 'Legacy Unit 1']);
        Department::create(['code' => 'LEGACY2', 'name' => 'Legacy Unit 2']);

        $this->seed(BitElecDemoPlaceholderSeeder::class);

        $bit = Department::where('code', 'BIT')->firstOrFail();
        $elec = Department::where('code', 'ELEC')->firstOrFail();

        $this->assertGreaterThan(2, $bit->id);
        $this->assertGreaterThan(2, $elec->id);
        $this->assertSame($bit->id, BitElecDemoPlaceholderSeeder::resolveDepartmentIdByCode('BIT'));
        $this->assertSame($elec->id, BitElecDemoPlaceholderSeeder::resolveDepartmentIdByCode('ELEC'));

        $this->assertSame(12, Section::where('department_id', $bit->id)->count());
        $this->assertSame(12, Section::where('department_id', $elec->id)->count());
    }

    #[Test]
    public function it_provisions_qualified_faculty_and_compatible_rooms_within_capacity_bounds(): void
    {
        $this->seed(BitElecDemoPlaceholderSeeder::class);

        $rooms = Room::where('status', 'available')->get();
        $faculties = Faculty::with(['subjects', 'availabilities'])->where('is_active', true)->get();

        // Every seeded faculty preserves the 24h teaching-load cap and has 5-day availability.
        $this->assertCount(23, $faculties);
        foreach ($faculties as $faculty) {
            $this->assertLessThanOrEqual(24, (int) $faculty->max_teaching_load);
            $this->assertCount(5, $faculty->availabilities);
        }

        // Check every assigned subject has qualified faculty and eligible room(s) >= student_count.
        foreach (['1st Semester', '2nd Semester'] as $semester) {
            $termSections = Section::with('subjects')->where('semester_name', $semester)->get();
            $demandByRoomType = ['lecture' => 0, 'computer_lab' => 0, 'electronics_lab' => 0];
            $soleFacultyHours = [];

            foreach ($termSections as $section) {
                foreach ($section->subjects as $subject) {
                    $qualified = $faculties->filter(
                        fn (Faculty $f) => $f->subjects->contains('id', $subject->id)
                    );
                    $this->assertNotEmpty(
                        $qualified,
                        "Subject {$subject->code} must have at least one qualified faculty."
                    );

                    $hours = (int) $subject->lecture_hours + (int) $subject->lab_hours;
                    if ($qualified->count() === 1) {
                        $soleId = $qualified->first()->id;
                        $soleFacultyHours[$soleId] = ($soleFacultyHours[$soleId] ?? 0) + $hours;
                    }

                    if ((int) $subject->lecture_hours > 0) {
                        $demandByRoomType['lecture'] += (int) $subject->lecture_hours;
                        $this->assertTrue(
                            $rooms->contains(fn (Room $r) => $r->type === 'lecture' && $r->capacity >= $section->student_count),
                            "No lecture room seats {$section->student_count} students for {$section->name}."
                        );
                    }

                    if ((int) $subject->lab_hours > 0) {
                        $labType = (string) $subject->lab_room_type;
                        $demandByRoomType[$labType] = ($demandByRoomType[$labType] ?? 0) + (int) $subject->lab_hours;
                        $this->assertTrue(
                            $rooms->contains(fn (Room $r) => $r->type === $labType && $r->capacity >= $section->student_count),
                            "No {$labType} room seats {$section->student_count} students for {$section->name} / {$subject->code}."
                        );
                    }
                }
            }

            // No sole-qualified faculty exceeds max_teaching_load (24h).
            foreach ($soleFacultyHours as $fid => $requiredHours) {
                $cap = (int) $faculties->firstWhere('id', $fid)->max_teaching_load;
                $this->assertLessThanOrEqual(
                    $cap,
                    $requiredHours,
                    "Sole-qualified faculty #{$fid} exceeds {$cap}h cap in {$semester} ({$requiredHours}h required)."
                );
            }

            // Aggregate room-hour demand stays strictly below usable weekly capacity (55h/room).
            foreach ($demandByRoomType as $type => $hoursNeeded) {
                $roomCount = $rooms->where('type', $type)->count();
                $capacityHours = $roomCount * 55;
                $this->assertLessThanOrEqual(
                    $capacityHours,
                    $hoursNeeded,
                    "Room type '{$type}' demand ({$hoursNeeded}h) exceeds {$capacityHours}h across {$roomCount} room(s) in {$semester}."
                );
            }
        }
    }

    #[Test]
    public function it_refuses_to_run_in_production_or_unverified_environments_without_writing(): void
    {
        $originalAppEnv = app()->environment();
        $originalConfigEnv = config('app.env');

        try {
            $cases = [
                ['app_env' => 'production', 'config_env' => 'testing'],
                ['app_env' => 'testing', 'config_env' => 'production'],
                ['app_env' => 'staging', 'config_env' => 'staging'],
                ['app_env' => 'e2e', 'config_env' => 'e2e'],
                ['app_env' => '', 'config_env' => ''],
            ];

            foreach ($cases as $case) {
                app()->instance('env', $case['app_env']);
                config(['app.env' => $case['config_env']]);

                try {
                    $this->app->make(BitElecDemoPlaceholderSeeder::class)->run();
                    $this->fail('Expected BitElecDemoPlaceholderSeeder to refuse unsafe environment.');
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('Refusing to run BitElecDemoPlaceholderSeeder', $e->getMessage());
                }

                $this->assertSame(0, Room::count());
                $this->assertSame(0, Section::count());
            }
        } finally {
            app()->instance('env', $originalAppEnv);
            config(['app.env' => $originalConfigEnv]);
        }
    }

    #[Test]
    public function it_refuses_local_environment_without_explicit_demo_mode_opt_in(): void
    {
        $originalAppEnv = app()->environment();
        $originalConfigEnv = config('app.env');
        $snapshot = $this->snapshotEnv(['ITFSS_DEMO_MODE']);

        try {
            app()->instance('env', 'local');
            config(['app.env' => 'local']);
            $this->setEnv('ITFSS_DEMO_MODE', 'false');

            try {
                $this->seed(BitElecDemoPlaceholderSeeder::class);
                $this->fail('Expected BitElecDemoPlaceholderSeeder to refuse local without ITFSS_DEMO_MODE=true.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('ITFSS_DEMO_MODE=true', $e->getMessage());
            }

            $this->assertSame(0, Room::count());
            $this->assertSame(0, Section::count());
        } finally {
            app()->instance('env', $originalAppEnv);
            config(['app.env' => $originalConfigEnv]);
            $this->restoreEnv($snapshot);
        }
    }

    #[Test]
    public function it_refuses_local_demo_mode_against_forbidden_database_or_production_role(): void
    {
        $originalAppEnv = app()->environment();
        $originalConfig = [
            'app.env' => config('app.env'),
            'database.default' => config('database.default'),
            'database.connections.pgsql.database' => config('database.connections.pgsql.database'),
            'database.connections.pgsql.username' => config('database.connections.pgsql.username'),
            'database.connections.pgsql.url' => config('database.connections.pgsql.url'),
        ];
        $snapshot = $this->snapshotEnv([
            'ITFSS_DEMO_MODE',
            'ITFSS_DEMO_EXPECTED_DB',
            'ITFSS_DEMO_EXPECTED_USER',
            'DB_URL',
            'DATABASE_URL',
        ]);

        try {
            app()->instance('env', 'local');
            $this->setEnv('ITFSS_DEMO_MODE', 'true');
            $this->setEnv('DB_URL', null);
            $this->setEnv('DATABASE_URL', null);

            $cases = [
                [
                    'db' => 'scheduling_system',
                    'user' => 'itfss_track_a_runtime',
                ],
                [
                    'db' => 'itfss_track_a_demo',
                    'user' => 'itfss_prod_api',
                ],
            ];

            foreach ($cases as $case) {
                config([
                    'app.env' => 'local',
                    'database.default' => 'pgsql',
                    'database.connections.pgsql.database' => $case['db'],
                    'database.connections.pgsql.username' => $case['user'],
                    'database.connections.pgsql.url' => '',
                ]);
                $this->setEnv('ITFSS_DEMO_EXPECTED_DB', $case['db']);
                $this->setEnv('ITFSS_DEMO_EXPECTED_USER', $case['user']);

                try {
                    $this->seed(BitElecDemoPlaceholderSeeder::class);
                    $this->fail('Expected BitElecDemoPlaceholderSeeder to refuse forbidden target or production role.');
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('Refusing to run BitElecDemoPlaceholderSeeder', $e->getMessage());
                }
            }
        } finally {
            app()->instance('env', $originalAppEnv);
            config($originalConfig);
            $this->restoreEnv($snapshot);
        }

        $this->assertSame(0, Room::count());
        $this->assertSame(0, Section::count());
    }

    #[Test]
    public function it_refuses_testing_environment_against_unsafe_database_targets(): void
    {
        $originalConfig = [
            'database.default' => config('database.default'),
            'database.connections.sqlite.database' => config('database.connections.sqlite.database'),
            'database.connections.sqlite.url' => config('database.connections.sqlite.url'),
            'database.connections.pgsql.database' => config('database.connections.pgsql.database'),
            'database.connections.pgsql.username' => config('database.connections.pgsql.username'),
            'database.connections.pgsql.url' => config('database.connections.pgsql.url'),
        ];
        $snapshot = $this->snapshotEnv(['ITFSS_DEMO_MODE', 'DB_URL', 'DATABASE_URL']);

        try {
            $this->setEnv('ITFSS_DEMO_MODE', 'false');
            $this->setEnv('DB_URL', null);
            $this->setEnv('DATABASE_URL', null);

            // File-backed SQLite must be refused before opening any file.
            config([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => database_path('unsafe-demo-test.sqlite'),
                'database.connections.sqlite.url' => '',
            ]);

            try {
                $this->seed(BitElecDemoPlaceholderSeeder::class);
                $this->fail('Expected BitElecDemoPlaceholderSeeder to refuse file-backed SQLite.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString(':memory:', $e->getMessage());
            }

            // Unallowlisted PostgreSQL database must be refused before connecting.
            config([
                'database.default' => 'pgsql',
                'database.connections.pgsql.database' => 'scheduling_system',
                'database.connections.pgsql.username' => 'its_test_runner',
                'database.connections.pgsql.url' => '',
            ]);

            try {
                $this->seed(BitElecDemoPlaceholderSeeder::class);
                $this->fail('Expected BitElecDemoPlaceholderSeeder to refuse unallowlisted PostgreSQL target.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('not an allowlisted disposable test database', $e->getMessage());
            }

            // Non-empty DB_URL override must be refused without echoing the URL or placeholder credentials.
            config([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => ':memory:',
                'database.connections.sqlite.url' => '',
            ]);
            $this->setEnv('DB_URL', 'postgresql://placeholder_user:placeholder_pass@127.0.0.1:5432/other_db');

            try {
                $this->seed(BitElecDemoPlaceholderSeeder::class);
                $this->fail('Expected BitElecDemoPlaceholderSeeder to refuse DB_URL override.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('DB_URL and DATABASE_URL', $e->getMessage());
                $this->assertStringNotContainsString('postgresql://', $e->getMessage());
                $this->assertStringNotContainsString('placeholder_pass', $e->getMessage());
            }
        } finally {
            config($originalConfig);
            $this->restoreEnv($snapshot);
        }

        $this->assertSame(0, Room::count());
        $this->assertSame(0, Section::count());
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, array{has_env: bool, env: mixed, has_server: bool, server: mixed, has_getenv: bool, getenv: string|false}>
     */
    private function snapshotEnv(array $keys): array
    {
        $snapshot = [];
        foreach ($keys as $key) {
            $getenv = getenv($key);
            $snapshot[$key] = [
                'has_env' => array_key_exists($key, $_ENV),
                'env' => $_ENV[$key] ?? null,
                'has_server' => array_key_exists($key, $_SERVER),
                'server' => $_SERVER[$key] ?? null,
                'has_getenv' => $getenv !== false,
                'getenv' => $getenv,
            ];
        }

        return $snapshot;
    }

    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);

            return;
        }

        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }

    /**
     * @param  array<string, array{has_env: bool, env: mixed, has_server: bool, server: mixed, has_getenv: bool, getenv: string|false}>  $snapshot
     */
    private function restoreEnv(array $snapshot): void
    {
        foreach ($snapshot as $key => $state) {
            if ($state['has_env']) {
                $_ENV[$key] = $state['env'];
            } else {
                unset($_ENV[$key]);
            }

            if ($state['has_server']) {
                $_SERVER[$key] = $state['server'];
            } else {
                unset($_SERVER[$key]);
            }

            if ($state['has_getenv']) {
                putenv($key.'='.$state['getenv']);
            } else {
                putenv($key);
            }
        }
    }
}
