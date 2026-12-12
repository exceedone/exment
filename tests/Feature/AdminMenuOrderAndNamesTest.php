<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\MenuArranger;
use Exceedone\Exment\Services\MenuTitle;
use Exceedone\Exment\Services\SafetyCheck\SafetyCheckInstaller;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\DB;

/**
 * The order and the names of the menu of the settings (ISS03068): a new site has them from
 * system_template; a site made before gets them from the migration 2027_03_29_000001, only for
 * what is still as Exment made it.
 */
class AdminMenuOrderAndNamesTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;
    use OldAdminMenuTrait;

    protected const MIGRATION = '2027_03_29_000001_admin_menu_order_and_names.php';

    protected const LOCALES = ['en', 'ja', 'de', 'es', 'ko', 'vi', 'zh_CN'];

    /** The order of "admin" of the layout before 8.0.0 with the names of before (ja). */
    protected const OLD_TITLES = [
        'safety_check_setting' => '安否確認設定',
        'meili_setting' => '全文検索設定',
        'login_setting' => 'ログイン設定',
        'api_setting' => 'API Setting',
        'version_thinning' => 'バージョンの間引き',
    ];

    protected const NEW_TITLES = [
        'safety_check_setting' => '安否確認の設定',
        'meili_setting' => '全文検索の設定',
        'login_setting' => 'ログインの設定',
        'api_setting' => 'API App Settings',
        'version_thinning' => 'ファイルの古い版の間引き',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        MenuTitle::reset();
    }

    protected function migrate(): void
    {
        $migration = require exment_package_path('database/migrations/' . static::MIGRATION);
        $migration->up();
    }

    protected function groupId(string $name): ?int
    {
        $id = DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', $name)->value('id');
        return isset($id) ? intval($id) : null;
    }

    /**
     * @return string[]
     */
    protected function children(string $parent): array
    {
        return DB::table('admin_menu')->where('parent_id', $this->groupId($parent))->orderBy('order')->orderBy('id')->pluck('menu_name')->map(function ($name) {
            return strval($name);
        })->all();
    }

    protected function row(string $type, string $name): ?\stdClass
    {
        $row = DB::table('admin_menu')->where('menu_type', $type)->where('menu_name', $name)->orderBy('id')->first();
        return $row instanceof \stdClass ? $row : null;
    }

    protected function systemRow(string $name): \stdClass
    {
        $row = $this->row('system', $name);
        if (!isset($row)) {
            $id = DB::table('admin_menu')->insertGetId([
                'parent_id' => 0, 'order' => 99, 'title' => $name, 'icon' => '', 'uri' => Define::MENU_SYSTEM_DEFINITION[$name]['uri'],
                'menu_type' => 'system', 'menu_name' => $name, 'menu_target' => $name, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $row = DB::table('admin_menu')->where('id', $id)->first();
        }
        $this->assertNotNull($row, $name);
        return $row;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function snapshot(): array
    {
        return DB::table('admin_menu')->orderBy('id')->get(['id', 'parent_id', 'order', 'title', 'icon'])->map(function ($row) {
            return (array) $row;
        })->all();
    }

    /**
     * A site with the three groups of the settings before 8.0.0, as Exment left it: "Admin
     * Setting" in the order before, the names and the icons of before, the trash in "Data &
     * screens", the safety check in "Admin Setting".
     */
    protected function makeSiteBefore800(): void
    {
        $this->makeOldAdminMenu();
        (new MenuArranger(false))->arrange();
        $this->assertFalse((new MenuArranger())->siteGrouped());
        $admin = $this->groupId('admin');
        $this->assertNotNull($admin);

        $order = 1;
        foreach (array_merge(MenuArranger::ADMIN_ORDER_BEFORE_800, ['appearance']) as $name) {
            DB::table('admin_menu')->where('id', $this->systemRow($name)->id)->update(['parent_id' => $admin, 'order' => $order++]);
        }
        foreach (static::OLD_TITLES as $name => $title) {
            DB::table('admin_menu')->where('id', $this->systemRow($name)->id)->update(['title' => $title]);
        }
        foreach (['guests' => 'fa-user-secret', 'backup' => 'fa-database', 'maintenance' => 'fa-wrench'] as $name => $icon) {
            DB::table('admin_menu')->where('id', $this->systemRow($name)->id)->update(['icon' => $icon]);
        }
        DB::table('admin_menu')->where('id', $this->groupId('admin_user'))->update(['icon' => 'fa-users']);

        $data = $this->groupId('admin_data');
        $this->assertNotNull($data);
        DB::table('admin_menu')->where('id', $this->systemRow('trash')->id)->update(['parent_id' => $data, 'order' => 50]);

        SafetyCheckInstaller::ensureMenu();
        DB::table('admin_menu')->where('menu_type', 'custom')->where('menu_name', 'safety_check')->update(['parent_id' => $admin, 'order' => $order++, 'title' => '安否確認管理']);
        // a site without the group "hr" (HR & General affairs)
        DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'hr')->update(['menu_name' => 'hr_of_the_test']);
    }

    public function testANewSiteHasTheOrderAndTheNames(): void
    {
        // the trash at the top, before "Master"; not in a group of the settings
        $trash = $this->row('system', 'trash');
        $this->assertNotNull($trash);
        $this->assertSame(0, intval($trash->parent_id));
        $this->assertSame(MenuArranger::TOP_ORDERS['trash'], intval($trash->order));
        $roots = DB::table('admin_menu')->where('parent_id', 0)->orderBy('order')->orderBy('id')->pluck('menu_name')->map(function ($name) {
            return strval($name);
        })->all();
        $this->assertSame(['home', 'trash', 'master', 'admin_data'], array_values(array_intersect($roots, ['home', 'trash', 'master', 'admin_data'])));
        $this->assertSame(['backup', 'version_thinning', 'storage_usage', 'mail_queue'], $this->children('admin_tools'));
        $this->assertSame(['system', 'feature', 'safety_check_setting', 'tuning', 'maintenance', 'storage_conversion'], array_values(array_intersect($this->children('admin'), ['system', 'feature', 'safety_check_setting', 'tuning', 'maintenance', 'storage_conversion'])));

        // the icons of the system menus
        foreach (['guests' => 'fa-street-view', 'access_reviews' => 'fa-calendar-check-o', 'log_management' => 'fa-list-alt', 'log_alerts' => 'fa-exclamation-triangle', 'maintenance' => 'fa-pause', 'cell_style_preset' => 'fa-eyedropper', 'backup' => 'fa-floppy-o'] as $name => $icon) {
            $this->assertSame($icon, Define::MENU_SYSTEM_DEFINITION[$name]['icon'], $name);
            $row = $this->row('system', $name);
            $this->assertNotNull($row, $name);
            $this->assertSame($icon, $row->icon, $name);
        }
        $this->assertSame('fa-user-circle', $this->row('parent_node', 'admin_user')->icon ?? null);

        // the migration has nothing to change on a new site
        $before = $this->snapshot();
        $this->migrate();
        $this->assertEquals($before, $this->snapshot());
    }

    public function testNoTwoMenusHaveTheSameIcon(): void
    {
        // a group may have the icon of the page it is named after
        $named = ['admin' => 'system', 'admin_data' => 'custom_table', 'admin_appearance' => 'appearance', 'admin_plugins' => 'plugin', 'request' => 'workflow_task'];
        $icons = [];
        foreach (Define::MENU_SYSTEM_DEFINITION as $name => $define) {
            $icons[$define['icon']][] = $name;
        }
        foreach (Define::MENU_GROUP_DEFINITION as $name => $define) {
            $icons[$define['icon']][] = 'group:' . $name;
        }
        foreach (MenuArranger::ADMIN_GROUPS as $name => [$icon]) {
            $icons[$icon][] = 'group:' . $name;
        }
        // the tables of the install with a menu: the menu shows the icon of the table
        foreach (static::templateTableIcons() as $name => $icon) {
            $icons[$icon][] = 'table:' . $name;
        }
        // the safety check (the page of every day; its settings have another icon)
        $icons[SafetyCheckInstaller::ICON][] = 'custom:safety_check';
        foreach (['document_issuer' => 'table:base_info', 'menu' => 'table:organization', 'safety_check_setting' => 'custom:safety_check'] as $name => $other) {
            $this->assertNotContains($other, $icons[Define::MENU_SYSTEM_DEFINITION[$name]['icon']], $name);
        }
        // with the Lucide icons two names may draw one picture (fa-file-pdf-o, fa-file-text): by the picture
        $images = static::lucideImages();
        $pictures = [];
        foreach ($icons as $icon => $names) {
            $key = $images[$icon] ?? $icon;
            $pictures[$key] = array_merge($pictures[$key] ?? [], $names);
        }
        $this->assertNotSame($images['fa-file-text'], $images[Define::MENU_SYSTEM_DEFINITION['document_layout']['icon']] ?? null, 'document_layout');
        foreach ($pictures as $names) {
            $names = array_values(array_filter($names, function ($name) use ($named, $names) {
                $group = str_starts_with($name, 'group:') ? substr($name, 6) : null;
                if (isset($group) && isset($named[$group]) && in_array($named[$group], $names, true)) {
                    return false;
                }
                return true;
            }));
            // notify: its page only says that the notifications moved (no menu, GitHub #2289)
            $names = array_values(array_diff($names, ['notify']));
            $this->assertLessThanOrEqual(1, count($names), implode(', ', $names));
        }
    }

    /**
     * The Lucide picture of each Font Awesome name icons-lucide.css knows (two names may share one).
     *
     * @return array<string, string> icon => picture (the url of --exm-lu)
     */
    public static function lucideImages(): array
    {
        $css = strval(file_get_contents(exment_package_path('public/vendor/exment/css/icons-lucide.css')));
        preg_match_all('/((?:\.exm-icons-lucide \.fa-[a-z0-9-]+::before[,\s]*)+)\{ --exm-lu: url\("([^"]+)"/', $css, $matches, PREG_SET_ORDER);
        $images = [];
        foreach ($matches as $match) {
            preg_match_all('/\.fa-([a-z0-9-]+)::before/', $match[1], $names);
            foreach ($names[1] as $name) {
                $images['fa-' . $name] = $match[2];
            }
        }
        return $images;
    }

    /**
     * The icons of the tables of system_template that have a menu there.
     *
     * @return array<string, string> table_name => icon
     */
    public static function templateTableIcons(): array
    {
        $json = json_decode(strval(file_get_contents(exment_package_path('system_template/config.json'))), true);
        $tables = [];
        foreach ($json['custom_tables'] ?? [] as $table) {
            $tables[$table['table_name']] = $table['options']['icon'] ?? null;
        }
        $icons = [];
        foreach ($json['admin_menu'] ?? [] as $menu) {
            if (($menu['menu_type'] ?? null) === 'table' && isset($tables[$menu['menu_name']])) {
                $icons[$menu['menu_name']] = strval($tables[$menu['menu_name']]);
            }
        }
        return $icons;
    }

    public function testTheNamesInEveryLanguage(): void
    {
        $base = exment_package_path('system_template');
        foreach (static::LOCALES as $locale) {
            $file = $locale === 'en' ? "$base/config.json" : "$base/lang/$locale/lang.json";
            $json = json_decode(strval(file_get_contents($file)), true);
            $this->assertIsArray($json, $locale);
            $titles = [];
            foreach ($json['admin_menu'] as $menu) {
                $titles[$menu['menu_name']] = $menu['title'] ?? null;
            }
            // the template and the language file give the same name
            foreach (['safety_check_setting', 'meili_setting', 'login_setting', 'api_setting', 'version_thinning'] as $name) {
                $definition = trans('exment::exment.menu.system_definitions.' . $name, [], $locale);
                $this->assertSame($definition, $titles[$name] ?? null, "$locale $name");
            }
            // the menu and Feature management give the same name to the thinning
            $this->assertSame(
                trans('exment::exment.menu.system_definitions.version_thinning', [], $locale),
                trans('exment::exment.feature.features.version_thinning', [], $locale),
                $locale
            );
            $this->assertStringNotContainsString('exment::', strval(trans('exment::exment.safety.menu_title', [], $locale)), $locale);
        }
        foreach (static::NEW_TITLES as $name => $title) {
            $locale = $name === 'api_setting' ? 'en' : 'ja';
            $this->assertSame($title, trans('exment::exment.menu.system_definitions.' . $name, [], $locale), $name);
        }
        $this->assertSame('API アプリの設定', trans('exment::exment.menu.system_definitions.api_setting', [], 'ja'));
        $this->assertSame('通知テンプレート', trans('exment::exment.menu.system_definitions.mail_template', [], 'ja'));
        $this->assertSame('安否確認', trans('exment::exment.safety.menu_title', [], 'ja'));
    }

    public function testASiteBefore800GetsTheOrderAndTheNames(): void
    {
        $this->makeSiteBefore800();
        $this->migrate();

        // "Admin Setting": the ones used most first
        $expected = [];
        foreach (MenuArranger::LAYOUT as [$group, $items]) {
            if ($group === 'admin') {
                foreach ($items as [$type, $name]) {
                    $expected[] = $name;
                }
            }
        }
        $children = $this->children('admin');
        $this->assertSame(array_values(array_intersect($expected, $children)), array_values(array_intersect($children, $expected)));
        $this->assertSame(['system', 'feature', 'plugin', 'appearance', 'backup'], array_slice($children, 0, 5));

        foreach (static::NEW_TITLES as $name => $title) {
            $this->assertSame($title, $this->row('system', $name)->title ?? null, $name);
        }
        $this->assertSame('fa-id-card-o', $this->row('system', 'guests')->icon ?? null);
        $this->assertSame('fa-floppy-o', $this->row('system', 'backup')->icon ?? null);
        $this->assertSame('fa-pause', $this->row('system', 'maintenance')->icon ?? null);
        $this->assertSame('fa-user-circle', $this->row('parent_node', 'admin_user')->icon ?? null);

        // the pages of every day out of the settings
        $trash = $this->row('system', 'trash');
        $this->assertSame(0, intval($trash->parent_id ?? -1));
        $this->assertSame(MenuArranger::TOP_ORDERS['trash'], intval($trash->order ?? 0));
        $safety = $this->row('custom', 'safety_check');
        $this->assertSame(0, intval($safety->parent_id ?? -1));
        $this->assertSame(SafetyCheckInstaller::TOP_ORDER, intval($safety->order ?? 0));
        $this->assertSame('安否確認', $safety->title ?? null);

        // again: nothing more
        $after = $this->snapshot();
        $this->migrate();
        $this->assertEquals($after, $this->snapshot());
    }

    public function testTheSafetyCheckGoesToTheGroupHr(): void
    {
        $this->makeSiteBefore800();
        $hr = intval(\Exceedone\Exment\Model\Menu::groupParentId('hr'));
        $this->migrate();
        $this->assertSame($hr, intval($this->row('custom', 'safety_check')->parent_id ?? 0));
    }

    public function testWhatTheAdministratorChangedStays(): void
    {
        $this->makeSiteBefore800();
        $admin = $this->groupId('admin');
        $master = $this->groupId('master');

        // a name and an icon of their own
        DB::table('admin_menu')->where('id', $this->systemRow('meili_setting')->id)->update(['title' => '検索のサーバー']);
        DB::table('admin_menu')->where('id', $this->systemRow('guests')->id)->update(['icon' => 'fa-handshake-o']);
        // "Plugin" before "Feature Management"
        DB::table('admin_menu')->where('id', $this->systemRow('plugin')->id)->update(['order' => 2]);
        DB::table('admin_menu')->where('id', $this->systemRow('feature')->id)->update(['order' => 3]);
        // the trash and the safety check where they wanted them
        DB::table('admin_menu')->where('id', $this->systemRow('trash')->id)->update(['parent_id' => $master, 'order' => 9]);
        DB::table('admin_menu')->where('menu_type', 'custom')->where('menu_name', 'safety_check')->update(['parent_id' => $master, 'order' => 10]);
        $children = DB::table('admin_menu')->where('parent_id', $admin)->orderBy('order')->orderBy('id')->pluck('id')->all();

        $this->migrate();

        $this->assertSame('検索のサーバー', $this->row('system', 'meili_setting')->title ?? null);
        $this->assertSame('fa-handshake-o', $this->row('system', 'guests')->icon ?? null);
        $this->assertSame($children, DB::table('admin_menu')->where('parent_id', $admin)->orderBy('order')->orderBy('id')->pluck('id')->all(), 'the order they gave');
        $this->assertSame($master, intval($this->row('system', 'trash')->parent_id ?? 0));
        $this->assertSame($master, intval($this->row('custom', 'safety_check')->parent_id ?? 0));
        // what they did not change has the new name
        $this->assertSame('ログインの設定', $this->row('system', 'login_setting')->title ?? null);
    }

    public function testAMenuOfTheSiteAmongTheSettingsKeepsTheOrder(): void
    {
        $this->makeSiteBefore800();
        $admin = $this->groupId('admin');
        DB::table('admin_menu')->insert([
            'parent_id' => $admin, 'order' => 2, 'title' => 'Tenant settings', 'icon' => 'fa-building', 'uri' => 'tenant-settings',
            'menu_type' => 'custom', 'menu_name' => 'tenant-settings', 'menu_target' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('admin_menu')->where('parent_id', $admin)->where('order', '>=', 2)->where('menu_name', '<>', 'tenant-settings')->update(['order' => DB::raw('`order` + 1')]);
        $children = DB::table('admin_menu')->where('parent_id', $admin)->where('menu_type', '<>', 'custom')->orderBy('order')->orderBy('id')->pluck('id')->all();

        $this->migrate();

        $this->assertSame($children, DB::table('admin_menu')->where('parent_id', $admin)->where('menu_type', '<>', 'custom')->orderBy('order')->orderBy('id')->pluck('id')->all());
        // the names still change
        $this->assertSame('全文検索の設定', $this->row('system', 'meili_setting')->title ?? null);
    }

    public function testASiteWithTheGroupsOf800MovesOnlyTheTrash(): void
    {
        // a site made with 8.0.0 before this: the trash in "Tools"
        $tools = $this->groupId('admin_tools');
        $this->assertNotNull($tools);
        DB::table('admin_menu')->where('id', $this->systemRow('trash')->id)->update(['parent_id' => $tools, 'order' => 5]);
        $admin = DB::table('admin_menu')->where('parent_id', $this->groupId('admin'))->where('menu_type', 'system')->orderBy('order')->orderBy('id')->pluck('id')->all();

        $this->migrate();

        $this->assertSame(0, intval($this->row('system', 'trash')->parent_id ?? -1));
        $this->assertSame($admin, DB::table('admin_menu')->where('parent_id', $this->groupId('admin'))->where('menu_type', 'system')->orderBy('order')->orderBy('id')->pluck('id')->all());
    }

    /**
     * Puts the menus of a group in this order (ids), numbered from 1.
     *
     * @param int[] $ids
     */
    protected function putInOrder(array $ids): void
    {
        $order = 1;
        foreach ($ids as $id) {
            DB::table('admin_menu')->where('id', $id)->update(['order' => $order++]);
        }
    }

    /**
     * @return int[] the ids of the menus of the group, in their order
     */
    protected function childIds(int $parent): array
    {
        return DB::table('admin_menu')->where('parent_id', $parent)->orderBy('order')->orderBy('id')->pluck('id')->map(function ($id) {
            return intval($id);
        })->all();
    }

    /**
     * The safety check right after its settings in "Admin Setting" (as on ex1task).
     */
    protected function putSafetyCheckNextToItsSettings(int $admin): int
    {
        $safety = intval($this->row('custom', 'safety_check')->id ?? 0);
        $setting = intval($this->systemRow('safety_check_setting')->id);
        $ids = [];
        foreach ($this->childIds($admin) as $id) {
            if ($id === $safety) {
                continue;
            }
            $ids[] = $id;
            if ($id === $setting) {
                $ids[] = $safety;
            }
        }
        $this->putInOrder($ids);
        return $safety;
    }

    public function testTheSafetyCheckNextToItsSettingsStays(): void
    {
        $this->makeSiteBefore800();
        $admin = intval($this->groupId('admin'));
        $safety = $this->putSafetyCheckNextToItsSettings($admin);
        $children = $this->childIds($admin);

        $this->migrate();

        $this->assertSame($admin, intval($this->row('custom', 'safety_check')->parent_id ?? 0));
        // and "Admin Setting" keeps the order they gave (the two side by side)
        $this->assertSame($children, $this->childIds($admin));
        $ids = $this->childIds($admin);
        $position = array_search(intval($this->systemRow('safety_check_setting')->id), $ids, true);
        $this->assertIsInt($position);
        $this->assertSame($safety, $ids[$position + 1] ?? null);

        // again: nothing more
        $after = $this->snapshot();
        $this->migrate();
        $this->assertEquals($after, $this->snapshot());
    }

    public function testTheSafetyCheckFirstInTheGroupStays(): void
    {
        $this->makeSiteBefore800();
        $admin = intval($this->groupId('admin'));
        $safety = intval($this->row('custom', 'safety_check')->id ?? 0);
        $this->putInOrder(array_merge([$safety], array_values(array_diff($this->childIds($admin), [$safety]))));

        $this->migrate();

        $this->assertSame($admin, intval($this->row('custom', 'safety_check')->parent_id ?? 0));
    }

    /**
     * A safety check without a menu_name (made again by hand, as on ex1task): found by its page.
     */
    public function testASafetyCheckWithoutAMenuName(): void
    {
        $this->makeSiteBefore800();
        $admin = intval($this->groupId('admin'));
        $safety = $this->putSafetyCheckNextToItsSettings($admin);
        DB::table('admin_menu')->where('id', $safety)->update(['menu_name' => null, 'title' => '安否確認', 'uri' => 'safety_check']);
        $children = $this->childIds($admin);

        // next to its settings: it stays, and so does the order of the group
        $this->migrate();
        $this->assertSame($admin, intval(DB::table('admin_menu')->where('id', $safety)->value('parent_id')));
        $this->assertSame($children, $this->childIds($admin));

        // at the end, where Exment puts it: it goes to the top
        $this->putInOrder(array_merge(array_values(array_diff($this->childIds($admin), [$safety])), [$safety]));
        $this->migrate();
        $this->assertSame(0, intval(DB::table('admin_menu')->where('id', $safety)->value('parent_id')));
        $this->assertSame(SafetyCheckInstaller::TOP_ORDER, intval(DB::table('admin_menu')->where('id', $safety)->value('order')));
    }

    public function testTheTrashInDataAndScreensArrangedByHandStays(): void
    {
        // "Appearance" (of "Admin Setting" in the layout) put in "Data & screens" with the trash (as on ex1task)
        $this->makeSiteBefore800();
        $data = intval($this->groupId('admin_data'));
        DB::table('admin_menu')->where('id', $this->systemRow('appearance')->id)->update(['parent_id' => $data, 'order' => 40]);
        $children = $this->childIds($data);

        $this->migrate();

        $this->assertSame($data, intval($this->row('system', 'trash')->parent_id ?? 0));
        $this->assertSame($children, $this->childIds($data));
        $after = $this->snapshot();
        $this->migrate();
        $this->assertEquals($after, $this->snapshot());
    }

    public function testTheTrashPutBeforeTheMenusOfTheGroupStays(): void
    {
        $this->makeSiteBefore800();
        $data = intval($this->groupId('admin_data'));
        $trash = intval($this->systemRow('trash')->id);
        $this->putInOrder(array_merge([$trash], array_values(array_diff($this->childIds($data), [$trash]))));

        $this->migrate();

        $this->assertSame($data, intval($this->row('system', 'trash')->parent_id ?? 0));
    }

    public function testAdminSettingInAnOrderOfTheirOwnStays(): void
    {
        // only menus of Exment, but two of them (not among the first six) swapped
        $this->makeSiteBefore800();
        $admin = intval($this->groupId('admin'));
        $meili = intval($this->systemRow('meili_setting')->id);
        $setting = intval($this->systemRow('safety_check_setting')->id);
        $ids = $this->childIds($admin);
        $i = array_search($meili, $ids, true);
        $j = array_search($setting, $ids, true);
        $this->assertIsInt($i);
        $this->assertIsInt($j);
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        $this->putInOrder($ids);
        $children = array_values(array_diff($this->childIds($admin), [intval($this->row('custom', 'safety_check')->id ?? 0)]));

        $this->migrate();

        $this->assertSame($children, $this->childIds($admin));
        // what Exment left as it was still changes
        $this->assertSame(0, intval($this->row('system', 'trash')->parent_id ?? -1));
        $this->assertSame(0, intval($this->row('custom', 'safety_check')->parent_id ?? -1));
        $this->assertSame('全文検索の設定', $this->row('system', 'meili_setting')->title ?? null);
    }
}
