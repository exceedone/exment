<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Admin pages that had no menu (ISS03082): the alerts and the tamper detection of the logs,
     * the access by country, the document layouts and the document issuer. A new site gets them
     * from the system template.
     *
     * A site that does not have one gets it at the end of its group: the group of the admin
     * screens of 8.0.0 when the site has it, else the group of the settings before it has
     * ("Settings: Data & Screens", "Settings: Users & Permissions", "Admin Setting"). Nothing
     * else moves. A site with none of those groups gets nothing. Who sees them: the system
     * administrators, and only when the feature is used (Features: hidden while it is off).
     *
     * @return void
     */
    public function up()
    {
        $menuTable = config('admin.database.menu_table', 'admin_menu');
        if (!Schema::hasTable($menuTable)) {
            return;
        }
        // menu => the groups, the first one the site has
        $menus = [
            'log_alerts' => ['admin_logs', 'admin'],
            'log_integrity' => ['admin_logs', 'admin'],
            'country_filter' => ['admin_user', 'admin'],
            'document_layout' => ['admin_data', 'admin'],
            'document_issuer' => ['admin_data', 'admin'],
        ];
        foreach ($menus as $name => $groups) {
            if (DB::table($menuTable)->where('menu_type', 'system')->where('menu_name', $name)->exists()) {
                continue;
            }
            $parent = null;
            foreach ($groups as $group) {
                $parent = DB::table($menuTable)->where('menu_type', 'parent_node')->where('menu_name', $group)->orderBy('id')->first();
                if (isset($parent)) {
                    break;
                }
            }
            if (!isset($parent)) {
                continue;
            }
            $define = array_get(\Exceedone\Exment\Model\Define::MENU_SYSTEM_DEFINITION, $name, []);
            DB::table($menuTable)->insert([
                'parent_id' => $parent->id,
                'order' => intval(DB::table($menuTable)->where('parent_id', $parent->id)->max('order')) + 1,
                'title' => \Exceedone\Exment\Model\Menu::systemTitle($name),
                'icon' => array_get($define, 'icon'),
                'uri' => array_get($define, 'uri', $name),
                'menu_type' => 'system',
                'menu_name' => $name,
                'menu_target' => $name,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        // the menus are not removed (someone may have moved or renamed them)
    }
};
