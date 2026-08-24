<?php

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
        Schema::create('drill_questions', function (Blueprint $table) {
            $table->id();

            // SIRE Question Information
            $table->string('question_no')->nullable();
            $table->text('question');
            $table->string('category')->nullable();
            $table->string('person_in_charge')->nullable();
            $table->string('sms_reference')->nullable();

            // Multiple Choice
            $table->text('option_a');
            $table->text('option_b');
            $table->text('option_c')->nullable();
            $table->text('option_d')->nullable();

            // Correct Answer
            $table->enum('correct_answer', ['A', 'B', 'C', 'D']);

            // Explanation / Remarks
            $table->text('remarks')->nullable();

            // Difficulty
            $table->enum('difficulty', ['Easy', 'Medium', 'Hard'])
                  ->default('Medium');

            // Active / Inactive
            $table->boolean('is_active')->default(true);

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('drill_questions');
    }
};
