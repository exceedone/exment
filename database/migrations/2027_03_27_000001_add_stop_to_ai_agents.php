<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BYO AI (ISS03067, stage 2): the stop of an AI worker. When an administrator stopped it, who and
 * why (Services\Ai\AiGuard); null: it is not stopped.
 *
 * Rollback-safe: nullable columns added when missing; down() drops them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ai_agents') || Schema::hasColumn('ai_agents', 'stopped_at')) {
            return;
        }
        Schema::table('ai_agents', function (Blueprint $table) {
            $table->dateTime('stopped_at')->nullable();
            $table->unsignedInteger('stopped_by')->nullable();
            $table->string('stop_reason', 200)->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('ai_agents') || !Schema::hasColumn('ai_agents', 'stopped_at')) {
            return;
        }
        Schema::table('ai_agents', function (Blueprint $table) {
            $table->dropColumn(['stopped_at', 'stopped_by', 'stop_reason']);
        });
    }
};
