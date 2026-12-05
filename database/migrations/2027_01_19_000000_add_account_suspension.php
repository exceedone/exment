<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts stopped and accounts not used (ISS00151, stage 1): a login that is stopped cannot sign
 * in nor use the API (Services\AccountGate), until it is brought back; the day the person was told
 * that the account is not used; and the records of these (who, when, why).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('login_users') && !Schema::hasColumn('login_users', 'suspended_at')) {
            Schema::table('login_users', function (Blueprint $table) {
                $table->dateTime('suspended_at')->nullable()->index();
                $table->string('suspended_reason', 500)->nullable();
                $table->unsignedInteger('suspended_by')->nullable();
                $table->dateTime('inactivity_warned_at')->nullable();
            });
        }
        if (!Schema::hasTable('account_status_logs')) {
            Schema::create('account_status_logs', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('login_user_id')->index();
                $table->unsignedInteger('base_user_id')->index();
                // suspended, restored, warned
                $table->string('action', 20);
                $table->string('reason', 500)->nullable();
                // the user who did it (null: the nightly job)
                $table->unsignedInteger('by_user_id')->nullable();
                $table->dateTime('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_status_logs');
        if (Schema::hasTable('login_users') && Schema::hasColumn('login_users', 'suspended_at')) {
            Schema::table('login_users', function (Blueprint $table) {
                $table->dropColumn(['suspended_at', 'suspended_reason', 'suspended_by', 'inactivity_warned_at']);
            });
        }
    }
};
