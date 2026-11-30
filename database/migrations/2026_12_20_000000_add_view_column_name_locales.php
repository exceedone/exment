<?php

use Exceedone\Exment\Services\TemplateImportExport\TemplateViewNames;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * The names of the columns of the views of the templates (the headers of a list, the axes of a
 * chart: "件数", "見込み金額" of the sales pack) in the other languages of the template, for the
 * views a site imported before 7.3.0 gave them (TemplateViewNames). A name the site changed is
 * left as it is. It may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('custom_views') || !Schema::hasColumn('custom_view_summaries', 'options') || !Schema::hasColumn('custom_view_columns', 'options')) {
            return;
        }
        TemplateViewNames::applyAll();
    }

    public function down(): void
    {
        // the names in the other languages stay: they change nothing a site wrote
    }
};
