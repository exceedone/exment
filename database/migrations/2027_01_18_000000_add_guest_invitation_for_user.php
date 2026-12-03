<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A link of an invitation for a person who is already a guest (ISS02980): a user who signed in only
 * by SSO or LDAP and was switched to a guest chooses a password of Exment with it (a guest signs
 * in only with one). for_user_id: the person (a row of the users).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('guest_invitations') || Schema::hasColumn('guest_invitations', 'for_user_id')) {
            return;
        }
        Schema::table('guest_invitations', function (Blueprint $table) {
            $table->unsignedInteger('for_user_id')->nullable()->index()->after('invited_by');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('guest_invitations', 'for_user_id')) {
            Schema::table('guest_invitations', function (Blueprint $table) {
                $table->dropColumn('for_user_id');
            });
        }
    }
};
