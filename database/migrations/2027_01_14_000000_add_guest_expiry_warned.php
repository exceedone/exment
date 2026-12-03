<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guests (ISS02980, part 5): when the user who invited a guest was told that the guest ends soon
 * (once a guest). Only adds; it may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('guest_profiles') && !Schema::hasColumn('guest_profiles', 'expiry_warned_at')) {
            Schema::table('guest_profiles', function (Blueprint $table) {
                $table->dateTime('expiry_warned_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('guest_profiles') && Schema::hasColumn('guest_profiles', 'expiry_warned_at')) {
            Schema::table('guest_profiles', function (Blueprint $table) {
                $table->dropColumn('expiry_warned_at');
            });
        }
    }
};
