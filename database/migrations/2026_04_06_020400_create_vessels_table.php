<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Create the main table (without trigger first)
        Schema::create('inspection_images', function (Blueprint $table) {
            $table->id();
            $table->integer('vessel_id');
            $table->string('inspection_id', 50);
            $table->string('image_name', 255);
            $table->longText('image_data');
            $table->string('image_mime_type', 100)->nullable();
            $table->integer('image_size')->nullable();
            $table->string('inspection_type', 100)->nullable();
            $table->string('inspection_location', 255)->nullable();
            $table->string('inspector_name', 150)->nullable();
            $table->timestamp('inspection_date')->useCurrent();
            $table->boolean('is_active')->default(true);
            $table->text('remarks')->nullable();
            $table->timestamps();
            
            // Indexes
            $table->index('vessel_id');
            $table->index('inspection_id');
            $table->index('inspection_date');
            $table->index('is_active');
            $table->index(['vessel_id', 'inspection_date']);
            $table->index(['inspection_id', 'is_active']);
            $table->index(['vessel_id', 'is_active']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inspection_images');
    }
};