<?php

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\FeaturePacks;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * The sales pack of 7.3.0 has the tables of the sales documents (items, orders, delivery notes,
     * invoices, receipts and their lines) and more columns (the number of a quote, the item of a
     * quote line, the billing settings of a customer). A site that installed the pack before gets
     * the tables once (FeaturePacks::addNewTables), then the columns its tables lack
     * (FeaturePacks::addMissingColumns: a column that selects one of the new tables needs it first).
     * A table or a column the site has under the same name stays as it is.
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
            // the total of the quotes: the server computes it with the tax now
            FeaturePacks::removeOldFormulas();
        } catch (\Throwable $e) {
            \Log::warning('the tables of the sales documents were not added: ' . $e->getMessage());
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
