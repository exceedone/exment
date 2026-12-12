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
 *   just before "Master". Only while that group is still as Exment made it: no menu that Exment
 *   puts in another group is in it, and the trash is still after the menus of Exment there.
 * - The safety check (the sending and the answers), a page of every day: from "Admin Setting" to
 *   the group "hr" when the site has it, else to the top. Not when the administrator put it
 *   right next to "Safety check settings", or first in the group (Exment put it at the end).
 * - "Admin Setting" of a site with the three groups of the settings before 8.0.0: the menus used
 *   most first (system settings, features, plugins, appearance, backup), in the order of
 *   MenuArranger::LAYOUT. Only while "System Setting" is still its first menu, all the menus of
 *   Exment in it are still in the order Exment gave them (MenuArranger::ADMIN_ORDER_BEFORE_800),
 *   no menu of the site is among the ones of Exment, and the safety check is not left in it
 *   (the administrator put it there). A site with the groups of 8.0.0 already has that order.
 *
 * Running it again changes nothing more.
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
        if ($this->groupArrangedByHand($table, $from, $trash, $grouped ? MenuArranger::GROUPED_LAYOUT : MenuArranger::LAYOUT)) {
            return;
        }
        DB::table($table)->where('id', $trash->id)->update(['parent_id' => 0, 'order' => MenuArranger::TOP_ORDERS['trash'], 'updated_at' => now()]);
    }

    /**
     * Whether an administrator arranged the group the trash is in (then the trash stays): it has a
     * system menu that Exment puts in another group (e.g. "Appearance" in "Data & screens"), or a
     * menu Exment puts in this group comes after the trash (Exment added the trash at the end).
     *
     * @param array<int, array{0: ?string, 1: array<int, array{0: string, 1: string}>}> $layout
     */
    protected function groupArrangedByHand(string $table, \stdClass $group, \stdClass $trash, array $layout): bool
    {
        // "Admin Setting" of a site without "Data & screens" has every menu of the settings: nothing to tell
        if ($group->menu_name === 'admin') {
            return false;
        }
        $own = [];
        $elsewhere = [];
        foreach ($layout as [$name, $items]) {
            foreach ($items as [$type, $menu]) {
                if ($name === $group->menu_name) {
                    $own[] = $type . '|' . $menu;
                } elseif ($type === 'system' && $menu !== 'trash') {
                    $elsewhere[] = $menu;
                }
            }
        }
        $children = DB::table($table)->where('parent_id', $group->id)->orderBy('order')->orderBy('id')->get()->all();
        $after = false;
        foreach ($children as $row) {
            if (intval($row->id) === intval($trash->id)) {
                $after = true;
                continue;
            }
            $key = $row->menu_type . '|' . $row->menu_name;
            if ($row->menu_type === 'system' && in_array($row->menu_name, $elsewhere, true) && !in_array($key, $own, true)) {
                return true;
            }
            if ($after && in_array($key, $own, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The menu of the sending and the answers of the safety check: the one its installer made
     * (menu_name safety_check), else a menu of its own page (an administrator may have made it
     * again, without a menu_name).
     */
    protected function safetyCheckMenu(string $table): ?\stdClass
    {
        $menu = DB::table($table)->where('menu_type', 'custom')->where('menu_name', 'safety_check')->orderBy('id')->first();
        if ($menu instanceof \stdClass) {
            return $menu;
        }
        foreach (DB::table($table)->where('menu_type', 'custom')->where('uri', 'like', '%safety_check%')->orderBy('id')->get() as $row) {
            $uri = trim(strval(parse_url(strval($row->uri), PHP_URL_PATH)), '/');
            if ($uri === 'safety_check' || str_ends_with($uri, '/safety_check')) {
                return $row;
            }
        }
        return null;
    }

    /**
     * The safety check out of "Admin Setting", where its installer and the migration 2026_11_20 put
     * it (at the end). Not when the administrator put it right next to "Safety check settings" or
     * first in the group.
     */
    protected function moveSafetyCheck(string $table): void
    {
        $menu = $this->safetyCheckMenu($table);
        $admin = $this->group($table, 'admin');
        if (!isset($menu) || !isset($admin) || intval($menu->parent_id) !== intval($admin->id)) {
            return;
        }
        $children = DB::table($table)->where('parent_id', $admin->id)->orderBy('order')->orderBy('id')->get()->values()->all();
        foreach ($children as $index => $row) {
            if (intval($row->id) !== intval($menu->id)) {
                continue;
            }
            if ($index === 0) {
                return;
            }
            foreach ([$index - 1, $index + 1] as $next) {
                if (isset($children[$next]) && $children[$next]->menu_type === 'system' && $children[$next]->menu_name === 'safety_check_setting') {
                    return;
                }
            }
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
        // the safety check still here: the administrator put it there (moveSafetyCheck() takes it
        // out from where Exment put it), so the group is in an order of their own
        $safety = $this->safetyCheckMenu($table);
        if (isset($safety) && intval($safety->parent_id) === intval($admin->id)) {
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

        // "System Setting" first, and all the menus of Exment in the order Exment gave them: any
        // change of the administrator keeps the order they gave
        if (!isset($known['system']) || intval($children[0]->id) !== intval($known['system']->id)) {
            return;
        }
        $before = $this->orderBefore800();
        $current = [];
        foreach (array_keys($known) as $name) {
            if (in_array(strval($name), $before, true)) {
                $current[] = strval($name);
            }
        }
        $expected = [];
        foreach ($before as $name) {
            if (isset($known[$name])) {
                $expected[] = $name;
            }
        }
        if ($current !== $expected) {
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
     * The order of "Admin Setting" Exment gave before 8.0.0.
     *
     * @return string[]
     */
    protected function orderBefore800(): array
    {
        return MenuArranger::ADMIN_ORDER_BEFORE_800;
    }

    /**
     * @return void
     */
    public function down()
    {
        // the menus stay as they are (an administrator may have changed them after the update)
    }
};
