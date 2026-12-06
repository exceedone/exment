<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The older versions thinned out (ISS02982): the page "Thinning of the versions".
     *
     * A new site gets the menu from the system template. Add it to "Admin Setting", right after
     * the backup, when the site has that menu and does not have it yet. Who sees it: the system
     * administrators (Auth\Permission), and only when the feature is used (Features,
     * "version_thinning": hidden while it is off).
     *
     * @return void
     */
    public function up()
    {
        $menuTable = config('admin.database.menu_table', 'admin_menu');
        if (!Schema::hasTable($menuTable)) {
            return;
        }
        $admin = DB::table($menuTable)->where('menu_name', 'admin')->where('menu_type', 'parent_node')->first();
        if (!isset($admin)) {
            return;
        }
        if (DB::table($menuTable)->where('menu_type', 'system')->where('menu_name', 'version_thinning')->exists()) {
            return;
        }
        $order = intval(DB::table($menuTable)->where('parent_id', $admin->id)->max('order')) + 1;
        DB::table($menuTable)->insert([
            'parent_id' => $admin->id,
            'order' => $order,
            'title' => \Exceedone\Exment\Model\Menu::systemTitle('version_thinning'),
            'icon' => 'fa-scissors',
            'uri' => 'version_thinning',
            'menu_type' => 'system',
            'menu_name' => 'version_thinning',
            'menu_target' => 'version_thinning',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        // right after the backup
        \Exceedone\Exment\Model\Menu::placeSystemMenuAfter('version_thinning', 'backup');
    }

    /**
     * @return void
     */
    public function down()
    {
        // the menu is not removed (someone may have moved or renamed it)
    }
};
