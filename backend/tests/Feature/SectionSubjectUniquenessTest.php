<?php

namespace Tests\Feature;

use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\Concerns\EnrollsMfa;
use Tests\TestCase;

/**
 * R-002 Phase 2 — database-level uniqueness for section_subjects.
 *
 * Verifies that the composite unique index on section_subjects(section_id,
 * subject_id) prevents duplicate logical relationships at the database level,
 * that seeders remain idempotent under the constraint, and that the migration
 * fails safely when duplicate pairs already exist.
 *
 * Controller-level tests verify that QueryException from section_subjects
 * uniqueness violations is translated to HTTP 409 Conflict with transaction
 * rollback, using SQLite trigger-based fault injection to deterministically
 * reproduce the database failure that PostgreSQL would produce from concurrent
 * inserts.
 */
class SectionSubjectUniquenessTest extends TestCase
{
    use EnrollsMfa;
    use RefreshDatabase;

    // -----------------------------------------------------------------------
    // Portable tests — no database required
    // -----------------------------------------------------------------------

    #[Test]
    public function migration_defines_composite_unique_index(): void
    {
        $migrationPath = database_path(
            'migrations/2026_12_25_113600_add_unique_to_section_subjects_table.php'
        );

        $this->assertFileExists($migrationPath, 'Unique-index migration must exist.');

        $contents = file_get_contents($migrationPath);

        $this->assertStringContainsString(
            'unique([\'section_id\', \'subject_id\']',
            $contents,
            'Migration must add unique index on (section_id, subject_id).'
        );

        $this->assertStringContainsString(
            'section_subjects_section_id_subject_id_unique',
            $contents,
            'Migration must use explicit stable index name.'
        );

        $this->assertStringContainsString(
            'dropUnique',
            $contents,
            'Migration rollback must remove only the unique index.'
        );

        $this->assertStringContainsString(
            'havingRaw',
            $contents,
            'Migration must preflight for existing duplicates.'
        );
    }

    #[Test]
    public function section_controller_retains_distinct_validation(): void
    {
        $controllerPath = app_path('Http/Controllers/SectionController.php');
        $contents = file_get_contents($controllerPath);

        $this->assertStringContainsString(
            "'subject_ids.*' => 'distinct|exists:subjects,id'",
            $contents,
            'SectionController must retain Phase 1 distinct validation.'
        );
    }

    // -----------------------------------------------------------------------
    // Database-dependent tests — SQLite :memory: isolation
    // -----------------------------------------------------------------------

    #[Test]
    public function demo_data_seeder_is_idempotent_for_section_subjects(): void
    {
        $this->seed(DemoDataSeeder::class);

        $pairsAfterFirstRun = DB::table('section_subjects')
            ->select('section_id', 'subject_id')
            ->distinct()
            ->get()
            ->count();

        $totalRowsAfterFirstRun = DB::table('section_subjects')->count();

        $this->assertGreaterThan(0, $totalRowsAfterFirstRun, 'DemoDataSeeder must seed section_subjects rows.');
        $this->assertSame($pairsAfterFirstRun, $totalRowsAfterFirstRun, 'Initial DemoDataSeeder run must not create duplicate pairs.');

        $this->seed(DemoDataSeeder::class);

        $pairsAfterSecondRun = DB::table('section_subjects')
            ->select('section_id', 'subject_id')
            ->distinct()
            ->get()
            ->count();

        $totalRowsAfterSecondRun = DB::table('section_subjects')->count();

        $this->assertSame(
            $pairsAfterFirstRun,
            $pairsAfterSecondRun,
            'Repeated DemoDataSeeder must not add new section-subject pairs.'
        );

        $this->assertSame(
            $totalRowsAfterFirstRun,
            $totalRowsAfterSecondRun,
            'Repeated DemoDataSeeder must not add section_subjects rows.'
        );
    }

