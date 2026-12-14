<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI-OCR with BYO AI (ISS03119, stage 2b): the send log keeps the requests to the AI of the site's
 * own key too. "via" says which AI a request went to: service (the AI of exments.com; empty for the
 * rows made before) or byo (the AI of the site's own key).
 *
 * Rollback-safe: a new nullable column, added when missing; down() drops it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ai_service_requests') || Schema::hasColumn('ai_service_requests', 'via')) {
            return;
        }
        Schema::table('ai_service_requests', function (Blueprint $table) {
            $table->string('via', 20)->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('ai_service_requests') || !Schema::hasColumn('ai_service_requests', 'via')) {
            return;
        }
        Schema::table('ai_service_requests', function (Blueprint $table) {
            $table->dropColumn('via');
        });
    }
};
