<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BYO AI (ISS03067): what was masked in the text given to an AI, by pattern ("email:2,phone:1";
 * never the text), on the runs of the AI agents and on the log of the MCP calls.
 *
 * Rollback-safe: a nullable column added when missing; down() drops it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_agent_runs') && !Schema::hasColumn('ai_agent_runs', 'masked')) {
            Schema::table('ai_agent_runs', function (Blueprint $table) {
                $table->string('masked', 255)->nullable();
            });
        }
        $schema = Schema::connection(\Exceedone\Exment\Services\LogManagement\LogConnection::name());
        if ($schema->hasTable('mcp_logs') && !$schema->hasColumn('mcp_logs', 'masked')) {
            $schema->table('mcp_logs', function (Blueprint $table) {
                $table->string('masked', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_agent_runs') && Schema::hasColumn('ai_agent_runs', 'masked')) {
            Schema::table('ai_agent_runs', function (Blueprint $table) {
                $table->dropColumn('masked');
            });
        }
        $schema = Schema::connection(\Exceedone\Exment\Services\LogManagement\LogConnection::name());
        if ($schema->hasTable('mcp_logs') && $schema->hasColumn('mcp_logs', 'masked')) {
            $schema->table('mcp_logs', function (Blueprint $table) {
                $table->dropColumn('masked');
            });
        }
    }
};
