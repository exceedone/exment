<?php

use Exceedone\Exment\Services\LogManagement\LogConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * The alerts of the logs (ISS00150, stage 1): what was found (many exports or reads, a sign-in at
 * night, a change of the administrators' permissions, failed sign-ins), about whom, how many, in
 * which hour, and when the administrators were told. On the connection of the logs.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = LogConnection::schema();
        if ($schema->hasTable('log_alerts')) {
            return;
        }
        $schema->create('log_alerts', function (Blueprint $table) {
            $table->bigIncrements('id');
            // export, read, night, permission, login_failure, ip_failure, lockout
            $table->string('kind', 32)->index();
            $table->unsignedInteger('base_user_id')->nullable()->index();
            $table->string('ip', 64)->nullable();
            $table->unsignedInteger('count')->default(0);
            $table->dateTime('from_at');
            $table->dateTime('until_at');
            $table->text('detail')->nullable();
            $table->dateTime('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        LogConnection::schema()->dropIfExists('log_alerts');
    }
};
