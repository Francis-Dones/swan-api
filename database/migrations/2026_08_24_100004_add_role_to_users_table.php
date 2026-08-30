<?php

/**
 * users.role -- the authorisation column.
 *
 * The live db_swan already has this column (varchar(255) NOT NULL default
 * 'user'; see database/schema-snapshot-2026-08-24.txt), added out-of-band and
 * never captured in a migration. This migration is the missing capture: it is
 * guarded with hasColumn so it is a no-op against the live shared database, but
 * creates the column on any environment that does not have it yet -- in
 * particular the SQLite database the test suite builds from scratch, whose
 * authorisation tests need it.
 *
 * role === 'admin' is a SHORE/reviewer account (unrestricted vessel access);
 * role === 'developer' is the owner/dev account (superset of shore, plus
 * module-settings control); every other value is CREW, scoped to its own
 * users.vessel_name.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'users';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! Schema::hasColumn(self::TABLE, 'role')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->string('role', 255)->default('user');
            });
        }
    }

    public function down(): void
    {
        // Intentionally not dropped: the live database predates this migration
        // and relies on the column. Dropping it would break authorisation on
        // any environment where it was created out-of-band.
    }
};
