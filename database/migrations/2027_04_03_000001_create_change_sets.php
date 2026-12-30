<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The approval of the changes of the settings (ISS03149): a change set (a draft of changes of the
 * settings, waiting for an approval, then applied or not), its items (one table, column, view...
 * each), and the rules that say when a change needs an approval. Made for every way a setting is
 * changed (MCP, the admin pages, the API, the imports); the first stage uses them for MCP only.
 *
 * Rollback-safe: new tables, made when missing; down() drops them. The rule of the first stage
 * (the changes of AI need an approval, on every table) is there from the start: nothing waits
 * until the feature "change_approval" is turned on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('change_sets')) {
            Schema::create('change_sets', function (Blueprint $table) {
                $table->increments('id');
                $table->string('suuid', 20)->unique();
                $table->string('title', 500)->default('');
                // mcp, ai_agent, api, screen, import, command, undo
                $table->string('source', 20)->index();
                // the tool, the page, the template, the plugin
                $table->string('source_detail', 200)->nullable();
                $table->boolean('is_ai')->default(false)->index();
                $table->unsignedInteger('author_user_id')->nullable()->index();
                // the client of MCP, the token, the work of an AI worker, the model (JSON)
                $table->text('ai_context')->nullable();
                // draft, approved, applied, rejected, withdrawn, expired, conflict, failed, undone
                $table->string('status', 20)->default('draft')->index();
                $table->text('rule_ids')->nullable();
                // what the changed things were when the draft was made, by thing (JSON)
                $table->text('base_fingerprint')->nullable();
                $table->longText('before_snapshot')->nullable();
                $table->longText('after_snapshot')->nullable();
                // how to make the change again when it is approved (encrypted)
                $table->longText('replay')->nullable();
                // what the change made (to undo it)
                $table->longText('applied_result')->nullable();
                $table->unsignedInteger('undo_of')->nullable()->index();
                $table->unsignedInteger('decided_by')->nullable();
                $table->dateTime('decided_at')->nullable();
                $table->text('decision_note')->nullable();
                $table->dateTime('applied_at')->nullable();
                $table->dateTime('apply_at')->nullable();
                $table->dateTime('expires_at')->nullable()->index();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('change_set_items')) {
            Schema::create('change_set_items', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('change_set_id')->index();
                $table->unsignedInteger('seq')->default(0);
                // table, column, view, form, workflow, role_group, menu, notify, relation
                $table->string('kind', 20);
                // create, update, delete
                $table->string('op', 10);
                // the name of the thing ("table", "table.column", a suuid; the name planned when new)
                $table->string('target', 300)->index();
                $table->string('table_name', 100)->nullable()->index();
                $table->longText('before')->nullable();
                $table->longText('after')->nullable();
                // normal, data (values may be lost)
                $table->string('risk', 10)->default('normal');
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('change_approval_rules')) {
            Schema::create('change_approval_rules', function (Blueprint $table) {
                $table->increments('id');
                // all, table, system
                $table->string('scope', 10)->default('all');
                $table->unsignedInteger('custom_table_id')->nullable()->index();
                // whether the changes need an approval (false on a table: that table is let through)
                $table->boolean('required')->default(true);
                // JSON lists (null: all): the kinds, the operations, who changes (ai, people, import)
                $table->text('kinds')->nullable();
                $table->text('ops')->nullable();
                $table->text('sources')->nullable();
                // who approves (JSON; the system administrators by default)
                $table->text('approvers')->nullable();
                // the one who asked may approve it too
                $table->boolean('self_approve')->default(false);
                $table->unsignedInteger('steps')->default(1);
                $table->boolean('active')->default(true);
                $table->timestamps();
            });
            \DB::table('change_approval_rules')->insert([
                'scope' => 'all',
                'required' => true,
                'sources' => json_encode(['ai']),
                'approvers' => json_encode(['system_admin' => true]),
                'self_approve' => false,
                'steps' => 1,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('change_approval_rules');
        Schema::dropIfExists('change_set_items');
        Schema::dropIfExists('change_sets');
    }
};
