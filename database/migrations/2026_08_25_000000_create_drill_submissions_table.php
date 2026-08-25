<?php

/**
 * SIRE Readiness Drill submissions -- one row per completed practice quiz
 * (crew picks a rank, answers a 10-question sample from the client-bundled
 * question bank, and submits the score). This table stores results only;
 * the questions themselves never touch the server.
 *
 * Guarded with hasTable because db_swan is shared with the portal app and
 * both apps write to the same `migrations` table.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('drill_submissions')) {
            return;
        }

        Schema::create('drill_submissions', function (Blueprint $table) {
            $table->id();
            $table->string('vessel_name', 255);
            $table->string('rank', 120);
            $table->string('submitted_by', 255);
            $table->string('email', 255)->nullable();
            $table->integer('score');
            $table->integer('total');
            $table->integer('percentage');
            $table->json('answers');
            $table->timestamp('submitted_date');
            $table->timestamps();

            $table->index(['vessel_name', 'submitted_date']);
            $table->index('submitted_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drill_submissions');
    }
};
