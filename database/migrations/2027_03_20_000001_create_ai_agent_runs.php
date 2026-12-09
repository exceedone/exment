<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AI agents (ISS03067, stage 1): the record of each run of an AI agent.
 *
 * - ai_agent_runs: one row a run. What asked for it (a step of a workflow, a plugin, a button),
 *   the row it is for (table and id), who asked, the user of the AI, the state (pending, running,
 *   done, failed) and why it failed, the plan it wrote (which columns, from what to what), the rows
 *   it read (table and id only), the model, the tokens, the cost, the time.
 * - The text sent to the AI and its answer are kept only when the settings say so
 *   (config exment.ai_agent.keep_full_text, off by default), encrypted, and emptied after the days
 *   of the settings.
 *
 * Rollback-safe: a new table only (made when missing); down() drops it. An Exment before this
 * version does not read it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_agent_runs')) {
            return;
        }
        Schema::create('ai_agent_runs', function (Blueprint $table) {
            $table->bigIncrements('id');
            // the setting of the agent (its table comes with the screen of the agents)
            $table->unsignedInteger('ai_agent_id')->nullable()->index();
            // workflow, plugin, button
            $table->string('source', 20);
            // the plugin, or what the caller names
            $table->string('source_name', 100)->nullable();
            $table->unsignedInteger('workflow_action_id')->nullable();
            $table->unsignedInteger('workflow_value_id')->nullable();
            $table->string('table_name', 100)->nullable();
            $table->unsignedBigInteger('record_id')->nullable();
            // the user (base user id) who asked; null: nobody (a mail made the row)
            $table->unsignedInteger('requested_user_id')->nullable()->index();
            // the user of the AI (base user id)
            $table->unsignedInteger('agent_user_id')->nullable();
            $table->string('status', 20)->index();
            $table->string('reason', 40)->nullable();
            $table->text('error')->nullable();
            // the instructions of the step (the description of the work for the worker)
            $table->text('instruction')->nullable();
            $table->longText('plan')->nullable();
            $table->text('referenced_rows')->nullable();
            $table->string('provider', 40)->nullable();
            $table->string('model', 100)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
            $table->unsignedInteger('tool_calls')->default(0);
            $table->decimal('cost', 12, 6)->nullable();
            $table->text('request_ids')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            // kept only with keep_full_text, encrypted
            $table->longText('prompt_text')->nullable();
            $table->longText('answer_text')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['table_name', 'record_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_agent_runs');
    }
};