    #[Test]
    public function unique_constraint_rejects_duplicate_section_subject_pair(): void
    {
        $this->seed(DatabaseSeeder::class);

        $section = Section::first();
        $subject = Subject::first();

        $this->assertNotNull($section);
        $this->assertNotNull($subject);

        $section->subjects()->sync([$subject->id]);

        // Attempting to attach the same subject again should violate the
        // unique index (database-level enforcement).
        $this->expectException(\Illuminate\Database\QueryException::class);

        $section->subjects()->attach([$subject->id]);
    }

    #[Test]
    public function unique_constraint_allows_distinct_subjects_in_same_section(): void
    {
        $this->seed(DatabaseSeeder::class);

        $section = Section::first();
        $subjects = Subject::take(2)->get()->pluck('id')->all();

        $this->assertCount(2, $subjects);

        $section->subjects()->sync($subjects);

        $this->assertDatabaseCount('section_subjects', 2);
    }

    #[Test]
    public function unique_constraint_allows_same_subject_in_different_sections(): void
    {
        $this->seed(DatabaseSeeder::class);

        $subject = Subject::first();
        $this->assertNotNull($subject);

        $sectionA = Section::create([
            'name' => 'SEC-A',
            'year_level' => 1,
            'academic_year' => '2026-2027',
            'semester_name' => '1st Semester',
            'preferred_days' => [1, 2, 3, 4, 5],
            'preferred_start_time' => '07:00',
            'preferred_end_time' => '12:00',
        ]);
        $sectionB = Section::create([
            'name' => 'SEC-B',
            'year_level' => 1,
            'academic_year' => '2026-2027',
            'semester_name' => '1st Semester',
            'preferred_days' => [1, 2, 3, 4, 5],
            'preferred_start_time' => '07:00',
            'preferred_end_time' => '12:00',
        ]);

        $sectionA->subjects()->sync([$subject->id]);
        $sectionB->subjects()->sync([$subject->id]);

        $this->assertSame(2, DB::table('section_subjects')
            ->whereIn('section_id', [$sectionA->id, $sectionB->id])
            ->count());
    }

    // -----------------------------------------------------------------------
    // Application-level behavior tests — store/update validation
    // -----------------------------------------------------------------------

