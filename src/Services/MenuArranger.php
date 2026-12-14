<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\DB;

/**
 * "Arrange in the standard order" of the menu screen (ISS02819): puts the
 * menus of Exment and of the official plugins where a new site has them (the
 * groups of the feature map, the three settings), also on a site whose menu
 * an administrator arranged, or that has other menus among them (Exment SaaS).
 *
 * - Only the menus known here move (the system menus, the tables of the system
 *   template, the official plugins). A menu made by the site, a table menu and
 *   any other menu stays where it is, in its order, and so do the menus under
 *   a group that moves.
 * - Nothing is removed. The groups are made when missing (Menu::groupParentId()).
 * - The titles of "HOME", "Manage Master" and "Admin Setting" change only while
 *   they are still the ones Exment gave them.
 * - The menu as it was before is kept (System::menu_arrange_backup), and
 *   restore() puts it back.
 * - A site made with the menu of 8.0.0 (the settings in the eight groups of
 *   the admin screens, ISS03082) is arranged in those groups (GROUPED_LAYOUT);
 *   a site with the three groups of the settings before, in those (LAYOUT),
 *   unless its administrator chooses the groups of 8.0.0 (new self(true)).
 *   Then the three groups of the settings before take the names of 8.0.0
 *   while they still have the names Exment gave them; "Undo" puts back the
 *   names too, and removes the groups it made.
 */
class MenuArranger
{
    /** [group (null: the top), menus in this order: [menu_type, menu_name]] */
    public const LAYOUT = [
        [null, [['system', 'home'], ['system', 'trash']]],
        ['groupware', [['system', 'file_server'], ['custom', 'exment_groupware_mail']]],
        ['master', [['table', 'base_info'], ['table', 'organization'], ['table', 'user'], ['table', 'information']]],
        ['admin_data', [['system', 'custom_table'], ['system', 'studio'], ['system', 'menu'], ['system', 'workflow'], ['table', 'mail_template'], ['system', 'cell_style_preset'], ['system', 'template']]],
        ['admin_user', [['system', 'loginuser'], ['system', 'role_group'], ['system', 'login_setting'], ['system', 'api_setting'], ['system', 'operation_log']]],
        // the ones used most first (ISS03068): the system settings, the features, the plugins, the appearance, the backup
        ['admin', [['system', 'system'], ['system', 'feature'], ['system', 'plugin'], ['system', 'appearance'], ['system', 'backup'], ['system', 'safety_check_setting'], ['system', 'meili_setting'], ['system', 'tuning'], ['system', 'maintenance'], ['system', 'scheduled_jobs'], ['system', 'mail_queue'], ['system', 'version_thinning'], ['system', 'storage_usage'], ['system', 'sync'], ['system', 'automations'], ['system', 'guests'], ['system', 'account_inactivity'], ['system', 'access_reviews'], ['system', 'log_management'], ['system', 'insights'], ['system', 'security_check'], ['system', 'storage_conversion']]],
    ];

    /**
     * The order of "admin" in LAYOUT before 8.0.0 (ISS03068). The migration 2027_03_29_000001 puts
     * "Admin Setting" of a site in the order of LAYOUT only while it is still in an order Exment
     * gave it (this one, or the one of the updates): never a group an administrator ordered.
     */
    public const ADMIN_ORDER_BEFORE_800 = ['system', 'safety_check_setting', 'meili_setting', 'feature', 'plugin', 'backup', 'version_thinning', 'tuning', 'security_check', 'scheduled_jobs', 'sync', 'guests', 'account_inactivity', 'access_reviews', 'log_management', 'storage_usage', 'mail_queue', 'automations', 'insights', 'maintenance', 'storage_conversion'];

    /**
     * The menus at the top and their order there (ISS03068): the trash is a page of every day
     * (AreaMap: site), so it is just before "Master" (90), not in a group of the settings.
     */
    public const TOP_ORDERS = ['home' => 1, 'trash' => 89];

    /** The settings, after the groups of the feature map (master is 90). */
    public const SETTINGS = ['admin_data' => ['fa-th-large', 91], 'admin_user' => ['fa-user-circle', 92], 'admin' => ['fa-cogs', 93]];

