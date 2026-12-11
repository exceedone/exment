<?php

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\Auth2factor\TwoFactorMailWording;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * The Japanese mail templates of the login with a code say "二要素認証" as the screens do
     * (ISS03073): the names, subjects and bodies still exactly as Exment wrote them get the
     * new word; changed ones stay.
     *
     * @return void
     */
    public function up()
    {
        if (!hasTable(SystemTableName::CUSTOM_TABLE) || !hasTable(getDBTableName(SystemTableName::MAIL_TEMPLATE, false))) {
            return;
        }
        try {
            TwoFactorMailWording::upgrade();
        } catch (\Throwable $e) {
            // the texts can be changed by hand (Admin setting → Mail template)
            \Log::warning('the wording of the mail templates of the two-factor authentication was not updated: ' . $e->getMessage());
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        // the texts stay
    }
};
