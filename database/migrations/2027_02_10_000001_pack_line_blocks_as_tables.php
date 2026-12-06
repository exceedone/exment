<?php

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\FeaturePacks;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * The blocks of lines of the bundled packs (the lines of a quote, an order, a delivery note,
     * an invoice, the contacts of a customer, the lines of an expense, of a stocktake, the tasks
     * of a procedure) as a table in their forms, on a site that installed the pack before its
     * template had them so. Only a block whose "table form" was never set (FeaturePacks::
     * lineBlocksAsTables). Nothing else changes.
     *
     * @return void
     */
    public function up()
    {
        if (!hasTable(SystemTableName::CUSTOM_TABLE) || !hasTable('custom_form_blocks')) {
            return;
        }
        try {
            FeaturePacks::lineBlocksAsTables();
        } catch (\Throwable $e) {
            \Log::warning('the blocks of lines of the packs were not made a table: ' . $e->getMessage());
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        // a form changed back would undo what the people of the site may have done since
    }
};
