<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guests (ISS02980, part 1): people from outside (customers, partners) who see only what is given
 * to them by name.
 *
 * - login_users.user_type: "user" (everyone until now) or "guest"
 * - guest_profiles: what a guest has more than a user: until when, who invited them, the company,
 *   why, when they accepted the terms (the invitations come in part 2)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('login_users') && !Schema::hasColumn('login_users', 'user_type')) {
            Schema::table('login_users', function (Blueprint $table) {
                $table->string('user_type', 16)->default('user')->index();
            });
        }
        if (!Schema::hasTable('guest_profiles')) {
            Schema::create('guest_profiles', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('login_user_id')->unsigned()->unique();
                $table->integer('base_user_id')->unsigned()->index();
                $table->dateTime('expires_at')->nullable()->index();
                $table->integer('invited_by')->unsigned()->nullable()->index();
                $table->string('company', 256)->nullable();
                $table->text('purpose')->nullable();
                $table->dateTime('terms_accepted_at')->nullable();
                $table->timestamps();
                $table->integer('created_user_id')->unsigned()->nullable();
                $table->integer('updated_user_id')->unsigned()->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_profiles');
        if (Schema::hasTable('login_users') && Schema::hasColumn('login_users', 'user_type')) {
            Schema::table('login_users', function (Blueprint $table) {
                $table->dropIndex(['user_type']);
                $table->dropColumn('user_type');
            });
        }
    }
};
