<?php

/**
 * GUARDED 2026-08-24.
 *
 * inspection_images.vessel_name is also added by
 * 2026_05_04_084208_add_detection_columns_to_inspection_images_table.php, and
 * it already exists in the live shared database. Unguarded, whichever of the
 * two ran second would abort with "column already exists". Both are now
 * hasColumn-guarded, so either order is safe and re-running is a no-op.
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
        if (! Schema::hasTable('inspection_images')) {
            return;
        }

        if (Schema::hasColumn('inspection_images', 'vessel_name')) {
            return;
        }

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
        if (! Schema::hasTable('inspection_images')) {
            return;
        }

        if (! Schema::hasColumn('inspection_images', 'vessel_name')) {
            return;
        }

        Schema::table('inspection_images', function (Blueprint $table) {
            $table->dropColumn('vessel_name');
        });
    }
};
