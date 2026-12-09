<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BYO AI (ISS03067, stage 3): whether an AI worker reads the text of the attachments of the row of
 * its work. Off by default: an administrator turns it on for each AI worker.
 *
 * Rollback-safe: the column added when missing; down() drops it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ai_agents') || Schema::hasColumn('ai_agents', 'read_attachments')) {
            return;
        }
        Schema::table('ai_agents', function (Blueprint $table) {
            $table->boolean('read_attachments')->default(false);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('ai_agents') || !Schema::hasColumn('ai_agents', 'read_attachments')) {
            return;
        }
        Schema::table('ai_agents', function (Blueprint $table) {
            $table->dropColumn('read_attachments');
        });
    }
};
