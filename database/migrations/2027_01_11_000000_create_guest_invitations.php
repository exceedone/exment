<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guests, part 2 (ISS02980): the invitations. A system administrator invites a person from outside
 * by mail; the link (its token kept as a hash only) is used once, within its days, to choose a name
 * and a password and accept the terms; then the person is a guest (login_users.user_type = guest).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('guest_invitations')) {
            return;
        }
        Schema::create('guest_invitations', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email', 256)->index();
            $table->string('token_hash', 64)->unique();
            $table->dateTime('expires_at');
            $table->date('guest_until')->nullable();
            $table->string('company', 256)->nullable();
            $table->text('purpose')->nullable();
            $table->integer('invited_by')->unsigned()->nullable()->index();
            $table->dateTime('accepted_at')->nullable();
            $table->integer('login_user_id')->unsigned()->nullable()->index();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_invitations');
    }
};