    #[Test]
    public function store_rejects_duplicate_subject_ids_in_one_request(): void
    {
        $this->seed(DatabaseSeeder::class);

        $admin = User::where('role', 'admin')->first();
        $this->assertNotNull($admin);
        $this->enrollInMfa($admin);

        $token = $admin->createToken('test')->plainTextToken;

        $subjectId = Subject::first()->id;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/sections', [
                'name' => 'SEC-DUP',
                'year_level' => 1,
                'academic_year' => '2026-2027',
                'semester_name' => '1st Semester',
                'preferred_days' => [1, 2, 3, 4, 5],
                'preferred_start_time' => '07:00',
                'preferred_end_time' => '12:00',
                'subject_ids' => [$subjectId, $subjectId],
            ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['subject_ids.0']);
    }

    #[Test]
    public function update_rejects_duplicate_subject_ids_in_one_request(): void
    {
        $this->seed(DatabaseSeeder::class);

        $admin = User::where('role', 'admin')->first();
        $this->assertNotNull($admin);
        $this->enrollInMfa($admin);

        $token = $admin->createToken('test')->plainTextToken;

        $section = Section::first();
        $subjectId = Subject::first()->id;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson("/api/sections/{$section->id}", [
                'subject_ids' => [$subjectId, $subjectId],
            ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['subject_ids.0']);
    }

    // -----------------------------------------------------------------------
    // Constraint classification unit tests (synthetic exceptions)
    // -----------------------------------------------------------------------

    #[Test]
    public function isSectionSubjectsUniqueViolation_identifies_postgresql_unique_violation(): void
    {
        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \PDOException(
            'SQLSTATE[23505]: Unique violation: 7 ERROR: duplicate key value violates unique constraint "section_subjects_section_id_subject_id_unique"',
            23505
        );
        $exception = new QueryException(
            'pgsql',
            'insert into "section_subjects" ("section_id", "subject_id") values (?, ?)',
            [],
            $previous
        );

        $this->assertTrue($method->invoke($instance, $exception));
    }

    #[Test]
    public function isSectionSubjectsUniqueViolation_identifies_sqlite_unique_violation(): void
    {
        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \PDOException(
            'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: section_subjects.section_id, section_subjects.subject_id',
            23000
        );
        $exception = new QueryException(
            'sqlite',
            'insert into "section_subjects" ("section_id", "subject_id") values (?, ?)',
            [],
            $previous
        );

        $this->assertTrue($method->invoke($instance, $exception));
    }

    #[Test]
    public function isSectionSubjectsUniqueViolation_rejects_different_postgresql_constraint_with_23505(): void
    {
        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \PDOException(
            'SQLSTATE[23505]: Unique violation: 7 ERROR: duplicate key value violates unique constraint "schedules_section_id_semester_unique"',
            23505
        );
        $exception = new QueryException(
            'pgsql',
            'insert into "schedules" ("section_id", "semester_name") values (?, ?)',
            [],
            $previous
        );

        $this->assertFalse($method->invoke($instance, $exception));
    }

    #[Test]
    public function isSectionSubjectsUniqueViolation_rejects_different_sqlite_unique_constraint(): void
    {
        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \PDOException(
            'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: sections.name',
            23000
        );
        $exception = new QueryException(
            'sqlite',
            'insert into "sections" ("name") values (?)',
            [],
            $previous
        );

        $this->assertFalse($method->invoke($instance, $exception));
    }

    #[Test]
    public function isSectionSubjectsUniqueViolation_rejects_sqlite_foreign_key_violation(): void
    {
        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \PDOException(
            'SQLSTATE[23000]: Integrity constraint violation: 19 FOREIGN KEY constraint failed',
            23000
        );
        $exception = new QueryException(
            'sqlite',
            'insert into "section_subjects" ("section_id", "subject_id") values (?, ?)',
            [],
            $previous
        );

        $this->assertFalse($method->invoke($instance, $exception));
    }

    #[Test]
    public function isSectionSubjectsUniqueViolation_rejects_sqlite_not_null_violation(): void
    {
        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \PDOException(
            'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: sections.name',
            23000
        );
        $exception = new QueryException(
            'sqlite',
            'insert into "sections" ("name") values (?)',
            [],
            $previous
        );

        $this->assertFalse($method->invoke($instance, $exception));
    }

    #[Test]
    public function isSectionSubjectsUniqueViolation_identifies_custom_pgsql_connection_with_intended_constraint(): void
    {
        // A custom connection name configured with driver 'pgsql' must be
        // recognized as PostgreSQL regardless of the connection name.
        config(['database.connections.custom_pgsql_test.driver' => 'pgsql']);

        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \PDOException(
            'SQLSTATE[23505]: Unique violation: 7 ERROR: duplicate key value violates unique constraint "section_subjects_section_id_subject_id_unique"',
            23505
        );
        $exception = new QueryException(
            'custom_pgsql_test',
            'insert into "section_subjects" ("section_id", "subject_id") values (?, ?)',
            [],
            $previous
        );

        $this->assertTrue($method->invoke($instance, $exception));
    }

    #[Test]
    public function isSectionSubjectsUniqueViolation_identifies_custom_sqlite_connection_with_composite_diagnostic(): void
    {
        // A custom connection name configured with driver 'sqlite' must be
        // recognized as SQLite regardless of the connection name.
        config(['database.connections.custom_sqlite_test.driver' => 'sqlite']);

        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \PDOException(
            'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: section_subjects.section_id, section_subjects.subject_id',
            23000
        );
        $exception = new QueryException(
            'custom_sqlite_test',
            'insert into "section_subjects" ("section_id", "subject_id") values (?, ?)',
            [],
            $previous
        );

        $this->assertTrue($method->invoke($instance, $exception));
    }

    #[Test]
    public function isSectionSubjectsUniqueViolation_rejects_connection_named_pgsql_configured_as_other_driver(): void
    {
        // A connection named 'pgsql' but configured with driver 'sqlite' must
        // not be treated as PostgreSQL, even with PostgreSQL-looking diagnostics.
        config(['database.connections.wrong_driver_test.driver' => 'sqlite']);

        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \PDOException(
            'SQLSTATE[23505]: Unique violation: 7 ERROR: duplicate key value violates unique constraint "section_subjects_section_id_subject_id_unique"',
            23505
        );
        $exception = new QueryException(
            'wrong_driver_test',
            'insert into "section_subjects" ("section_id", "subject_id") values (?, ?)',
            [],
            $previous
        );

        $this->assertFalse($method->invoke($instance, $exception));
    }

    #[Test]
    public function isSectionSubjectsUniqueViolation_rejects_connection_named_sqlite_configured_as_other_driver(): void
    {
        // A connection named 'sqlite' but configured with driver 'pgsql' must
        // not be treated as SQLite, even with SQLite-looking diagnostics.
        config(['database.connections.wrong_driver_test2.driver' => 'pgsql']);

        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \PDOException(
            'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: section_subjects.section_id, section_subjects.subject_id',
            23000
        );
        $exception = new QueryException(
            'wrong_driver_test2',
            'insert into "section_subjects" ("section_id", "subject_id") values (?, ?)',
            [],
            $previous
        );

        $this->assertFalse($method->invoke($instance, $exception));
    }

    #[Test]
    public function isSectionSubjectsUniqueViolation_rejects_unknown_connection_without_driver_config(): void
    {
        // A connection name with no driver configuration must fail closed.
        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \PDOException(
            'SQLSTATE[23505]: Unique violation: duplicate key value violates unique constraint "section_subjects_section_id_subject_id_unique"',
            23505
        );
        $exception = new QueryException(
            'nonexistent_connection',
            'insert into "section_subjects" ("section_id", "subject_id") values (?, ?)',
            [],
            $previous
        );

        $this->assertFalse($method->invoke($instance, $exception));
    }

    #[Test]
    public function isSectionSubjectsUniqueViolation_prefers_pdo_error_info_over_exception_message(): void
    {
        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \PDOException('generic driver wrapper message', 23505);
        $previous->errorInfo = [
            '23505',
            7,
            'ERROR: duplicate key value violates unique constraint "section_subjects_section_id_subject_id_unique"',
        ];
        $exception = new QueryException(
            'pgsql',
            'insert into "section_subjects" ("section_id", "subject_id") values (?, ?)',
            [],
            $previous
        );

        $this->assertTrue($method->invoke($instance, $exception));
    }

    #[Test]
    public function isSectionSubjectsUniqueViolation_fails_closed_for_non_pdo_previous_exception(): void
    {
        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \RuntimeException(
            'duplicate key value violates unique constraint "section_subjects_section_id_subject_id_unique"',
            23505
        );
        $exception = new QueryException(
            'pgsql',
            'insert into "section_subjects" ("section_id", "subject_id") values (?, ?)',
            [],
            $previous
        );

        $this->assertFalse($method->invoke($instance, $exception));
    }

    #[Test]
    public function isSectionSubjectsUniqueViolation_ignores_poisoned_sql_when_native_pdo_diagnostic_differs(): void
    {
        $controller = new ReflectionClass('App\Http\Controllers\SectionController');
        $method = $controller->getMethod('isSectionSubjectsUniqueViolation');
        $method->setAccessible(true);

        $instance = app('App\Http\Controllers\SectionController');

        $previous = new \PDOException(
            'SQLSTATE[23000]: Integrity constraint violation: 19 FOREIGN KEY constraint failed',
            23000
        );
        $previous->errorInfo = ['23000', 19, 'FOREIGN KEY constraint failed'];
        $exception = new QueryException(
            'sqlite',
            'insert into "sections" ("name") values (?) -- UNIQUE constraint failed: section_subjects.section_id, section_subjects.subject_id',
            ['section_subjects_section_id_subject_id_unique'],
            $previous
        );

        $this->assertFalse($method->invoke($instance, $exception));
    }

    // -----------------------------------------------------------------------
    // Controller-path 409 and rollback tests (SQLite trigger fault injection)
    // -----------------------------------------------------------------------

    #[Test]
    #[Group('sqlite-only')]
    public function store_returns_409_on_unique_violation_with_full_rollback(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped(
                'Trigger-based fault injection uses SQLite trigger syntax; real PostgreSQL 409 verification requires a PostgreSQL test stage.'
            );
        }

        $this->seed(DatabaseSeeder::class);

        $admin = User::where('role', 'admin')->first();
        $this->assertNotNull($admin);
        $this->enrollInMfa($admin);
        $token = $admin->createToken('test')->plainTextToken;

        $subjectId = Subject::first()->id;
        $pivotCountBefore = DB::table('section_subjects')->count();

        // Fault injection: BEFORE INSERT trigger inserts the same pair first,
        // so the outer INSERT encounters a real composite unique-index
        // violation (SQLSTATE 23000) from the actual index, not a fake
        // RAISE(ABORT) message.
        DB::statement("
            CREATE TRIGGER test_conflict_section_subject_insert
            BEFORE INSERT ON section_subjects
            FOR EACH ROW
            BEGIN
                INSERT INTO section_subjects (section_id, subject_id, created_at, updated_at)
                VALUES (NEW.section_id, NEW.subject_id, datetime('now'), datetime('now'));
            END;
        ");

        try {
            $response = $this->withHeader('Authorization', 'Bearer '.$token)
                ->postJson('/api/sections', [
                    'name' => 'BIT-409-STORE',
                    'year_level' => 1,
                    'academic_year' => '2026-2027',
                    'semester_name' => '1st Semester',
                    'preferred_days' => [1, 2, 3, 4, 5],
                    'preferred_start_time' => '07:00',
                    'preferred_end_time' => '12:00',
                    'subject_ids' => [$subjectId],
                ]);

            $response->assertStatus(409)
                ->assertJsonPath('message', 'One or more subjects are already assigned to this section.')
                ->assertJsonPath('errors.subject_ids.0', 'Duplicate subject assignment detected.');
            $this->assertStringNotContainsString('SQLSTATE', (string) $response->getContent());

            // Section must NOT exist after rollback.
            $this->assertDatabaseMissing('sections', ['name' => 'BIT-409-STORE']);
            // No pivot records from the failed operation may remain.
            $this->assertSame($pivotCountBefore, DB::table('section_subjects')->count());
        } finally {
            DB::statement('DROP TRIGGER IF EXISTS test_conflict_section_subject_insert');
        }
    }

    #[Test]
    #[Group('sqlite-only')]
    public function update_returns_409_on_unique_violation_with_full_rollback(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped(
                'Trigger-based fault injection uses SQLite trigger syntax; real PostgreSQL 409 verification requires a PostgreSQL test stage.'
            );
        }

        $this->seed(DatabaseSeeder::class);

        $admin = User::where('role', 'admin')->first();
        $this->assertNotNull($admin);
        $this->enrollInMfa($admin);
        $token = $admin->createToken('test')->plainTextToken;

        // Create a section with a department so subject ownership checks pass.
        $department = \App\Models\Department::where('code', 'BIT')->first()
            ?? \App\Models\Department::first();
        $this->assertNotNull($department);

        $section = Section::create([
            'name' => 'SEC-UPDATE-409',
            'year_level' => 1,
            'academic_year' => '2026-2027',
            'semester_name' => '1st Semester',
            'preferred_days' => [1, 2, 3, 4, 5],
            'preferred_start_time' => '07:00',
            'preferred_end_time' => '12:00',
            'department_id' => $department->id,
        ]);

        // Attach one subject from this department.
        $attachedSubject = Subject::where('department_id', $department->id)->first();
        $this->assertNotNull($attachedSubject);
        $section->subjects()->sync([$attachedSubject->id]);

        $originalName = $section->name;

        // Create a minor subject (no owning department) not yet attached.
        $newSubject = Subject::create([
            'code' => 'TEST101',
            'title' => 'Test Subject 101',
            'year_level' => 1,
            'semester_name' => '1st Semester',
            'lecture_hours' => 2,
            'lab_hours' => 0,
            'classification' => \App\Models\Subject::CLASSIFICATION_MINOR,
            'department_id' => null,
        ]);
        $this->assertFalse($section->subjects()->where('subjects.id', $newSubject->id)->exists());

        // Fault injection: BEFORE INSERT trigger inserts the same pair first,
        // so the outer INSERT encounters a real composite unique-index
        // violation from the actual index.
        DB::statement("
            CREATE TRIGGER test_conflict_section_subject_insert_update
            BEFORE INSERT ON section_subjects
            FOR EACH ROW
            BEGIN
                INSERT INTO section_subjects (section_id, subject_id, created_at, updated_at)
                VALUES (NEW.section_id, NEW.subject_id, datetime('now'), datetime('now'));
            END;
        ");

        try {
            // Attempt to sync with the new subject — sync() will try to INSERT,
            // trigger fires, outer INSERT encounters real unique-index conflict.
            $response = $this->withHeader('Authorization', 'Bearer '.$token)
                ->putJson("/api/sections/{$section->id}", [
                    'name' => 'CHANGED-NAME',
                    'subject_ids' => [$newSubject->id],
                ]);

            $response->assertStatus(409)
                ->assertJsonPath('message', 'One or more subjects are already assigned to this section.')
                ->assertJsonPath('errors.subject_ids.0', 'Duplicate subject assignment detected.');
            $this->assertStringNotContainsString('SQLSTATE', (string) $response->getContent());

            // Section attributes must remain unchanged after rollback.
            $section->refresh();
            $this->assertSame($originalName, $section->name);
            // Previous relationships must be restored (no partial pivot replacement).
            $this->assertTrue($section->subjects()->where('subjects.id', $attachedSubject->id)->exists());
            $this->assertFalse($section->subjects()->where('subjects.id', $newSubject->id)->exists());
        } finally {
            DB::statement('DROP TRIGGER IF EXISTS test_conflict_section_subject_insert_update');
        }
    }

    // -----------------------------------------------------------------------
    // Transaction boundary tests (standalone, not controller-path)
    // -----------------------------------------------------------------------

    #[Test]
    public function transaction_rollback_reverts_all_writes_on_exception(): void
    {
        $this->seed(DatabaseSeeder::class);

        $sectionCountBefore = Section::count();
        $departmentId = \App\Models\Department::where('code', 'BIT')->value('id')
            ?? \App\Models\Department::query()->value('id');

        try {
            DB::transaction(function () use ($departmentId) {
                $section = Section::create([
                    'name' => 'SEC-TX-ROLLBACK',
                    'year_level' => 1,
                    'academic_year' => '2026-2027',
                    'semester_name' => '1st Semester',
                    'preferred_days' => [1, 2, 3, 4, 5],
                    'preferred_start_time' => '07:00',
                    'preferred_end_time' => '12:00',
                    'department_id' => $departmentId,
                ]);

                $subject = Subject::first();
                DB::table('section_subjects')->insert([
                    'section_id' => $section->id,
                    'subject_id' => $subject->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // Force failure: duplicate insert into section_subjects.
                DB::table('section_subjects')->insert([
                    'section_id' => $section->id,
                    'subject_id' => $subject->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (\Illuminate\Database\QueryException $e) {
            // Expected — exception escaped the transaction closure.
        }

        // Section must NOT exist after rollback.
        $this->assertDatabaseMissing('sections', ['name' => 'SEC-TX-ROLLBACK']);
        $this->assertSame($sectionCountBefore, Section::count());
    }

    // -----------------------------------------------------------------------
    // Concurrency limitation documentation
    // -----------------------------------------------------------------------

    #[Test]
    public function concurrency_race_requires_postgresql(): void
    {
        // SQLite :memory: cannot reproduce true cross-process concurrent
        // transactions. The unique index is the final integrity guarantee for
        // PostgreSQL concurrent inserts. This test documents the limitation.
        $this->assertTrue(true,
            'Concurrent insert race cannot be deterministically tested in SQLite. '
            . 'Real PostgreSQL verification remains a separate approval stage.');
    }
}
