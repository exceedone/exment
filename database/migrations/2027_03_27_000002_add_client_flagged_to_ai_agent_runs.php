<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BYO AI (ISS03067, stage 2): whether the work was done with an AI app not in the list of the apps
 * allowed (Services\Ai\AiGuard, when the list lets the others work and flags them).
 *
 * Rollback-safe: a column with a default added when missing; down() drops it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ai_agent_runs') || Schema::hasColumn('ai_agent_runs', 'client_flagged')) {
            return;
        }
        Schema::table('ai_agent_runs', function (Blueprint $table) {
            $table->boolean('client_flagged')->default(false);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('ai_agent_runs') || !Schema::hasColumn('ai_agent_runs', 'client_flagged')) {
            return;
        }
        Schema::table('ai_agent_runs', function (Blueprint $table) {
            $table->dropColumn('client_flagged');
        });
    }
};