    /**
     * The menu of a new site since 8.0.0 (system_template, ISS03082): the settings in the eight
     * groups of the admin screens (the same groups as the admin area of 7.5). "admin" keeps its
     * name (Admin: Settings), so what an update or a feature adds under it still finds it.
     */
    public const GROUPED_LAYOUT = [
        [null, [['system', 'home'], ['system', 'trash']]],
        ['groupware', [['system', 'file_server'], ['custom', 'exment_groupware_mail']]],
        ['master', [['table', 'base_info'], ['table', 'organization'], ['table', 'user'], ['table', 'information']]],
        ['admin_data', [['system', 'custom_table'], ['system', 'studio'], ['system', 'template'], ['system', 'cell_style_preset'], ['table', 'mail_template'], ['system', 'document_layout'], ['system', 'document_issuer'], ['system', 'meili_setting']]],
        ['admin_user', [['system', 'loginuser'], ['system', 'role_group'], ['system', 'login_setting'], ['system', 'guests'], ['system', 'account_inactivity'], ['system', 'access_reviews'], ['system', 'api_setting'], ['system', 'country_filter']]],
        ['admin_automation', [['system', 'workflow'], ['system', 'automations'], ['system', 'scheduled_jobs'], ['system', 'sync']]],
        ['admin_appearance', [['system', 'appearance'], ['system', 'menu']]],
        ['admin_plugins', [['system', 'plugin']]],
        ['admin', [['system', 'system'], ['system', 'feature'], ['system', 'safety_check_setting'], ['system', 'tuning'], ['system', 'maintenance'], ['system', 'storage_conversion']]],
        ['admin_logs', [['system', 'log_management'], ['system', 'operation_log'], ['system', 'log_alerts'], ['system', 'log_integrity'], ['system', 'insights'], ['system', 'security_check']]],
        ['admin_tools', [['system', 'backup'], ['system', 'version_thinning'], ['system', 'storage_usage'], ['system', 'mail_queue']]],
    ];

    /** The groups of GROUPED_LAYOUT: [icon, order at the top, lang key of the title]. */
    public const ADMIN_GROUPS = [
        'admin_data' => ['fa-table', 91, 'menu.admin_groups.data'],
        // not fa-users: the group "hr" has it (ISS03068)
        'admin_user' => ['fa-user-circle', 92, 'menu.admin_groups.users'],
        'admin_automation' => ['fa-random', 93, 'menu.admin_groups.automation'],
        'admin_appearance' => ['fa-paint-brush', 94, 'menu.admin_groups.appearance'],
        'admin_plugins' => ['fa-plug', 95, 'menu.admin_groups.plugins'],
        'admin' => ['fa-cogs', 96, 'menu.admin_groups.settings'],
        'admin_logs' => ['fa-history', 97, 'menu.admin_groups.logs'],
        'admin_tools' => ['fa-wrench', 98, 'menu.admin_groups.tools'],
    ];

    /** The groups only GROUPED_LAYOUT has: a site with one of them has the menu of 8.0.0. */
    public const GROUPS_SINCE_740 = ['admin_automation', 'admin_appearance', 'admin_plugins', 'admin_logs', 'admin_tools'];

    /** The menus of the official plugins: [plugin_name => group]. */
    public const PLUGIN_GROUPS = ['ExmentPM' => 'project', 'ExmentSupportDesk' => 'it_support', 'ExmentCRM' => 'sales', 'ExmentSales' => 'sales', 'ExmentGA' => 'hr'];

    /** Titles that change while they are still the ones Exment gave: menu_name => [titles of Exment, lang key of the new one] */
    public const TITLES = [
        'home' => [['HOME', 'Home'], 'menu.arrange.title_home'],
        'master' => [['マスター管理', 'Manage Master', 'Master', 'マスタ'], 'menu.arrange.title_master'],
        'admin' => [['管理者設定', 'Admin Setting'], 'menu.system_definitions.admin_system'],
    ];

    /** The groups of the settings before 8.0.0 that GROUPED_LAYOUT keeps, with the lang key of their names then. */
    public const GROUPS_BEFORE_740 = ['admin_data' => 'admin_data', 'admin_user' => 'admin_user', 'admin' => 'admin_system'];

    protected string $table;

    /**
     * @var bool|null true: the groups of 8.0.0 (GROUPED_LAYOUT), false: the layout before, null: the one the site has
     */
    protected ?bool $groupedLayout;

