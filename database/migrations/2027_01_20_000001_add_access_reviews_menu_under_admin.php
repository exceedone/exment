<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The periodic review of the permissions (ISS00151): the page "Review of permissions".
     *
     * A new site gets the menu from the system template. Add it to "Admin Setting", right after
     * the accounts not used, when the site has that menu and does not have it yet. Who sees it: the system
     * administrators (Auth\Permission), and only when the feature is used (Features,
     * "access_review": hidden while it is off; the menu also for a user with people to review).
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
        if (DB::table($menuTable)->where('menu_type', 'system')->where('menu_name', 'access_reviews')->exists()) {
            return;
        }
        $order = intval(DB::table($menuTable)->where('parent_id', $admin->id)->max('order')) + 1;
        DB::table($menuTable)->insert([
            'parent_id' => $admin->id,
            'order' => $order,
            'title' => \Exceedone\Exment\Model\Menu::systemTitle('access_reviews'),
            'icon' => 'fa-check-square-o',
            'uri' => 'access_reviews',
            'menu_type' => 'system',
            'menu_name' => 'access_reviews',
            'menu_target' => 'access_reviews',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        // right after the accounts not used
        \Exceedone\Exment\Model\Menu::placeSystemMenuAfter('access_reviews', 'account_inactivity');
    }

    /**
     * @return void
     */
    public function down()
    {
        // the menu is not removed (someone may have moved or renamed it)
    }
};
