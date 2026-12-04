<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The policy of the thinning of the versions of a workspace of the file server (ISS02982):
     * inherit (null), keep all, or its own; for the files at its top and under folders with no
     * policy of their own.
     */
    public function up(): void
    {
        if (!Schema::hasTable('file_workspaces') || Schema::hasColumn('file_workspaces', 'version_policy')) {
            return;
        }
        Schema::table('file_workspaces', function (Blueprint $table) {
            $table->text('version_policy')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('file_workspaces') && Schema::hasColumn('file_workspaces', 'version_policy')) {
            Schema::table('file_workspaces', function (Blueprint $table) {
                $table->dropColumn('version_policy');
            });
        }
    }
};
