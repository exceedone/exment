<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The group of the settings "Admin: Data" (parent_node admin_data) with the same icon on a new site
 * and on a site updated from before 8.0.0:
 *
 * - a new site of 8.0.0 has fa-table (system_template, MenuArranger::ADMIN_GROUPS, ISS03082)
 * - a site made before has fa-th-large (2026_11_27_000000_group_admin_setting_menus and the
 *   system_template before 8.0.0)
 *
 * Only an icon that is still the one Exment gave (fa-th-large) changes; an icon an administrator
 * chose stays. Running it again changes nothing. down() gives back fa-th-large to the group that
 * still has fa-table.
 */
return new class extends Migration
{
    /** menu_type => menu_name => [the icon Exment gave before 8.0.0, the one of a new site] */
    public const ICONS = [
        'parent_node' => [
            'admin_data' => ['fa-th-large', 'fa-table'],
        ],
    ];

    /**
     * @return void
     */
    public function up()
    {
        $this->change(false);
    }

    /**
     * @return void
     */
    public function down()
    {
        $this->change(true);
    }

    protected function change(bool $back): void
    {
        $table = config('admin.database.menu_table', 'admin_menu');
        if (!Schema::hasTable($table)) {
            return;
        }
        foreach (static::ICONS as $type => $menus) {
            foreach ($menus as $name => [$old, $new]) {
                [$from, $to] = $back ? [$new, $old] : [$old, $new];
                DB::table($table)->where('menu_type', $type)->where('menu_name', $name)->where('icon', $from)
                    ->update(['icon' => $to, 'updated_at' => now()]);
            }
        }
    }
};
