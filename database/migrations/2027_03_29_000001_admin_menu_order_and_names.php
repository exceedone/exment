<?php

use Exceedone\Exment\Services\MenuArranger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The order and the names of the menu of the settings (ISS03068) on a site made before 8.0.0 (a new
 * site has them from system_template). Only what is still as Exment made it changes; a menu an
 * administrator renamed, gave another icon, moved or ordered stays as it is.
 *
 * - The names: a title that is still exactly the name Exment gave the menu (in one of its languages)
 *   takes the new name in that language ("安否確認設定" -> "安否確認の設定", ...).
 * - The icons: an icon that is still the one Exment gave takes the new one (no two menus with the
 *   same icon: the folded menu shows only the icons).
 * - The trash, a page of every day: from the group of the settings Exment put it in to the top,
 *   just before "Master".
 * - The safety check (the sending and the answers), a page of every day: from "Admin Setting" to
 *   the group "hr" when the site has it, else to the top.
 * - "Admin Setting" of a site with the three groups of the settings before 8.0.0: the menus used
 *   most first (system settings, features, plugins, appearance, backup), in the order of
 *   MenuArranger::LAYOUT. Only while "System Setting" is still its first menu, the menus it had
 *   from the first (system, feature, plugin, backup, tuning, maintenance) are still in the order
 *   Exment gave them, and no menu of the site is among the ones of Exment. A site with the groups
 *   of 8.0.0 already has that order.
 */
