<?php

/**
 * Relax the NOT NULL constraints that the (now neutralised) 2026_05_04
 * "force schema rebuild" migration introduced on inspection_images.
 *
 * The original create migration (2026_04_06_020400) had image_mime_type and
 * image_size nullable and inspection_date defaulted to CURRENT_TIMESTAMP. The
 * rebuild made all three NOT NULL with no default, which is why
 * InspectionImageController::storeBase64Image currently fails on insert -- it
 * writes the key 'mime_type' instead of 'image_mime_type', so the column is
 * never supplied.
 *
 * Every change is guarded on the column existing AND currently being NOT NULL,
 * so this is a strict no-op on a database where the columns are already
 * nullable. Nothing is dropped and no type is widened or narrowed: each
 * ->change() restates the column's exact live type.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'inspection_images';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            if ($this->isNotNull('image_mime_type')) {
                $table->string('image_mime_type', 255)->nullable()->change();
            }

            if ($this->isNotNull('image_size')) {
                $table->bigInteger('image_size')->nullable()->change();
            }

            if ($this->isNotNull('inspection_date')) {
                $table->timestamp('inspection_date')->nullable()->change();
            }
        });
    }

    /**
     * Reverse the migrations.
     *
     * NOT NULL is only restored for a column that currently holds no NULLs --
     * otherwise the ALTER would abort and take the whole rollback with it.
     */
    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            if ($this->canRestoreNotNull('image_mime_type')) {
                $table->string('image_mime_type', 255)->nullable(false)->change();
            }

            if ($this->canRestoreNotNull('image_size')) {
                $table->bigInteger('image_size')->nullable(false)->change();
            }

            if ($this->canRestoreNotNull('inspection_date')) {
                $table->timestamp('inspection_date')->nullable(false)->change();
            }
        });
    }

    /**
     * True when the column exists and is currently NOT NULL.
     */
    private function isNotNull(string $column): bool
    {
        foreach (Schema::getColumns(self::TABLE) as $definition) {
            if ($definition['name'] === $column) {
                return $definition['nullable'] === false;
            }
        }

        return false;
    }

    /**
     * True when the column exists, is currently nullable, and holds no NULLs.
     */
    private function canRestoreNotNull(string $column): bool
    {
        if (! Schema::hasColumn(self::TABLE, $column) || $this->isNotNull($column)) {
            return false;
        }

        return ! DB::table(self::TABLE)->whereNull($column)->exists();
    }
};
