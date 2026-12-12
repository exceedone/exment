<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two icons for the Lucide icons (Feature management -> "Icon set"), after 2027_03_30_000001 (a
 * site that ran it before has these only through this one):
 *
 * - the guests: fa-id-card-o (the icon of 2027_03_29_000001, and of 7.3.x through its migration
 *   2027_03_16_000001), in Lucide the picture of fa-id-card (the employees of the HR pack,
 *   hr_employee) -> fa-street-view (a person from outside). Also from fa-user-secret, the icon
 *   before both.
 * - the performance log (templates/system_logs): "fa-brands fa-blogger", no icon in Font Awesome 4
 *   nor in Lucide -> fa-area-chart
 *
 * Only an icon that is still one Exment gave changes; an icon an administrator chose stays.
 * Running it again changes nothing.
 */
return new class extends Migration
{
    /** menu_type => menu_name => [[the icons Exment gave], the new one] */
    public const ICONS = [
        'system' => [
            'guests' => [['fa-user-secret', 'fa-id-card-o'], 'fa-street-view'],
        ],
        'table' => [
            'system_logs' => [['fa-brands fa-blogger'], 'fa-area-chart'],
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
                DB::table($table)->where('menu_type', $type)->where('menu_name', $name)->whereIn('icon', $from)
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
