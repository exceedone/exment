<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BYO AI (ISS03067): the check and the writing of the plan of a run of an AI agent, the same for
 * the AI of the person (MCP) and the AI called by the server.
 *
 * - mode: how the run is done (mcp: the AI of a person takes it; server: Exment calls the AI)
 * - write_rules: what the run may write (the columns, a comment)
 * - claimed_by, claimed_until: the person whose AI took the run, until when (MCP)
 * - confirmation: the confirmation of the plan checked (MCP: the person says yes, then it is written)
 * - client_name: the name the client of MCP gives itself (a mark only)
 * - before_values: the values before the writing (to undo it)
 * - comment_id: the comment written
 * - written_at, undone_at
 *
 * Rollback-safe: nullable columns added when missing; down() drops them.
 */
return new class extends Migration
{
    protected const COLUMNS = ['mode', 'write_rules', 'claimed_by', 'claimed_until', 'confirmation', 'client_name', 'before_values', 'comment_id', 'written_at', 'undone_at'];

    public function up(): void
    {
        if (!Schema::hasTable('ai_agent_runs')) {
            return;
        }
        Schema::table('ai_agent_runs', function (Blueprint $table) {
            if (!Schema::hasColumn('ai_agent_runs', 'mode')) {
                $table->string('mode', 10)->nullable();
            }
            if (!Schema::hasColumn('ai_agent_runs', 'write_rules')) {
                $table->text('write_rules')->nullable();
            }
            if (!Schema::hasColumn('ai_agent_runs', 'claimed_by')) {
                $table->unsignedInteger('claimed_by')->nullable();
            }
            if (!Schema::hasColumn('ai_agent_runs', 'claimed_until')) {
                $table->timestamp('claimed_until')->nullable();
            }
            if (!Schema::hasColumn('ai_agent_runs', 'confirmation')) {
                $table->string('confirmation', 64)->nullable();
            }
            if (!Schema::hasColumn('ai_agent_runs', 'client_name')) {
                $table->string('client_name', 100)->nullable();
            }
            if (!Schema::hasColumn('ai_agent_runs', 'before_values')) {
                $table->longText('before_values')->nullable();
            }
            if (!Schema::hasColumn('ai_agent_runs', 'comment_id')) {
                $table->unsignedBigInteger('comment_id')->nullable();
            }
            if (!Schema::hasColumn('ai_agent_runs', 'written_at')) {
                $table->timestamp('written_at')->nullable();
            }
            if (!Schema::hasColumn('ai_agent_runs', 'undone_at')) {
                $table->timestamp('undone_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('ai_agent_runs')) {
            return;
        }
        $columns = array_values(array_filter(static::COLUMNS, fn ($column) => Schema::hasColumn('ai_agent_runs', $column)));
        if (count($columns) > 0) {
            Schema::table('ai_agent_runs', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
