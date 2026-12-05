<?php

use Exceedone\Exment\Services\TemplateImportExport\TemplateNames;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * The labels of the buttons of the copies of the templates in their other languages, for what a
 * site imported before (TemplateNames::applyCopies; the copies of the sales pack: 「請求書にする」
 * → "Make an invoice"...). A label the site changed is left as it is. It may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('custom_copies')) {
            return;
        }
        TemplateNames::applyAll();
    }

    public function down(): void
    {
        // the labels in the other languages stay: they change nothing a site wrote
    }
};
