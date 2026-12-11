<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BYO AI (ISS03067): the settings of the AI workers (ai_agents). One row an AI worker: its name,
 * its user (a user of the type "AI agent", who cannot sign in), how it works (the AI of a person
 * through MCP, or the AI the server calls), its instruction, who may act for it (users,
 * organizations, role groups), the tables it may read, the columns it may write and whether one
 * comment.
 *
 * Rollback-safe: a new table only (made when missing); down() drops it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_agents')) {
            return;
        }
        Schema::create('ai_agents', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 100);
            // the user of the AI (base user id)
            $table->unsignedInteger('agent_user_id')->nullable()->index();
            // mcp (default) or server
            $table->string('mode', 10)->default('mcp');
            $table->text('instruction')->nullable();
            // who may act for it (json lists of ids)
            $table->text('act_users')->nullable();
            $table->text('act_organizations')->nullable();
            $table->text('act_role_groups')->nullable();
            // the tables it may read (json list of names), the columns it may write ("table.column")
            $table->text('read_tables')->nullable();
            $table->text('write_columns')->nullable();
            $table->boolean('write_comment')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_agents');
    }
};
