<?php

use Exceedone\Exment\Services\TemplateImportExport\TemplateNames;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * The names of the tables and of their columns in the other languages of the templates, for what a
 * site imported before (a sales pack of a 7.3.0 rc: its columns were in one language only).
 * TemplateNames gives them now; what the site changed is left as it is. It may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('custom_tables') || !Schema::hasTable('custom_columns')) {
            return;
        }
        TemplateNames::applyAll();
    }

    public function down(): void
    {
        // the names in the other languages stay: they change nothing a site wrote
    }
};
