<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The export of the data sync: what was sent last, as it is shown (the values of secret columns
 * masked), to show the fields before and after the next time.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sync_links') || Schema::hasColumn('sync_links', 'export_values')) {
            return;
        }
        Schema::table('sync_links', function (Blueprint $table) {
            $table->text('export_values')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('sync_links', 'export_values')) {
            Schema::table('sync_links', function (Blueprint $table) {
                $table->dropColumn('export_values');
            });
        }
    }
};
