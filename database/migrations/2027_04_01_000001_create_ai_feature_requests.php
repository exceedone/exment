<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The features of AI (AI-OCR, the chatbot, ISS03119): each request given to an AI, as the send log
 * (Model\AiFeatureRequest): the date, the feature, the person, the table, the size, how many were
 * masked, the provider and the model, and its state. Never what was sent. What the AI answered is
 * kept encrypted only until the person who asked takes it (then removed); the ticket of a provider
 * that answers later (Ai\AiAsyncProvider) while it is waited for.
 *
 * Rollback-safe: a new table, made when missing; down() drops it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_feature_requests')) {
            return;
        }
        Schema::create('ai_feature_requests', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('request_id', 100)->unique();
            $table->string('feature', 50)->default('');
            $table->string('status', 20)->default('processing');
            $table->string('provider', 50)->nullable();
            $table->string('model', 100)->nullable();
            $table->string('ticket', 200)->nullable();
            $table->string('target', 100)->nullable();
            $table->unsignedBigInteger('bytes_sent')->nullable();
            $table->unsignedInteger('masked')->nullable();
            $table->text('usage')->nullable();
            $table->string('error_code', 50)->nullable();
            $table->string('error_message', 1000)->nullable();
            $table->longText('output_data')->nullable();
            $table->unsignedInteger('created_user_id')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();
            $table->index(['feature', 'created_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_feature_requests');
    }
};
