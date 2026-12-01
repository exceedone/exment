<?php

use Exceedone\Exment\Services\TemplateImportExport\TemplateNames;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * What the templates name in their other languages, for what a site imported before 7.3.0
 * (TemplateNames): the names of the columns of the views (the headers of a list, the axes of a
 * chart: "件数", "見込み金額" of the sales pack), the description of the tables and of their
 * columns, the texts of the choices. What the site changed is left as it is. It may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('custom_views') || !Schema::hasColumn('custom_view_summaries', 'options') || !Schema::hasColumn('custom_view_columns', 'options')) {
            return;
        }
        TemplateNames::applyAll();
    }

    public function down(): void
    {
        // the names in the other languages stay: they change nothing a site wrote
    }
};
