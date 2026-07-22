<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDetectionColumnsToInspectionImagesTable extends Migration
{
    public function up()
    {
        // Force schema rebuild for this table
        Schema::dropIfExists('inspection_images');

        Schema::create('inspection_images', function (Blueprint $table) {
            $table->id();
            $table->integer('vessel_id');
            $table->string('vessel_name', 255)->nullable();  // ADDED
            $table->string('inspection_id', 50);
            $table->string('image_name')->nullable();
            $table->longText('image_data');
            $table->string('image_mime_type');
            $table->bigInteger('image_size');
            $table->string('inspection_type')->nullable();
            $table->string('inspection_location')->nullable();
            $table->string('inspector_name')->nullable();
            $table->text('remarks')->nullable();
            $table->string('detection_status', 20)->nullable();
            $table->decimal('detection_confidence', 5, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('inspection_date');
            $table->timestamps();

            $table->index('vessel_id');
            $table->index('inspection_id');
            $table->index('is_active');
        });
    }

    public function down()
    {
        if (Schema::hasTable('tb_inspection_images')) {
            Schema::table('tb_inspection_images', function (Blueprint $table) {
                if (Schema::hasColumn('tb_inspection_images', 'detection_status')) {
                    $table->dropColumn('detection_status');
                }
                if (Schema::hasColumn('tb_inspection_images', 'detection_confidence')) {
                    $table->dropColumn('detection_confidence');
                }
                if (Schema::hasColumn('tb_inspection_images', 'vessel_name')) {  // ADDED
                    $table->dropColumn('vessel_name');
                }
            });
        }
    }
}
