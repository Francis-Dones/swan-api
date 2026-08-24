<?php

/**
 * NEUTRALISED 2026-08-24.
 *
 * This migration previously did Schema::dropIfExists('inspection_images')
 * followed by Schema::create(...) -- "force schema rebuild". On this project
 * that is a data-loss bomb: db_swan is shared with the portal app at
 * C:\xampp\htdocs\swan-sire-portal, inspection_images holds live rows, and any
 * migrate:fresh / migrate:refresh / fresh deploy would have silently destroyed
 * the table. (The re-create also introduced the NOT NULL on image_mime_type,
 * image_size and inspection_date that the original create migration did not
 * have.)
 *
 * The body is now what the filename always claimed: purely additive, guarded
 * ALTERs that add the three detection-era columns if they are missing.
 *
 * The filename is a key in the shared `migrations` table (row id 8/9) --
 * do not rename this file.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDetectionColumnsToInspectionImagesTable extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('inspection_images')) {
            return;
        }

        Schema::table('inspection_images', function (Blueprint $table) {
            if (! Schema::hasColumn('inspection_images', 'vessel_name')) {
                $table->string('vessel_name', 255)->nullable();
            }

            if (! Schema::hasColumn('inspection_images', 'detection_status')) {
                $table->string('detection_status', 20)->nullable();
            }

            if (! Schema::hasColumn('inspection_images', 'detection_confidence')) {
                $table->decimal('detection_confidence', 5, 2)->nullable();
            }
        });
    }

    public function down()
    {
        // down() previously targeted 'tb_inspection_images', a table that does
        // not exist, so it was a silent no-op. It now targets the real table
        // and drops only the three columns this migration adds.
        if (! Schema::hasTable('inspection_images')) {
            return;
        }

        Schema::table('inspection_images', function (Blueprint $table) {
            $drop = [];

            foreach (['detection_status', 'detection_confidence', 'vessel_name'] as $column) {
                if (Schema::hasColumn('inspection_images', $column)) {
                    $drop[] = $column;
                }
            }

            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
}
