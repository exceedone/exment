<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AI of exments.com (ISS03119, stage 2): what each request sent, never the data itself: the
 * table it was for, its size (bytes) and how many values were masked (AiMasking). With the date, the
 * feature (action_type) and the person (created_user_id) already kept, the page "exments.com AI"
 * shows the requests sent.
 *
 * Rollback-safe: new nullable columns, added when missing; down() drops them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ai_service_requests')) {
            return;
        }
        Schema::table('ai_service_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('ai_service_requests', 'target')) {
                $table->string('target', 100)->nullable();
            }
            if (!Schema::hasColumn('ai_service_requests', 'bytes_sent')) {
                $table->unsignedBigInteger('bytes_sent')->nullable();
            }
            if (!Schema::hasColumn('ai_service_requests', 'masked')) {
                $table->unsignedInteger('masked')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('ai_service_requests')) {
            return;
        }
        foreach (['target', 'bytes_sent', 'masked'] as $column) {
            if (Schema::hasColumn('ai_service_requests', $column)) {
                Schema::table('ai_service_requests', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
