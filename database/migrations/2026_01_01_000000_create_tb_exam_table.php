<?php
// database/migrations/2026_01_01_000000_create_tb_exam_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateTbExamTable extends Migration
{
    public function up()
    {
        Schema::create('tb_exam', function (Blueprint $table) {
            $table->id();
            $table->string('exam_id')->unique();
            $table->string('vessel_name');
            $table->string('person_in_charge');
            $table->timestamp('submitted_date')->nullable();
            $table->string('submitted_by');
            $table->string('email');
            $table->json('answers'); // stores array of answers
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('tb_exam');
    }
}