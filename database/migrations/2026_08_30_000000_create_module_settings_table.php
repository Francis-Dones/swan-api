<?php

/**
 * Per-vessel mobile module on/off switches (VIQ questionnaire, Vessel
 * Photos, SIRE Readiness Drill). A vessel with no row for a module is
 * enabled by default -- absence never means "off". See
 * App\Models\ModuleSetting and App\Http\Controllers\API\ModuleSettingController.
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
        if (Schema::hasTable('module_settings')) {
            return;
        }

        Schema::create('module_settings', function (Blueprint $table) {
            $table->id();
            $table->string('vessel_name', 255)->index();
            $table->string('module', 40);
            $table->boolean('is_enabled')->default(true);
            $table->string('updated_by', 255)->nullable();
            $table->timestamps();

            $table->unique(['vessel_name', 'module']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('module_settings');
    }
};
