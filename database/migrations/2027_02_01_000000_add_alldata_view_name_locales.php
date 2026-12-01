<?php

use Exceedone\Exment\Services\AllDataViewNames;
use Illuminate\Database\Migrations\Migration;

/**
 * The "all data" view each table got by itself ("全件ビュー"): its name in the other languages of
 * Exment (AllDataViewNames), for the views a site made before 7.3.1 (the tables of the sales pack
 * among them). A view whose name the site changed is left as it is. It may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        AllDataViewNames::applyAll();
    }

    public function down(): void
    {
        // the names in the other languages stay: they change nothing a site wrote
    }
};
