<?php
// database/migrations/xxxx_xx_xx_xxxxxx_add_token_columns_to_users_table.php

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
        Schema::table('users', function (Blueprint $table) {
            // Add token columns if they don't exist
            if (!Schema::hasColumn('users', 'token')) {
                $table->string('token')->nullable()->after('password');
            }
            
            if (!Schema::hasColumn('users', 'token_type')) {
                $table->string('token_type')->nullable()->default('Bearer')->after('token');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['token', 'token_type']);
        });
    }
};