<?php

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\FeaturePacks;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * What the sales pack of 7.3.1 adds, for a site that has the pack of 7.3.0 (the migration of
     * 7.3.0 ran already): the tables of the invoices made every month, and the copies of the
     * documents into the next ones (FeaturePacks::ADDED_TABLES, ADDED_COPIES). Each version once;
     * a table or a copy the site has stays as it is.
     *
     * @return void
     */
    public function up()
    {
        if (!hasTable(SystemTableName::CUSTOM_TABLE) || !hasTable('custom_columns') || !hasTable(SystemTableName::SYSTEM)) {
            return;
        }
        try {
            FeaturePacks::addNewTablesOfInstalled();
            FeaturePacks::addMissingColumnsOfInstalled();
        } catch (\Throwable $e) {
            \Log::warning('the items of the sales pack of 7.3.1 were not added: ' . $e->getMessage());
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        // the tables stay (they may have data)
    }
};
