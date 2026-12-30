<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * No two menus of Exment with the same icon on a site of 7.3 (the menu folded shows only the
 * icons). Six menus had the icon of another menu:
 *
 * - the settings of the safety check: fa-heartbeat, as the safety check itself
 * - the group "Settings: Users & Permissions": fa-users, as the group "hr"
 * - the backup: fa-database, as the group "master"
 * - the menu: fa-sitemap, as the table "organization"
 * - the guests: fa-user-secret, as the role groups
 * - the display presets: fa-paint-brush, as the appearance
 *
 * The new icons are the ones of 8.0.0 (its migrations 2027_03_29_000001 and 2027_03_30_000001
 * change an icon only while it is still the old one, so they leave these as they are). Only the
 * icons change, not the order, the place or the name of a menu. Only an icon that is still the
 * one Exment gave changes; an icon an administrator chose stays. Running it again changes
 * nothing.
 */
return new class extends Migration
{
    /** menu_type => menu_name => [the icon Exment gave, the new one] */
    public const ICONS = [
        'system' => [
            'safety_check_setting' => ['fa-heartbeat', 'fa-sliders'],
            'backup' => ['fa-database', 'fa-floppy-o'],
            'menu' => ['fa-sitemap', 'fa-bars'],
            'guests' => ['fa-user-secret', 'fa-id-card-o'],
            'cell_style_preset' => ['fa-paint-brush', 'fa-eyedropper'],
        ],
        'parent_node' => [
            'admin_user' => ['fa-users', 'fa-user-circle'],
        ],
    ];

    /**
     * @return void
     */
    public function up()
    {
        $table = config('admin.database.menu_table', 'admin_menu');
        if (!Schema::hasTable($table)) {
            return;
        }
        foreach (static::ICONS as $type => $menus) {
            foreach ($menus as $name => [$from, $to]) {
                DB::table($table)->where('menu_type', $type)->where('menu_name', $name)->where('icon', $from)
                    ->update(['icon' => $to, 'updated_at' => now()]);
            }
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        // the icons stay as they are (an administrator may have changed them after the update)
    }
};
