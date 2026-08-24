<?php

/**
 * VIQ question bank.
 *
 * Mirrors the hardcoded `_allQ` list in the Flutter app
 * (swan_app/lib/view/dashboard_page.dart). The canonical extract lives at
 * database/data/viq_questions.json and is loaded by ViqQuestionSeeder.
 *
 * Guarded with hasTable because db_swan is shared with the portal app and both
 * apps write to the same `migrations` table.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('viq_questions')) {
            return;
        }

        Schema::create('viq_questions', function (Blueprint $table) {
            $table->id();
            $table->string('question_id', 20)->unique();
            $table->string('category', 120);
            $table->longText('text');
            $table->string('section', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('category');
            $table->index('is_active');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('viq_questions');
    }
};
