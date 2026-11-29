<?php

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\FeaturePacks;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * The sales pack of 7.3.1 has more columns (the date a deal was won, why it was lost, the next
     * action, where a customer or a deal came from, the status of an activity and whom it was
     * with, the tax rate of a quote line): a site that installed the pack before gets the ones its
     * tables lack. A column the site has under the same name stays as it is; nothing else of the
     * pack is made again (FeaturePacks::addMissingColumns).
     *
     * @return void
     */
    public function up()
    {
        if (!hasTable(SystemTableName::CUSTOM_TABLE) || !hasTable('custom_columns') || !hasTable(SystemTableName::SYSTEM)) {
            return;
        }
        try {
            FeaturePacks::addMissingColumnsOfInstalled();
        } catch (\Throwable $e) {
            \Log::warning('the new columns of the sales pack were not added: ' . $e->getMessage());
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        // the columns stay (they may have data)
    }
};
