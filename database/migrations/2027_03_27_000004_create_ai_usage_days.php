<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BYO AI (ISS03067, stage 2): how much data was given to an AI, by the day (Services\Ai\AiSent),
 * never the data: by AI worker, person, way (mcp, task, server), AI app and table. And the same on
 * each work of an AI worker (ai_agent_runs.sent_*).
 *
 * Rollback-safe: a new table and columns with defaults, made when missing; down() drops them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ai_usage_days')) {
            Schema::create('ai_usage_days', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->date('day');
                $table->unsignedInteger('ai_agent_id')->default(0);
                $table->unsignedInteger('user_id')->default(0);
                $table->string('channel', 10);
                $table->string('client_name', 100)->default('');
                $table->string('table_name', 100)->default('');
                $table->unsignedInteger('calls')->default(0);
                $table->unsignedBigInteger('rows_sent')->default(0);
                $table->unsignedBigInteger('values_sent')->default(0);
                $table->unsignedBigInteger('bytes_sent')->default(0);
                $table->unsignedBigInteger('input_tokens')->default(0);
                $table->unsignedBigInteger('output_tokens')->default(0);
                $table->unsignedInteger('masked')->default(0);
                $table->unsignedInteger('flagged')->default(0);
                $table->timestamps();
                $table->unique(['day', 'ai_agent_id', 'user_id', 'channel', 'client_name', 'table_name'], 'ai_usage_days_key');
                $table->index(['day', 'user_id']);
            });
        }
        if (Schema::hasTable('ai_agent_runs') && !Schema::hasColumn('ai_agent_runs', 'sent_bytes')) {
            Schema::table('ai_agent_runs', function (Blueprint $table) {
                $table->unsignedInteger('sent_rows')->default(0);
                $table->unsignedInteger('sent_values')->default(0);
                $table->unsignedBigInteger('sent_bytes')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_agent_runs') && Schema::hasColumn('ai_agent_runs', 'sent_bytes')) {
            Schema::table('ai_agent_runs', function (Blueprint $table) {
                $table->dropColumn(['sent_rows', 'sent_values', 'sent_bytes']);
            });
        }
        Schema::dropIfExists('ai_usage_days');
    }
};
