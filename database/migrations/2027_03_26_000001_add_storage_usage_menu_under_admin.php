<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The page "Storage usage" (ISS03075).
     *
     * A new site gets the menu from the system template. Add it to "Admin Setting", right after
     * the log management, when the site has that menu and does not have it yet. Who sees it: the
     * system administrators (Auth\Permission), and only when the feature is used (Features,
     * "storage_usage": hidden while it is off).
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
        if (DB::table($menuTable)->where('menu_type', 'system')->where('menu_name', 'storage_usage')->exists()) {
            return;
        }
        $order = intval(DB::table($menuTable)->where('parent_id', $admin->id)->max('order')) + 1;
        DB::table($menuTable)->insert([
            'parent_id' => $admin->id,
            'order' => $order,
            'title' => \Exceedone\Exment\Model\Menu::systemTitle('storage_usage'),
            'icon' => 'fa-hdd-o',
            'uri' => 'storage_usage',
            'menu_type' => 'system',
            'menu_name' => 'storage_usage',
            'menu_target' => 'storage_usage',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        // right after the log management
        \Exceedone\Exment\Model\Menu::placeSystemMenuAfter('storage_usage', 'log_management');
    }

    /**
     * @return void
     */
    public function down()
    {
        // the menu is not removed (someone may have moved or renamed it)
    }
};
