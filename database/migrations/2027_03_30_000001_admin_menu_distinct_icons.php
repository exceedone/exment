<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * No two menus of Exment with the same icon (ISS03068, after 2027_03_29_000001): the menu folded
 * shows only the icons. Three pages of the settings had the icon of another menu:
 *
 * - the settings of the safety check: fa-heartbeat, as the safety check itself (the page of every day)
 * - the menu: fa-sitemap, as the table "organization"
 * - the issuer of the documents: fa-building, as the table "base_info"
 *
 * Only an icon that is still the one Exment gave changes; an icon an administrator chose stays.
 * Running it again changes nothing.
 */
return new class extends Migration
{
    /** menu_type => menu_name => [the icon Exment gave, the new one] */
    public const ICONS = [
        'system' => [
            'safety_check_setting' => ['fa-heartbeat', 'fa-sliders'],
            'menu' => ['fa-sitemap', 'fa-bars'],
            'document_issuer' => ['fa-building', 'fa-address-card'],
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
