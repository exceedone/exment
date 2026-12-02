<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The site design (ISS03011): a menu item can keep the place a person gave it. With the
     * feature "site_theme", the left menu is split into the settings and the screens of every
     * day by the address of each item; an item of the settings that an administrator put in a
     * folder of every day stays there (site_area "site"). The items already put so are marked now.
     *
     * @return void
     */
    public function up()
    {
        $table = config('admin.database.menu_table', 'admin_menu');
        if (!Schema::hasTable($table)) {
            return;
        }
        if (!Schema::hasColumn($table, 'site_area')) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('site_area', 10)->nullable();
            });
        }
        \Exceedone\Exment\Services\Site\SiteMenu::markHandPlaced();
    }

    /**
     * @return void
     */
    public function down()
    {
        $table = config('admin.database.menu_table', 'admin_menu');
        if (Schema::hasTable($table) && Schema::hasColumn($table, 'site_area')) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('site_area');
            });
        }
    }
};