    /**
     * @param bool|null $grouped true: arrange in the groups of 8.0.0 (an administrator chose it), null: in the layout the site has
     */
    public function __construct(?bool $grouped = null)
    {
        $this->table = config('admin.database.menu_table', 'admin_menu');
        $this->groupedLayout = $grouped;
    }

    /**
     * Whether the site has the menu of 8.0.0 (the eight groups of the admin screens).
     */
    public function siteGrouped(): bool
    {
        return DB::table($this->table)->where('menu_type', MenuType::PARENT_NODE)->whereIn('menu_name', static::GROUPS_SINCE_740)->exists();
    }

    /**
     * Whether this arranges in the groups of 8.0.0: when chosen, else when the site has them.
     */
    public function grouped(): bool
    {
        return $this->groupedLayout ?? $this->siteGrouped();
    }

    /**
     * The layout of this site: GROUPED_LAYOUT on a site with the menu of 8.0.0, else LAYOUT.
     *
     * @return array<int, array{0: ?string, 1: array<int, array{0: string, 1: string}>}>
     */
    public function layout(): array
    {
        return $this->grouped() ? static::GROUPED_LAYOUT : static::LAYOUT;
    }

    /**
     * The group a system menu has in the menu of 8.0.0, when the site has that menu and that
     * group (for a menu made later, e.g. when a feature is turned on), else null.
     */
    public static function groupOf(string $menuName): ?string
    {
        $arranger = new self();
        if (!$arranger->siteGrouped()) {
            return null;
        }
        foreach (static::GROUPED_LAYOUT as [$group, $items]) {
            if (!isset($group) || !in_array(['system', $menuName], $items, true)) {
                continue;
            }
            $exists = DB::table($arranger->table)->where('menu_type', MenuType::PARENT_NODE)->where('menu_name', $group)->exists();
            return $exists ? $group : null;
        }
        return null;
    }

    /**
     * The title of a group of the admin screens in the language of the site.
     */
    public static function adminGroupTitle(string $group): string
    {
        $key = static::ADMIN_GROUPS[$group][2] ?? null;
        if (!isset($key)) {
            return Menu::systemTitle($group);
        }
        foreach (array_unique([Menu::siteLocale(), strval(app()->getLocale()), 'en']) as $locale) {
            $title = trans('exment::exment.' . $key, [], $locale);
            if (is_string($title) && $title !== '' && !str_starts_with($title, 'exment::')) {
                return $title;
            }
        }
        return $group;
    }

    /**
     * What arrange() would do, for the screen: rows of [title, from, to].
     *
     * @return array<int, array{title: string, from: string, to: string}>
     */
    public function plan(): array
    {
        $rows = DB::table($this->table)->get()->keyBy('id');
        $title = function ($id) use ($rows) {
            if (intval($id) === 0) {
                return exmtrans('menu.arrange.top');
            }
            $row = $rows->get($id);
            return isset($row) ? strval($row->title) : '';
        };
        $changes = [];
        foreach ($this->moves() as $move) {
            $row = $rows->get($move['id']);
            if (!isset($row)) {
                continue;
            }
            $toParent = isset($move['group']) ? $this->groupTitle($move['group'], $rows) : exmtrans('menu.arrange.top');
            $from = $title($row->parent_id);
            if ($from !== $toParent) {
                $changes[] = ['title' => strval($row->title), 'from' => $from, 'to' => $toParent];
            }
        }
        foreach ($this->titleChanges() as $id => $new) {
            $changes[] = ['title' => strval($rows->get($id)->title), 'from' => strval($rows->get($id)->title), 'to' => $new];
        }
        return $changes;
    }

