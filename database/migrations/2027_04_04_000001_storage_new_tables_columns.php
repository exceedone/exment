<?php

use Illuminate\Database\Migrations\Migration;

/**
 * From 8.0, a new site stores the tables it creates in typed (physical) columns (ISS00064): it gets the feature
 * "storage_conversion" on and the system setting storage_new_table_mode = column, once, where nothing was decided
 * yet (Services\Storage\StorageDefaults). A site updated to 8.0 gets nothing: its new tables stay JSON until a
 * system administrator chooses (Feature management and System settings). Existing tables do not change.
 * Nothing on SQL Server and the other databases, nor with EXMENT_STORAGE_CONVERSION_ENABLED=false (a SaaS).
 *
 * down(): nothing (the settings stay as the administrators may have changed them).
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            \Exceedone\Exment\Services\Storage\StorageDefaults::apply(\Exceedone\Exment\Services\Storage\StorageDefaults::siteUpdated());
        } catch (\Throwable $e) {
            // the settings are not changed: the site stays as it was (JSON); the administrator can choose on the pages
            \Log::warning('[Exment] the storage of new tables (8.0) was not set: ' . $e->getMessage());
        }
    }

    public function down(): void
    {
    }
};
