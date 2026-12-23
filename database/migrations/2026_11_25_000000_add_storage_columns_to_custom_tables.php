<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hybrid storage Stage B (block 1): per-table storage metadata on custom_tables.
 *
 *  - storage_mode       : read source of the single-valued columns: 'json' | 'physical'
 *  - storage_state      : conversion phase (02 §15.7): 'json', 'provisioned', 'dualwrite',
 *                         'backfilling', 'verifying', 'awaiting_confirmation', 'physical_read',
 *                         'cleaning', 'cleaned', 'failed'
 *  - storage_generation : incremented on every change of read source or write target (§11.4)
 *
 * Every existing and every new table is 'json' / 'json' / 0: storage behaviour does not change.
 * Columns, not keys in custom_tables.options (O-3): the table form rewrites options, and a
 * state transition must be a compare-and-set on its own columns.
 * Idempotent: each column is added only when missing; down() drops only these three columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('custom_tables')) {
            return;
        }

        if (!Schema::hasColumn('custom_tables', 'storage_mode')) {
            // Tables of 8.0 that are there already: 8.0 ran on this database before, and a backup of an older version was
            // imported over it. The records of the earlier update are cleared: the conversions done, and the browsers
            // remembered for the 2-step verification (a user enters a code once more). Before the column is added: with the
            // column there this is not looked at again.
            foreach (['custom_table_storage_pending_rows', 'custom_table_storage_runs', 'custom_table_storage_transitions', 'login_2factor_devices'] as $name) {
                if (Schema::hasTable($name)) {
                    DB::table($name)->delete();
                }
            }
            Schema::table('custom_tables', function (Blueprint $table) {
                $table->string('storage_mode', 16)->default('json');
            });
        }
        if (!Schema::hasColumn('custom_tables', 'storage_state')) {
            Schema::table('custom_tables', function (Blueprint $table) {
                $table->string('storage_state', 32)->default('json');
            });
        }
        if (!Schema::hasColumn('custom_tables', 'storage_generation')) {
            Schema::table('custom_tables', function (Blueprint $table) {
                $table->unsignedInteger('storage_generation')->default(0);
            });
        }

        // the answer of TableStorage::installed() kept for this request is out of date now (ISS00064 H-16)
        \Exceedone\Exment\Services\Storage\TableStorage::forgetInstalled();
    }

    public function down(): void
    {
        if (!Schema::hasTable('custom_tables')) {
            return;
        }
        $this->assertEveryTableIsJson();

        foreach (['storage_generation', 'storage_state', 'storage_mode'] as $column) {
            if (Schema::hasColumn('custom_tables', $column)) {
                Schema::table('custom_tables', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }

    /**
     * A table that is not plain JSON keeps typed columns (pcol_*) and value_original that these
     * migrations know nothing about: rolling back would leave them behind, and the metadata that says
     * where the values are would be gone (ISS00064 H-10). Stops before anything is dropped.
     */
    private function assertEveryTableIsJson(): void
    {
        if (!Schema::hasTable('custom_tables') || !Schema::hasColumn('custom_tables', 'storage_state') || !Schema::hasColumn('custom_tables', 'storage_mode')) {
            return;
        }
        $ids = DB::table('custom_tables')
            ->where(function ($query) {
                $query->where('storage_state', '<>', 'json')->orWhere('storage_mode', '<>', 'json');
            })
            ->pluck('id')->all();
        if (count($ids) > 0) {
            throw new \RuntimeException('rollback refused: tables in storage conversion (custom_tables.id ' . implode(', ', $ids) . '); return them to JSON first (storage_conversion screen: rollback, cancel, cleanup, deprovision)');
        }
    }
};
