<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BYO AI (ISS03067, stage 2): who may undo or stop the work of an AI worker on a row (users,
 * organizations, role groups; json lists of ids). None: as before, who may edit the row.
 *
 * Rollback-safe: nullable columns added when missing; down() drops them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ai_agents') || Schema::hasColumn('ai_agents', 'review_users')) {
            return;
        }
        Schema::table('ai_agents', function (Blueprint $table) {
            $table->text('review_users')->nullable();
            $table->text('review_organizations')->nullable();
            $table->text('review_role_groups')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('ai_agents') || !Schema::hasColumn('ai_agents', 'review_users')) {
            return;
        }
        Schema::table('ai_agents', function (Blueprint $table) {
            $table->dropColumn(['review_users', 'review_organizations', 'review_role_groups']);
        });
    }
};
