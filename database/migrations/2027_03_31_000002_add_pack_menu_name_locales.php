<?php

use Exceedone\Exment\Services\TemplateImportExport\TemplateNames;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * The titles of the groups of the menu the packs made (「総務」 of the general affairs pack,
 * 「契約管理」 of the contract pack...) in the other languages of the pack, for what a site
 * imported before (TemplateNames::applyMenus): they stayed in the language of the import. Only a
 * title that is still the one of the pack gets them; a title the site changed is left as it is.
 *
 * With them, what the packs written in Japanese (no "locale" in config.json, lang/en) name in
 * English: config.json was read as English, so their English names were never given
 * (TemplateImporter::configLocale). It may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('admin_menu') || !Schema::hasTable('custom_tables')) {
            return;
        }
        TemplateNames::applyAll();
    }

    public function down(): void
    {
        // the names in the other languages stay: they change nothing a site wrote
    }
};
