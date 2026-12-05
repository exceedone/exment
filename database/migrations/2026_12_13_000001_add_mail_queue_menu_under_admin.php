<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The page "Failed mails and queue": its menu in "Admin Setting" of an installed site, right
     * after the log management (a new site gets it from the system template). Who sees it: the
     * system administrators (Auth\Permission, "mail_queue"), and only when the feature is used
     * (Features, "mail_queue": hidden while it is off).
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
        if (DB::table($menuTable)->where('menu_type', 'system')->where('menu_name', 'mail_queue')->exists()) {
            return;
        }

        $order = intval(DB::table($menuTable)->where('parent_id', $admin->id)->max('order')) + 1;
        DB::table($menuTable)->insert([
            'parent_id' => $admin->id,
            'order' => $order,
            'title' => \Exceedone\Exment\Model\Menu::systemTitle('mail_queue'),
            'icon' => 'fa-envelope',
            'uri' => 'mail_queue',
            'menu_type' => 'system',
            'menu_name' => 'mail_queue',
            'menu_target' => 'mail_queue',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        // right after the log management
        \Exceedone\Exment\Model\Menu::placeSystemMenuAfter('mail_queue', 'log_management');
    }

    /**
     * @return void
     */
    public function down()
    {
        // the menu is not removed (someone may have moved or renamed it)
    }
};
