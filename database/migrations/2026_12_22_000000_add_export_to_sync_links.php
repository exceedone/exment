<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The export of the data sync: where a link came from (import, export), what was sent last (its
 * hash: the same values are not sent again) and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sync_links') || Schema::hasColumn('sync_links', 'export_hash')) {
            return;
        }
        Schema::table('sync_links', function (Blueprint $table) {
            $table->string('direction', 16)->default('import');
            $table->string('export_hash', 64)->nullable();
            $table->timestamp('exported_at')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('sync_links', 'export_hash')) {
            return;
        }
        Schema::table('sync_links', function (Blueprint $table) {
            $table->dropColumn(['direction', 'export_hash', 'exported_at']);
        });
    }
};