    /**
     * Arrange the menu. The menu before is kept for restore().
     */
    public function arrange(): int
    {
        $before = DB::table($this->table)->get(['id', 'parent_id', 'order', 'title'])->map(function ($row) {
            return ['id' => intval($row->id), 'parent_id' => intval($row->parent_id), 'order' => intval($row->order), 'title' => strval($row->title)];
        })->all();
        $existing = DB::table($this->table)->pluck('id')->map(function ($id) {
            return intval($id);
        })->all();

        $count = 0;
        DB::transaction(function () use (&$count) {
            $titles = $this->titleChanges();
            foreach ($this->moves() as $move) {
                $parent = isset($move['group']) ? $this->groupId($move['group']) : 0;
                DB::table($this->table)->where('id', $move['id'])->update(['parent_id' => $parent, 'order' => $move['order'], 'updated_at' => now()]);
                $count++;
            }
            foreach ($titles as $id => $title) {
                DB::table($this->table)->where('id', $id)->update(['title' => $title, 'updated_at' => now()]);
                $count++;
            }
            $this->orderTop();
        });

        $made = DB::table($this->table)->whereNotIn('id', $existing)->pluck('id')->map(function ($id) {
            return intval($id);
        })->all();
        System::menu_arrange_backup(['at' => now()->toDateTimeString(), 'rows' => $before, 'made' => $made]);
        System::clearCache();
        return $count;
    }

    public function canRestore(): bool
    {
        return count(array_get($this->backup(), 'rows', [])) > 0;
    }

