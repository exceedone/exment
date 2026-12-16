<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Enums\DashboardBoxSystemPage;
use Exceedone\Exment\Enums\DashboardBoxType;
use Exceedone\Exment\Enums\DashboardType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Dashboard;
use Exceedone\Exment\Model\DashboardBox;
use Exceedone\Exment\Model\System;

/**
 * What the dashboard made at the install tells whom.
 *
 * - "Guidelines" and "Exment News" are about Exment itself (its site, GitHub, the manual, the
 *   releases): for the people who run the site. On a site installed with 8.0.0 or later the
 *   other users do not get these two boxes on the dashboard made at the install
 *   (DEFAULT_DASHBOARD). Decided when the page is drawn: the boxes stay in the database, and
 *   the system administrators see them as before. On any other dashboard the two boxes are
 *   shown to everyone (someone put them there).
 *   A site installed before keeps showing them to everyone: the system setting
 *   dashboard_guide_admin_only is written at the install only (the migration
 *   2027_04_03_000001), and a system administrator may turn it on or off (System setting).
 *   Config exment.dashboard_guide_for_all (EXMENT_DASHBOARD_GUIDE_FOR_ALL): true = everyone,
 *   false = the system administrators only, whatever the setting; not set = the setting.
 * - A system administrator of a site with no table of its own yet gets "3 ways to start" at
 *   the top of the "Guidelines" box.
 */
class DashboardGuide
{
    /** The name of the dashboard made at the install (system_template, Dashboard::getDefault). */
    public const DEFAULT_DASHBOARD = 'system_default_dashboard';

    /**
     * Whether the box is left out for the login user.
     *
     * @param mixed $box
     * @param mixed $dashboard the dashboard of the box (null: read from the box)
     * @return bool
     */
    public static function hidesBox($box, $dashboard = null): bool
    {
        if (!$box instanceof DashboardBox || !static::adminOnly()) {
            return false;
        }
        if (DashboardBoxType::getEnumValue($box->dashboard_box_type) != DashboardBoxType::SYSTEM) {
            return false;
        }
        // by the ids of the options, as SystemItem does (the constants of the enum do not all match them)
        $target = array_get($box, 'options.target_system_id');
        $ids = [
            array_get(DashboardBoxSystemPage::options(), 'guideline.id'),
            array_get(DashboardBoxSystemPage::options(), 'news.id'),
        ];
        if (is_nullorempty($target) || !in_array(intval($target), $ids)) {
            return false;
        }
        $dashboard = $dashboard ?? $box->dashboard;
        if (!$dashboard instanceof Dashboard
            || $dashboard->dashboard_type != DashboardType::SYSTEM
            || $dashboard->dashboard_name !== static::DEFAULT_DASHBOARD) {
            return false;
        }
        return !static::isSystemAdministrator();
    }

    /**
     * Whether the two boxes of the dashboard made at the install are for the system
     * administrators only: what the server says (config exment.dashboard_guide_for_all, true or
     * false), else the system setting (on for a site installed with 8.0.0 or later).
     *
     * @return bool
     */
    public static function adminOnly(): bool
    {
        $forAll = config('exment.dashboard_guide_for_all');
        if (!is_null($forAll) && $forAll !== '') {
            // "true"/"false" as a text too (a config file written by hand)
            return !filter_var($forAll, FILTER_VALIDATE_BOOLEAN);
        }
        return boolval(System::dashboard_guide_admin_only());
    }

    /**
     * @return bool
     */
    public static function isSystemAdministrator(): bool
    {
        $user = \Exment::user();
        return isset($user) && boolval($user->hasPermission(Permission::SYSTEM));
    }

    /**
     * Whether the site has a table that is not one of Exment's own (made by hand, by Studio, by a
     * template or a pack). From the list of the tables that is already kept in the cache.
     *
     * @return bool
     */
    public static function hasOwnTables(): bool
    {
        $tables = CustomTable::allRecordsCache(function ($table) {
            return !boolval($table->system_flg);
        });
        return $tables->count() > 0;
    }

    /**
     * "3 ways to start", for a system administrator of a site with no table of its own.
     * Each: a sentence and one link. A way that is a feature not used yet links to Feature
     * management (the tab of the feature), where a system administrator turns it on.
     *
     * @return array<int, array{key: string, text: string, label: string, url: string}>
     */
    public static function firstSteps(): array
    {
        if (!static::isSystemAdministrator() || static::hasOwnTables()) {
            return [];
        }
        $feature = admin_url('feature');
        $turnOn = exmtrans('dashboard.first_steps.turn_on_link');

        // the packs are rows of Feature management (the tab of Exment's own features)
        $steps = [[
            'key' => 'pack',
            'text' => exmtrans('dashboard.first_steps.pack'),
            'label' => exmtrans('dashboard.first_steps.pack_link'),
            'url' => $feature . '#' . Features::CATEGORY_CORE,
        ]];

        // Studio: a new screen from an Excel or CSV file
        $studio = Features::enabled(Features::STUDIO);
        $steps[] = [
            'key' => 'studio',
            'text' => exmtrans('dashboard.first_steps.studio'),
            'label' => $studio ? exmtrans('dashboard.first_steps.studio_link') : $turnOn,
            'url' => $studio ? admin_url('studio/create') : $feature . '#' . Features::CATEGORY_CORE,
        ];

        // an AI makes the tables (MCP): with a key of the user. Not on a site without the AI
        if (Features::aiEnabled()) {
            $ai = Features::enabled(Features::MCP_BUILD) && Features::enabled(Features::API_KEYS);
            $steps[] = [
                'key' => 'ai',
                'text' => exmtrans('dashboard.first_steps.ai'),
                'label' => $ai ? exmtrans('dashboard.first_steps.ai_link') : $turnOn,
                'url' => $ai ? admin_url('auth/api_keys') : $feature . '#' . Features::CATEGORY_AI,
            ];
        }
        return $steps;
    }
}
