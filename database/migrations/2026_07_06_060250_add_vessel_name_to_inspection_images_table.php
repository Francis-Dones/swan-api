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
        Schema::table('inspection_images', function (Blueprint $table) {
            // Add vessel_name column after vessel_id
            $table->string('vessel_name', 255)->nullable()->after('vessel_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inspection_images', function (Blueprint $table) {
            $table->dropColumn('vessel_name');
        });
    }
};