    /**
     * Put the menu back as it was before arrange(): the parents, orders and
     * titles of the menus that are still there; the groups arrange() made go
     * when nothing is left in them.
     */
    public function restore(): bool
    {
        $backup = $this->backup();
        $rows = array_get($backup, 'rows', []);
        if (count($rows) === 0) {
            return false;
        }
        DB::transaction(function () use ($rows, $backup) {
            foreach ($rows as $row) {
                DB::table($this->table)->where('id', $row['id'])->update(['parent_id' => $row['parent_id'], 'order' => $row['order'], 'title' => $row['title']]);
            }
            foreach (array_get($backup, 'made', []) as $id) {
                if (!DB::table($this->table)->where('parent_id', $id)->exists()) {
                    DB::table($this->table)->where('id', $id)->delete();
                }
            }
        });
        System::menu_arrange_backup([]);
        System::clearCache();
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    protected function backup(): array
    {
        // straight from the table: the settings are cached for the request, and
        // the screen reads them right after arrange() or restore() wrote them
        $value = DB::table((new System())->getTable())->where('system_name', 'menu_arrange_backup')->value('system_value');
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        return is_array($value) ? $value : [];
    }

    /**
     * The known menus of the site and where they go: [id, group, order].
     *
     * @return array<int, array{id: int, group: ?string, order: int}>
     */
    protected function moves(): array
    {
        $moves = [];
        foreach ($this->layout() as [$group, $items]) {
            $order = 1;
            foreach ($items as [$type, $name]) {
                $row = DB::table($this->table)->where('menu_type', $type)->where('menu_name', $name)->orderBy('id')->first();
                if (!isset($row)) {
                    continue;
                }
                $moves[] = ['id' => intval($row->id), 'group' => $group, 'order' => $group === null ? (static::TOP_ORDERS[$name] ?? 1) : $order++];
            }
        }
        // the official plugins: their menu at the top or in a group of its own goes into the group of the feature map
        foreach (static::PLUGIN_GROUPS as $pluginName => $group) {
            $pluginId = DB::table('plugins')->where('plugin_name', $pluginName)->value('id');
            if (!isset($pluginId)) {
                continue;
            }
            $row = DB::table($this->table)->where('menu_type', MenuType::PLUGIN)->where('menu_target', strval($pluginId))->orderBy('id')->first();
            if (isset($row)) {
                $moves[] = ['id' => intval($row->id), 'group' => $group, 'order' => 1];
            }
        }
        return $moves;
    }

    /**
     * @return array<int, string> id => new title
     */
    protected function titleChanges(): array
    {
        $site = Menu::siteLocale();
        $changes = [];
        foreach (static::TITLES as $name => [$defaults, $key]) {
            $type = $name === 'home' ? 'system' : 'parent_node';
            $row = DB::table($this->table)->where('menu_type', $type)->where('menu_name', $name)->first();
            if (!isset($row)) {
                continue;
            }
            $known = array_merge($defaults, [strval(trans('exment::exment.menu.system_definitions.' . $name, [], $site))]);
            $new = strval(trans('exment::exment.' . $key, [], $site));
            if (in_array(strval($row->title), $known, true) && $row->title !== $new) {
                $changes[intval($row->id)] = $new;
            }
        }
        if ($this->grouped()) {
            $changes = $this->groupTitleChanges() + $changes;
        }
        return $changes;
    }

    /**
     * The groups of the settings before 8.0.0 kept by GROUPED_LAYOUT: the names of 8.0.0, while
     * they still have a name Exment gave them (in any language).
     *
     * @return array<int, string> id => new title
     */
    protected function groupTitleChanges(): array
    {
        $changes = [];
        foreach (static::GROUPS_BEFORE_740 as $name => $key) {
            $row = DB::table($this->table)->where('menu_type', MenuType::PARENT_NODE)->where('menu_name', $name)->orderBy('id')->first();
            if (!isset($row)) {
                continue;
            }
            $keys = $name === 'admin' ? [$key, 'admin'] : [$key];
            $known = $name === 'admin' ? static::TITLES['admin'][0] : [];
            foreach (MenuTitle::locales() as $locale) {
                foreach ($keys as $k) {
                    $title = trans('exment::exment.menu.system_definitions.' . $k, [], $locale);
                    if (is_string($title) && $title !== '') {
                        $known[] = $title;
                    }
                }
            }
            $new = static::adminGroupTitle($name);
            if (in_array(strval($row->title), $known, true) && $row->title !== $new) {
                $changes[intval($row->id)] = $new;
            }
        }
        return $changes;
    }

    /**
     * The id of a group: a group of the feature map, or one of the settings (made when missing).
     */
    protected function groupId(string $group): int
    {
        if (array_key_exists($group, Define::MENU_GROUP_DEFINITION)) {
            return intval(Menu::groupParentId($group));
        }
        $id = DB::table($this->table)->where('menu_type', MenuType::PARENT_NODE)->where('menu_name', $group)->value('id');
        if (isset($id)) {
            return intval($id);
        }
        if ($this->grouped()) {
            [$icon, $order] = static::ADMIN_GROUPS[$group];
            $title = static::adminGroupTitle($group);
        } else {
            [$icon, $order] = static::SETTINGS[$group];
            $title = Menu::systemTitle($group);
        }
        return intval(DB::table($this->table)->insertGetId([
            'parent_id' => 0, 'order' => $order, 'title' => $title, 'icon' => $icon, 'uri' => null,
            'menu_type' => MenuType::PARENT_NODE, 'menu_name' => $group, 'menu_target' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    /**
     * @param \Illuminate\Support\Collection<int|string, \stdClass> $rows
     */
    protected function groupTitle(string $group, $rows): string
    {
        $row = $rows->first(function ($row) use ($group) {
            return $row->menu_type === MenuType::PARENT_NODE && $row->menu_name === $group;
        });
        if (isset($row)) {
            return strval($row->title);
        }
        if ($this->grouped() && array_key_exists($group, static::ADMIN_GROUPS)) {
            return static::adminGroupTitle($group);
        }
        return Menu::systemTitle($group === 'admin' ? 'admin_system' : $group);
    }

    /**
     * The top level in the order of the feature map: the home, the groups,
     * then the settings. Other menus at the top keep their place among them.
     */
    protected function orderTop(): void
    {
        $orders = static::TOP_ORDERS;
        foreach (Define::MENU_GROUP_DEFINITION as $name => $define) {
            $orders[$name] = $define['order'];
        }
        $grouped = $this->grouped();
        foreach ($grouped ? static::ADMIN_GROUPS : static::SETTINGS as $name => $define) {
            $orders[$name] = $define[1];
        }
        foreach ($orders as $name => $order) {
            DB::table($this->table)->where('parent_id', 0)->where('menu_name', $name)->update(['order' => $order]);
        }
        // what stays in "Admin Setting" after the known ones, in its order
        $admin = DB::table($this->table)->where('menu_type', MenuType::PARENT_NODE)->where('menu_name', 'admin')->value('id');
        if (isset($admin)) {
            $layout = $grouped ? static::GROUPED_LAYOUT : static::LAYOUT;
            $items = [];
            foreach ($layout as [$group, $groupItems]) {
                if ($group === 'admin') {
                    $items = $groupItems;
                }
            }
            $known = array_map(function ($pair) {
                return $pair[1];
            }, $items);
            $others = DB::table($this->table)->where('parent_id', $admin)->whereNotIn('menu_name', $known)->orderBy('order')->orderBy('id')->get();
            $order = count($known) + 1;
            foreach ($others as $row) {
                DB::table($this->table)->where('id', $row->id)->update(['order' => $order++]);
            }
        }
    }
}
