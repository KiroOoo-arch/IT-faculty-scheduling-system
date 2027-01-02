<?php

namespace Tests\Feature;

use App\Models\Section;
use App\Models\Subject;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * R-002 Phase 2 — migration lifecycle for section_subjects unique index.
 *
 * Executes the actual migration implementation (not a test-only copy) to
 * verify up()/down() behavior, unique index creation, duplicate preflight,
 * and data preservation.
 */
#[Group('sqlite-only')]
class SectionSubjectMigrationLifecycleTest extends TestCase
{
    // No RefreshDatabase: we manage the schema manually for lifecycle testing.

    protected function setUp(): void
    {
        parent::setUp();

        // Guard against running manual table create/drop lifecycle tests on
        // PostgreSQL (e.g. default phpunit.xml) where full schema tables exist
        // and sqlite_master / PRAGMA table_info are unsupported.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped(
                'SectionSubjectMigrationLifecycleTest requires an isolated SQLite :memory: connection.'
            );
        }

        Schema::create('sections', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('subjects', function (Blueprint $table) {
            $table->id();
            $table->string('code');
            $table->timestamps();
        });

        Schema::create('section_subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('section_id')->constrained()->onDelete('cascade');
            $table->foreignId('subject_id')->constrained()->onDelete('cascade');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            Schema::dropIfExists('section_subjects');
            Schema::dropIfExists('subjects');
            Schema::dropIfExists('sections');
        }
        parent::tearDown();
    }

    private function runMigrationUp(): void
    {
        $migration = include database_path(
            'migrations/2026_12_25_113600_add_unique_to_section_subjects_table.php'
        );
        $migration->up();
    }

    private function runMigrationDown(): void
    {
        $migration = include database_path(
            'migrations/2026_12_25_113600_add_unique_to_section_subjects_table.php'
        );
        $migration->down();
    }

    private function indexExists(string $name): bool
    {
        return DB::table('sqlite_master')
            ->where('type', 'index')
            ->where('tbl_name', 'section_subjects')
            ->where('name', $name)
            ->exists();
    }

    private function insertUniquePairs(array $pairs): void
    {
        foreach ($pairs as [$sectionId, $subjectId]) {
            DB::table('section_subjects')->insert([
                'section_id' => $sectionId,
                'subject_id' => $subjectId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    #[Test]
    public function migration_up_creates_unique_index_on_section_subjects(): void
    {
        $s1 = Section::create(['name' => 'SEC-A']);
        $s2 = Section::create(['name' => 'SEC-B']);
        $sub1 = Subject::create(['code' => 'MATH101']);
        $sub2 = Subject::create(['code' => 'PHYS101']);

        $this->insertUniquePairs([
            [$s1->id, $sub1->id],
            [$s1->id, $sub2->id],
            [$s2->id, $sub1->id],
        ]);

        $this->runMigrationUp();

        $this->assertTrue($this->indexExists('section_subjects_section_id_subject_id_unique'),
            'Unique index section_subjects_section_id_subject_id_unique must exist after migration up().');
        $this->assertSame(3, DB::table('section_subjects')->count());
    }

    #[Test]
    public function migration_up_rejects_duplicate_pair_after_index_created(): void
    {
        $s1 = Section::create(['name' => 'SEC-A']);
        $sub1 = Subject::create(['code' => 'MATH101']);

        $this->insertUniquePairs([[$s1->id, $sub1->id]]);

        $this->runMigrationUp();

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('section_subjects')->insert([
            'section_id' => $s1->id,
            'subject_id' => $sub1->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function migration_up_fails_safely_when_duplicate_pairs_exist_before_migration(): void
    {
        $s1 = Section::create(['name' => 'SEC-A']);
        $sub1 = Subject::create(['code' => 'MATH101']);

        DB::table('section_subjects')->insert([
            'section_id' => $s1->id, 'subject_id' => $sub1->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('section_subjects')->insert([
            'section_id' => $s1->id, 'subject_id' => $sub1->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $rowCountBefore = DB::table('section_subjects')->count();
        $this->assertSame(2, $rowCountBefore);

        $exceptionThrown = false;
        try {
            $this->runMigrationUp();
        } catch (\Exception $e) {
            $exceptionThrown = true;
            $this->assertStringContainsString(
                '1 duplicate group(s) found',
                $e->getMessage(),
                'Migration exception must report the duplicate group count.'
            );
        }
        $this->assertTrue($exceptionThrown, 'Migration up() must throw when duplicate pairs exist.');

        // All original rows preserved (no deletion, merge, or repair).
        $rowCountAfter = DB::table('section_subjects')->count();
        $this->assertSame(2, $rowCountAfter, 'All original rows must be preserved when preflight fails.');
        $this->assertFalse($this->indexExists('section_subjects_section_id_subject_id_unique'),
            'Unique index must NOT be created when preflight fails.');
    }

    #[Test]
    public function migration_preflight_reports_accurate_duplicate_group_count(): void
    {
        $s1 = Section::create(['name' => 'SEC-A']);
        $s2 = Section::create(['name' => 'SEC-B']);
        $sub1 = Subject::create(['code' => 'MATH101']);
        $sub2 = Subject::create(['code' => 'PHYS101']);

        // Group 1: section s1 + subject sub1 appears 3 times
        DB::table('section_subjects')->insert([
            'section_id' => $s1->id, 'subject_id' => $sub1->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('section_subjects')->insert([
            'section_id' => $s1->id, 'subject_id' => $sub1->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('section_subjects')->insert([
            'section_id' => $s1->id, 'subject_id' => $sub1->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Group 2: section s2 + subject sub2 appears 2 times
        DB::table('section_subjects')->insert([
            'section_id' => $s2->id, 'subject_id' => $sub2->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('section_subjects')->insert([
            'section_id' => $s2->id, 'subject_id' => $sub2->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Two legitimate pairs (no duplicates)
        DB::table('section_subjects')->insert([
            'section_id' => $s1->id, 'subject_id' => $sub2->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('section_subjects')->insert([
            'section_id' => $s2->id, 'subject_id' => $sub1->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $exceptionThrown = false;
        try {
            $this->runMigrationUp();
        } catch (\Exception $e) {
            $exceptionThrown = true;
            $this->assertStringContainsString(
                '2 duplicate group(s) found',
                $e->getMessage(),
                'Migration exception must report exactly 2 duplicate groups.'
            );
        }
        $this->assertTrue($exceptionThrown, 'Migration up() must throw when duplicate pairs exist.');

        // All original rows preserved (no deletion, merge, or repair).
        $this->assertSame(7, DB::table('section_subjects')->count());
        $this->assertFalse($this->indexExists('section_subjects_section_id_subject_id_unique'),
            'Unique index must NOT be created when preflight fails.');
    }

    #[Test]
    public function migration_down_removes_only_the_unique_index(): void
    {
        $s1 = Section::create(['name' => 'SEC-A']);
        $sub1 = Subject::create(['code' => 'MATH101']);
        $sub2 = Subject::create(['code' => 'PHYS101']);

        $this->insertUniquePairs([
            [$s1->id, $sub1->id],
            [$s1->id, $sub2->id],
        ]);

        $this->runMigrationUp();
        $this->assertTrue($this->indexExists('section_subjects_section_id_subject_id_unique'));

        $this->runMigrationDown();

        $this->assertFalse($this->indexExists('section_subjects_section_id_subject_id_unique'),
            'Unique index must be removed after migration down().');
        $this->assertSame(2, DB::table('section_subjects')->count());
        $columns = DB::select('PRAGMA table_info(section_subjects)');
        $columnNames = array_map(fn($c) => $c->name, $columns);
        $this->assertContains('id', $columnNames);
        $this->assertContains('section_id', $columnNames);
        $this->assertContains('subject_id', $columnNames);
        $this->assertContains('created_at', $columnNames);
        $this->assertContains('updated_at', $columnNames);
    }

    #[Test]
    public function migration_allows_distinct_subjects_in_same_section_after_up(): void
    {
        $s1 = Section::create(['name' => 'SEC-A']);
        $sub1 = Subject::create(['code' => 'MATH101']);
        $sub2 = Subject::create(['code' => 'PHYS101']);

        $this->runMigrationUp();

        DB::table('section_subjects')->insert([
            'section_id' => $s1->id, 'subject_id' => $sub1->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('section_subjects')->insert([
            'section_id' => $s1->id, 'subject_id' => $sub2->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(2, DB::table('section_subjects')->count());
    }

    #[Test]
    public function migration_allows_same_subject_in_different_sections_after_up(): void
    {
        $s1 = Section::create(['name' => 'SEC-A']);
        $s2 = Section::create(['name' => 'SEC-B']);
        $sub1 = Subject::create(['code' => 'MATH101']);

        $this->runMigrationUp();

        DB::table('section_subjects')->insert([
            'section_id' => $s1->id, 'subject_id' => $sub1->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('section_subjects')->insert([
            'section_id' => $s2->id, 'subject_id' => $sub1->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(2, DB::table('section_subjects')->count());
    }
}
