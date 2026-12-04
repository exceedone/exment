<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The versions of the files of the file server thinned out by the policy too (ISS02982, stage
     * 2c): "keep" marks a version never removed, "trashed_at" when the policy put it in the trash
     * (not in the list of the versions; deleted after the days of the trash, or brought back).
     */
    public function up(): void
    {
        if (!Schema::hasTable('file_node_versions')) {
            return;
        }
        Schema::table('file_node_versions', function (Blueprint $table) {
            if (!Schema::hasColumn('file_node_versions', 'keep')) {
                $table->boolean('keep')->default(false);
            }
            if (!Schema::hasColumn('file_node_versions', 'trashed_at')) {
                $table->timestamp('trashed_at')->nullable();
                $table->index('trashed_at');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('file_node_versions')) {
            return;
        }
        Schema::table('file_node_versions', function (Blueprint $table) {
            if (Schema::hasColumn('file_node_versions', 'trashed_at')) {
                $table->dropIndex(['trashed_at']);
                $table->dropColumn('trashed_at');
            }
            if (Schema::hasColumn('file_node_versions', 'keep')) {
                $table->dropColumn('keep');
            }
        });
    }
};
