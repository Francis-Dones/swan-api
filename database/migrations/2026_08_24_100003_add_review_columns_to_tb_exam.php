<?php

/**
 * Review workflow columns on tb_exam.
 *
 * tb_exam holds live data (28 rows at time of writing) and is shared with the
 * portal app, so every column and index here is individually guarded and
 * purely additive. Nothing existing is altered or dropped.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'tb_exam';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            if (! Schema::hasColumn(self::TABLE, 'upload_batch_id')) {
                $table->string('upload_batch_id', 36)->nullable();
            }

            if (! Schema::hasColumn(self::TABLE, 'review_status')) {
                $table->string('review_status', 20)->default('pending');
            }

            if (! Schema::hasColumn(self::TABLE, 'reviewed_by')) {
                $table->string('reviewed_by', 255)->nullable();
            }

            if (! Schema::hasColumn(self::TABLE, 'reviewed_at')) {
                $table->timestamp('reviewed_at')->nullable();
            }

            if (! Schema::hasColumn(self::TABLE, 'review_remarks')) {
                $table->text('review_remarks')->nullable();
            }
        });

        // Indexes are added in a second pass: a column created in the pass
        // above is only guaranteed to exist once that Schema::table() call has
        // committed, so hasColumn() inside the same closure could still be
        // false for a freshly queued column.
        Schema::table(self::TABLE, function (Blueprint $table) {
            if (Schema::hasColumn(self::TABLE, 'upload_batch_id')
                && ! $this->hasIndex('tb_exam_upload_batch_id_index')) {
                $table->index('upload_batch_id');
            }

            if (Schema::hasColumn(self::TABLE, 'review_status')
                && ! $this->hasIndex('tb_exam_review_status_index')) {
                $table->index('review_status');
            }

            if (Schema::hasColumn(self::TABLE, 'vessel_name')
                && ! $this->hasIndex('tb_exam_vessel_name_index')) {
                $table->index('vessel_name');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            foreach (['tb_exam_upload_batch_id_index', 'tb_exam_review_status_index'] as $index) {
                if ($this->hasIndex($index)) {
                    $table->dropIndex($index);
                }
            }

            // tb_exam_vessel_name_index is intentionally left in place: it is
            // useful on its own and dropping it is not this migration's job to
            // reverse safely if something else came to depend on it.

            $drop = [];

            foreach (['upload_batch_id', 'review_status', 'reviewed_by', 'reviewed_at', 'review_remarks'] as $column) {
                if (Schema::hasColumn(self::TABLE, $column)) {
                    $drop[] = $column;
                }
            }

            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }

    private function hasIndex(string $index): bool
    {
        foreach (Schema::getIndexes(self::TABLE) as $definition) {
            if ($definition['name'] === $index) {
                return true;
            }
        }

        return false;
    }
};
