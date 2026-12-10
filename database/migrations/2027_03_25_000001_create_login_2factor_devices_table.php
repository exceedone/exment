<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The browsers remembered after a code of the 2-step verification (Services\Auth2factor\
     * RememberedDevices): a random selector, the SHA-256 of a random verifier (the cookie holds the
     * two; the verifier itself is not kept), until when, when last used, a short name of the browser.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('login_2factor_devices')) {
            return;
        }
        Schema::create('login_2factor_devices', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('login_user_id')->index();
            $table->string('selector', 32)->unique();
            $table->string('token_hash', 64);
            $table->string('provider', 50)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->dateTime('expires_at')->index();
            $table->dateTime('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('login_2factor_devices');
    }
};