return new class extends Migration
{
    /** menu_type => menu_name => [the name Exment gave => the new name] */
    public const TITLES = [
        'system' => [
            'safety_check_setting' => ['安否確認設定' => '安否確認の設定'],
            'meili_setting' => ['全文検索設定' => '全文検索の設定'],
            'login_setting' => ['ログイン設定' => 'ログインの設定', 'Login Setting' => 'Login Settings'],
            'api_setting' => [
                'APIアプリ設定' => 'API アプリの設定',
                'API Setting' => 'API App Settings',
                'API-Einstellungen' => 'Einstellungen der API-Apps',
                'Configuración de API' => 'Configuración de aplicaciones API',
                'API 설정' => 'API 앱 설정',
                'Cài đặt API' => 'Cài đặt ứng dụng API',
                'API 设置' => 'API 应用设置',
            ],
            'version_thinning' => [
                'バージョンの間引き' => 'ファイルの古い版の間引き',
                'Thinning of versions' => 'Thinning of older file versions',
                'Ausdünnen der Versionen' => 'Ausdünnen älterer Dateiversionen',
                'Depuración de versiones' => 'Depuración de versiones anteriores de archivos',
                '버전 정리' => '파일 이전 버전 정리',
                'Tinh giản phiên bản' => 'Tinh giản các phiên bản cũ của tệp',
                '版本精简' => '精简文件的旧版本',
            ],
        ],
        'table' => [
            'mail_template' => ['メールテンプレート' => '通知テンプレート', 'Mẫu email' => 'Mẫu thông báo'],
        ],
        'custom' => [
            'safety_check' => ['安否確認管理' => '安否確認', 'Quản lý xác nhận an toàn' => 'Xác nhận an toàn'],
        ],
    ];

    /** menu_type => menu_name => [the icon Exment gave, the new one] */
    public const ICONS = [
        'system' => [
            'log_management' => ['fa-archive', 'fa-list-alt'],
            'log_alerts' => ['fa-bell', 'fa-exclamation-triangle'],
            'guests' => ['fa-user-secret', 'fa-id-card-o'],
            'access_reviews' => ['fa-check-square-o', 'fa-calendar-check-o'],
            'maintenance' => ['fa-wrench', 'fa-pause'],
            'cell_style_preset' => ['fa-paint-brush', 'fa-eyedropper'],
            'backup' => ['fa-database', 'fa-floppy-o'],
        ],
        'parent_node' => [
            'admin_user' => ['fa-users', 'fa-user-circle'],
        ],
    ];

    /** The menus "Admin Setting" had from the first, in the order Exment gave them (the arranger and the updates alike). */
    public const FIRST_ADMIN_MENUS = ['system', 'feature', 'plugin', 'backup', 'tuning', 'maintenance'];

    /** The menus of Exment in "Admin Setting" that are not in MenuArranger::LAYOUT: they may be among the others. */
    public const OTHER_EXMENT_MENUS = ['table|system_logs', 'custom|safety_check'];

    /**
     * @return void
     */
    public function up()
    {
        $table = config('admin.database.menu_table', 'admin_menu');
        if (!Schema::hasTable($table) || !DB::table($table)->exists()) {
            return;
        }
        DB::transaction(function () use ($table) {
            $this->titles($table);
            $this->icons($table);
            $this->moveTrash($table);
            $this->moveSafetyCheck($table);
            $this->orderAdminSetting($table);
        });
    }

    protected function titles(string $table): void
    {
        foreach (static::TITLES as $type => $menus) {
            foreach ($menus as $name => $titles) {
                foreach ($titles as $from => $to) {
                    DB::table($table)->where('menu_type', $type)->where('menu_name', $name)->where('title', $from)
                        ->update(['title' => $to, 'updated_at' => now()]);
                }
            }
        }
    }

    protected function icons(string $table): void
    {
        foreach (static::ICONS as $type => $menus) {
            foreach ($menus as $name => [$from, $to]) {
                DB::table($table)->where('menu_type', $type)->where('menu_name', $name)->where('icon', $from)
                    ->update(['icon' => $to, 'updated_at' => now()]);
            }
        }
    }

    protected function group(string $table, string $name): ?\stdClass
    {
        $row = DB::table($table)->where('menu_type', 'parent_node')->where('menu_name', $name)->orderBy('id')->first();
        return $row instanceof \stdClass ? $row : null;
    }

    /**
     * The trash at the top, only from the group Exment put it in: "Tools" on a site with the groups
     * of 8.0.0, else "Data & screens" (or "Admin Setting" on a site without it).
     */
    protected function moveTrash(string $table): void
    {
        $trash = DB::table($table)->where('menu_type', 'system')->where('menu_name', 'trash')->orderBy('id')->first();
        if (!isset($trash) || intval($trash->parent_id) === 0) {
            return;
        }
        $grouped = (new MenuArranger())->siteGrouped();
        $from = $grouped ? $this->group($table, 'admin_tools') : ($this->group($table, 'admin_data') ?? $this->group($table, 'admin'));
        if (!isset($from) || intval($from->id) !== intval($trash->parent_id)) {
            return;
        }
        DB::table($table)->where('id', $trash->id)->update(['parent_id' => 0, 'order' => MenuArranger::TOP_ORDERS['trash'], 'updated_at' => now()]);
    }

    /**
     * The safety check out of "Admin Setting", where its installer and the migration 2026_11_20 put it.
     */
    protected function moveSafetyCheck(string $table): void
    {
        $menu = DB::table($table)->where('menu_type', 'custom')->where('menu_name', 'safety_check')->orderBy('id')->first();
        $admin = $this->group($table, 'admin');
        if (!isset($menu) || !isset($admin) || intval($menu->parent_id) !== intval($admin->id)) {
            return;
        }
        $hr = $this->group($table, 'hr');
        if (isset($hr)) {
            $order = intval(DB::table($table)->where('parent_id', $hr->id)->max('order')) + 1;
            DB::table($table)->where('id', $menu->id)->update(['parent_id' => $hr->id, 'order' => $order, 'updated_at' => now()]);
            return;
        }
        DB::table($table)->where('id', $menu->id)->update(['parent_id' => 0, 'order' => \Exceedone\Exment\Services\SafetyCheck\SafetyCheckInstaller::TOP_ORDER, 'updated_at' => now()]);
    }

    /**
     * "Admin Setting" of a site with the settings before 8.0.0 in the order of MenuArranger::LAYOUT,
     * while it is still in an order Exment gave it.
     */
    protected function orderAdminSetting(string $table): void
    {
        if ((new MenuArranger())->siteGrouped()) {
            return;
        }
        $admin = $this->group($table, 'admin');
        if (!isset($admin)) {
            return;
        }
        $layout = [];
        foreach (MenuArranger::LAYOUT as [$group, $items]) {
            if ($group === 'admin') {
                foreach ($items as [$type, $name]) {
                    $layout[] = $name;
                }
            }
        }

        $children = DB::table($table)->where('parent_id', $admin->id)->orderBy('order')->orderBy('id')->get()->all();
        if (count($children) === 0) {
            return;
        }
        $known = [];
        $others = [];
        $site = false;
        foreach ($children as $row) {
            if ($row->menu_type === 'system' && in_array($row->menu_name, $layout, true) && !isset($known[$row->menu_name])) {
                $known[$row->menu_name] = $row;
                // a menu of the site before one of Exment: the administrator put it there
                if ($site) {
                    return;
                }
                continue;
            }
            $others[] = $row;
            // a page of the system (e.g. one an update added at the end) or another menu of Exment is not the site's
            $site = $site || ($row->menu_type !== 'system' && !in_array($row->menu_type . '|' . $row->menu_name, static::OTHER_EXMENT_MENUS, true));
        }

        // "System Setting" first, and the menus of the first in the order Exment gave them
        if (!isset($known['system']) || intval($children[0]->id) !== intval($known['system']->id)) {
            return;
        }
        $first = array_values(array_filter(array_keys($known), function ($name) {
            return in_array($name, static::FIRST_ADMIN_MENUS, true);
        }));
        $expected = array_values(array_filter(static::FIRST_ADMIN_MENUS, function ($name) use ($known) {
            return isset($known[$name]);
        }));
        if ($first !== $expected) {
            return;
        }

        $order = 1;
        foreach ($layout as $name) {
            if (isset($known[$name])) {
                DB::table($table)->where('id', $known[$name]->id)->update(['order' => $order++]);
            }
        }
        // the others after them, in their order
        foreach ($others as $row) {
            DB::table($table)->where('id', $row->id)->update(['order' => $order++]);
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        // the menus stay as they are (an administrator may have changed them after the update)
    }
};
