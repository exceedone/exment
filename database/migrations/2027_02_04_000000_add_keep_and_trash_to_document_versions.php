<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The older versions thinned out by a policy (ISS02982): "keep" marks a version never removed,
     * "trashed_at" when the policy put it in the trash (not in the list; deleted after the days of
     * the trash, or brought back).
     */
    public function up(): void
    {
        if (!Schema::hasTable('document_versions')) {
            return;
        }
        Schema::table('document_versions', function (Blueprint $table) {
            if (!Schema::hasColumn('document_versions', 'keep')) {
                $table->boolean('keep')->default(false);
            }
            if (!Schema::hasColumn('document_versions', 'trashed_at')) {
                $table->timestamp('trashed_at')->nullable();
                $table->index('trashed_at');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('document_versions')) {
            return;
        }
        Schema::table('document_versions', function (Blueprint $table) {
            if (Schema::hasColumn('document_versions', 'trashed_at')) {
                $table->dropIndex(['trashed_at']);
                $table->dropColumn('trashed_at');
            }
            if (Schema::hasColumn('document_versions', 'keep')) {
                $table->dropColumn('keep');
            }
        });
    }
};
