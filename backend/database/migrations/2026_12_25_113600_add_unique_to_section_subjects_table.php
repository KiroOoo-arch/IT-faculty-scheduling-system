<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add a composite unique index on (section_id, subject_id) so that no
     * section can be assigned the same subject more than once at the
     * database level.
     *
     * This is the final authority against duplicate pivot rows: Laravel's
     * BelongsToMany::sync()/attach() do not start a transaction, do not lock
     * rows, and perform no uniqueness pre-check. Concurrent requests or direct
     * SQL inserts can therefore create duplicate (section_id, subject_id) rows
     * without this constraint.
     *
     * Fail-safe: before adding the index, this migration inspects the existing
     * data and aborts with a clear exception if any duplicate pairs are found.
     * No rows are deleted, merged, or modified automatically.
     */
    public function up(): void
    {
        $duplicateCount = DB::table('section_subjects')
            ->fromSub(function ($query) {
                $query->select('section_id', 'subject_id')
                    ->from('section_subjects')
                    ->groupBy('section_id', 'subject_id')
                    ->havingRaw('count(*) > 1');
            }, 'dup_groups')
            ->count();

        if ($duplicateCount > 0) {
            throw new \Exception(
                "Cannot add unique index on section_subjects(section_id, subject_id): "
                . "$duplicateCount duplicate group(s) found. "
                . "Reconcile duplicates manually (delete excess rows, keeping one "
                . "per section_id/subject_id pair) before re-running this migration."
            );
        }

        Schema::table('section_subjects', function (Blueprint $table) {
            $table->unique(['section_id', 'subject_id'], 'section_subjects_section_id_subject_id_unique');
        });
    }

    /**
     * Reverse the migration: drop only the composite unique index.
     * No data is deleted or modified.
     */
    public function down(): void
    {
        Schema::table('section_subjects', function (Blueprint $table) {
            $table->dropUnique('section_subjects_section_id_subject_id_unique');
        });
    }
};
