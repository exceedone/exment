<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The automations (ISS00165): their menu in "Admin Setting" of an installed site, right after
     * "Failed mails and queue" (a new site gets it from the system template). Who sees it: the
     * system administrators (Auth\Permission, "automations"), and only when the feature is used
     * (Features, "automations": hidden while it is off, as it is at first).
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
        if (DB::table($menuTable)->where('menu_type', 'system')->where('menu_name', 'automations')->exists()) {
            return;
        }

        $order = intval(DB::table($menuTable)->where('parent_id', $admin->id)->max('order')) + 1;
        DB::table($menuTable)->insert([
            'parent_id' => $admin->id,
            'order' => $order,
            'title' => \Exceedone\Exment\Model\Menu::systemTitle('automations'),
            'icon' => 'fa-magic',
            'uri' => 'automations',
            'menu_type' => 'system',
            'menu_name' => 'automations',
            'menu_target' => 'automations',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        // right after "Failed mails and queue"
        \Exceedone\Exment\Model\Menu::placeSystemMenuAfter('automations', 'mail_queue');
    }

    /**
     * The menu is removed with the version: the page is not there before it.
     *
     * @return void
     */
    public function down()
    {
        $menuTable = config('admin.database.menu_table', 'admin_menu');
        if (!Schema::hasTable($menuTable)) {
            return;
        }
        DB::table($menuTable)->where('menu_type', 'system')->where('menu_name', 'automations')->delete();
    }
};
