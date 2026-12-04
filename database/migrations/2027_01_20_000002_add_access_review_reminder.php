<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The periodic review of the permissions (ISS00151): when the reviewers were reminded, and whether
 * the schedule started it (for a table made before these columns).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('access_reviews')) {
            return;
        }
        Schema::table('access_reviews', function (Blueprint $table) {
            if (!Schema::hasColumn('access_reviews', 'reminded_at')) {
                $table->dateTime('reminded_at')->nullable();
            }
            if (!Schema::hasColumn('access_reviews', 'automatic')) {
                $table->boolean('automatic')->default(false);
            }
        });
    }

    public function down(): void
    {
        // the columns are dropped with the table (2027_01_20_000000)
    }
};
