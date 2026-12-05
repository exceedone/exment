<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guests (ISS02980, part 3): a user becomes a guest, or a guest a user.
 *
 * - guest_switches: who switched whom, when, which way, why, and what was taken off or kept (the
 *   history the IT audit reads with the changes of the permissions)
 * - login_users.sessions_valid_from: the sessions signed in before it end at their next request
 *   (a user who becomes a guest keeps nothing of the pages opened as a user)
 * Only adds; it may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('guest_switches')) {
            Schema::create('guest_switches', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('login_user_id')->unsigned()->index();
                $table->integer('base_user_id')->unsigned()->index();
                // to_guest, to_user
                $table->string('direction', 16);
                $table->text('reason');
                // what was taken off, kept or given (ids and counts only)
                $table->text('changes')->nullable();
                $table->integer('switched_user_id')->unsigned()->nullable();
                $table->dateTime('created_at')->nullable()->index();
            });
        }
        if (Schema::hasTable('login_users') && !Schema::hasColumn('login_users', 'sessions_valid_from')) {
            Schema::table('login_users', function (Blueprint $table) {
                $table->dateTime('sessions_valid_from')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_switches');
        if (Schema::hasTable('login_users') && Schema::hasColumn('login_users', 'sessions_valid_from')) {
            Schema::table('login_users', function (Blueprint $table) {
                $table->dropColumn('sessions_valid_from');
            });
        }
    }
};
