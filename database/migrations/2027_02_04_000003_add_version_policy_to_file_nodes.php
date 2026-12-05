<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The policy of the thinning of the versions of a folder of the file server (ISS02982, stage
     * 2a): inherit (null), keep all, or its own; the nearest folder above a file decides.
     */
    public function up(): void
    {
        if (!Schema::hasTable('file_nodes') || Schema::hasColumn('file_nodes', 'version_policy')) {
            return;
        }
        Schema::table('file_nodes', function (Blueprint $table) {
            $table->text('version_policy')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('file_nodes') && Schema::hasColumn('file_nodes', 'version_policy')) {
            Schema::table('file_nodes', function (Blueprint $table) {
                $table->dropColumn('version_policy');
            });
        }
    }
};
