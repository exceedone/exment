<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Guidelines" and "Exment News" of the dashboard made at the install are for the system
 * administrators only on a NEW site (Services\DashboardGuide): the system setting
 * dashboard_guide_admin_only is written here, on a new site only.
 *
 * A site that is updated gets no value: the setting is off, the two boxes are shown to everyone
 * as before, until a system administrator turns it on (System setting).
 *
 * A new site: the migrations of an install run before the system template is read, so the menu
 * has no row yet (as 2026_11_23_000001_add_feature_management tells a new site from an updated
 * one). down(): nothing (the setting stays as the administrators may have changed it).
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            $menuTable = config('admin.database.menu_table', 'admin_menu');
            if (!Schema::hasTable($menuTable) || !Schema::hasTable('systems')) {
                return;
            }
            // a site updated (it has its menu), or the value is there already: nothing
            if (DB::table($menuTable)->exists() || DB::table('systems')->where('system_name', 'dashboard_guide_admin_only')->exists()) {
                return;
            }
            DB::table('systems')->insert([
                'system_name' => 'dashboard_guide_admin_only',
                'system_value' => '1',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            // the settings are cached (EXMENT_USE_CACHE)
            \Exceedone\Exment\Model\System::clearCache();
        } catch (\Throwable $e) {
            \Log::warning('[dashboard_guide_admin_only_on_new_sites] ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    public function down(): void
    {
    }
};
