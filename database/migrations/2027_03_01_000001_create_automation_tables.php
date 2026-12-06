<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The automations (ISS00165, PR 2): the flows and the record of their runs.
 *
 * - automation_flows: a flow (FlowDefinition as JSON), on or off, who made it (the flow runs as
 *   that person, checked at each run).
 * - automation_runs: one row a run (or a test run): the flow, what started it (table and id),
 *   the result and why, each action's result. No value of a record is kept (personal data):
 *   what was done, not with what. Rows older than the days of the system setting are removed.
 *
 * Rollback-safe: new tables only (made when missing); down() drops them. An Exment before this
 * version does not read them, so the code can go back without the database.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('automation_flows')) {
            Schema::create('automation_flows', function (Blueprint $table) {
                $table->increments('id');
                $table->string('name', 200);
                $table->boolean('enabled')->default(false);
                $table->longText('definition');
                $table->unsignedInteger('created_user_id')->nullable()->index();
                $table->unsignedInteger('updated_user_id')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('automation_runs')) {
            Schema::create('automation_runs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('flow_id')->index();
                $table->string('status', 20);
                $table->string('reason', 40)->nullable();
                $table->boolean('dry_run')->default(false);
                $table->string('trigger_table', 100)->nullable();
                $table->unsignedBigInteger('trigger_id')->nullable();
                $table->text('actions')->nullable();
                $table->unsignedInteger('duration_ms')->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automation_flows');
    }
};
