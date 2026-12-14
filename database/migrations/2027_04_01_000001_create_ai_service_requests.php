<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AI of exments.com (ISS03119, stage 1): the requests sent to the AI service and not answered
 * yet (Services\AiService\AiServiceRequests). The site polls them (or the service calls back) until
 * they are completed or failed; one pending for more than 10 minutes fails as expired. What the AI
 * answered is kept encrypted (Encryption\Secrets).
 *
 * Rollback-safe: a new table, made when missing; down() drops it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_service_requests')) {
            return;
        }
        Schema::create('ai_service_requests', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('request_id', 100)->unique();
            $table->string('action_type', 50)->default('');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('next_poll_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->string('error_code', 50)->nullable();
            $table->string('error_message', 1000)->nullable();
            $table->longText('output_data')->nullable();
            $table->text('usage')->nullable();
            $table->unsignedInteger('created_user_id')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_poll_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_service_requests');
    }
};
