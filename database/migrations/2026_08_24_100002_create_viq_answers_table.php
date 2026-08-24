<?php

/**
 * VIQ answers, one row per (vessel, question) submission.
 *
 * The partial unique index viq_answers_open_unique enforces the real business
 * rule: a vessel may accumulate any number of historical/closed answers for a
 * question, but only ONE may be open at a time. A plain unique constraint
 * cannot express that.
 *
 * Guarded with hasTable because db_swan is shared with the portal app and both
 * apps write to the same `migrations` table.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('viq_answers')) {
            Schema::create('viq_answers', function (Blueprint $table) {
                $table->id();
                $table->string('vessel_name', 255);
                $table->string('question_id', 20);
                $table->string('answer', 50);
                $table->text('remarks')->nullable();
                $table->string('answered_by_pic', 120);
                $table->string('answered_by_user', 255);
                $table->timestamp('answered_at');
                $table->string('status', 20)->default('open');
                $table->string('upload_batch_id', 36)->nullable();
                $table->timestamps();

                $table->index(['vessel_name', 'status']);
                $table->index(['vessel_name', 'question_id']);
                $table->index('upload_batch_id');
            });
        }

        // Partial unique index -- not expressible through the Blueprint, so it
        // is raw. The plan called for checking pg_indexes; Schema::getIndexes()
        // is the same check but also works on the sqlite connection the test
        // suite uses (phpunit.xml sets DB_CONNECTION=sqlite), and both engines
        // accept this CREATE INDEX syntax verbatim.
        if (! $this->hasIndex('viq_answers', 'viq_answers_open_unique')) {
            DB::statement(
                "CREATE UNIQUE INDEX viq_answers_open_unique
                 ON viq_answers (vessel_name, question_id)
                 WHERE status = 'open'"
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('viq_answers') && $this->hasIndex('viq_answers', 'viq_answers_open_unique')) {
            DB::statement('DROP INDEX viq_answers_open_unique');
        }

        Schema::dropIfExists('viq_answers');
    }

    private function hasIndex(string $table, string $index): bool
    {
        if (! Schema::hasTable($table)) {
            return false;
        }

        foreach (Schema::getIndexes($table) as $definition) {
            if ($definition['name'] === $index) {
                return true;
            }
        }

        return false;
    }
};
