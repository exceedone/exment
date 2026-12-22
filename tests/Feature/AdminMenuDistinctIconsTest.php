<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Services\MenuArranger;
use Exceedone\Exment\Services\MenuTitle;
use Exceedone\Exment\Services\SafetyCheck\SafetyCheckInstaller;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\DB;

/**
 * ISS03068, after the order and the names of the menu:
 * - the menus of Exment that had the icon of another menu (the settings of the safety check, the
 *   menu, the issuer and the layouts of the documents, the guests, the performance log) have one of
 *   their own on a new site; a site made before keeps its icons (UpgradedSiteKeepsItsMenuTest);
 * - the safety check, at the top on a site without the group "hr", goes into that group when the
 *   HR pack brings it later, while it is still where Exment put it.
 */
class AdminMenuDistinctIconsTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    /** menu_name => [the icon before, the new one] */
    protected const ICONS = [
        'safety_check_setting' => ['fa-heartbeat', 'fa-sliders'],
        'menu' => ['fa-sitemap', 'fa-bars'],
        'document_issuer' => ['fa-building', 'fa-address-card'],
        'document_layout' => ['fa-file-pdf-o', 'fa-columns'],
        'guests' => ['fa-id-card-o', 'fa-street-view'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        MenuTitle::reset();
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
                'parent_id' => 0, 'order' => 99, 'title' => $name, 'icon' => Define::MENU_SYSTEM_DEFINITION[$name]['icon'], 'uri' => Define::MENU_SYSTEM_DEFINITION[$name]['uri'],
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

    public function testANewSiteHasTheIcons(): void
    {
        foreach (static::ICONS as $name => [, $icon]) {
            $this->assertSame($icon, Define::MENU_SYSTEM_DEFINITION[$name]['icon'], $name);
            $this->assertSame($icon, $this->systemRow($name)->icon, $name);
        }
        // the menus they were the same as keep theirs
        $tables = AdminMenuOrderAndNamesTest::templateTableIcons();
        $this->assertSame('fa-building', $tables['base_info'] ?? null);
        $this->assertSame('fa-sitemap', $tables['organization'] ?? null);
        $this->assertSame('fa-heartbeat', SafetyCheckInstaller::ICON);
        // the performance log (templates/system_logs)
        $json = json_decode(strval(file_get_contents(exment_package_path('templates/system_logs/config.json'))), true);
        $this->assertSame('fa-area-chart', $json['admin_menu'][0]['icon'] ?? null);
    }

    /** table_name => [the icon before, the new one] (templates/sales_pack) */
    protected const TABLE_ICONS = [
        'sales_activity' => ['fa-comments', 'fa-address-book'],
        'sales_quote' => ['fa-file-text-o', 'fa-calculator'],
        'sales_invoice' => ['fa-file-text', 'fa-money'],
    ];

    public function testTheSalesPackHasTheIcons(): void
    {
        $json = json_decode(strval(file_get_contents(exment_package_path('templates/sales_pack/config.json'))), true);
        $tables = [];
        foreach ($json['custom_tables'] as $table) {
            $tables[$table['table_name']] = $table['options']['icon'] ?? null;
        }
        $menus = [];
        foreach ($json['admin_menu'] as $menu) {
            $menus[$menu['menu_name']] = $menu['icon'] ?? null;
        }
        foreach (static::TABLE_ICONS as $name => [, $icon]) {
            $this->assertSame($icon, $tables[$name] ?? null, $name);
            $this->assertSame($icon, $menus[$name] ?? null, $name);
        }

        // no two menus of the pack with the same icon
        $icons = array_filter($menus);
        $this->assertSame(count($icons), count(array_unique($icons)), implode(', ', array_keys(array_diff_key($icons, array_unique($icons)))));
        // the activities not with the icon of the group "Groupware" (the chat) nor of "Logs" (fa-history)
        $this->assertNotSame(Define::MENU_GROUP_DEFINITION['groupware']['icon'], $menus['sales_activity']);
        $this->assertNotSame(MenuArranger::ADMIN_GROUPS['admin_logs'][0], $menus['sales_activity']);

        // the activities, the quotes and the invoices each with a Lucide picture no other menu of
        // the pack, of Exment or of its tables has (in Lucide fa-file-text-o, fa-file-text and
        // fa-file-pdf-o are one picture: the quotes, the contracts and the layouts of the documents)
        $images = AdminMenuOrderAndNamesTest::lucideImages();
        $exment = [];
        foreach (Define::MENU_SYSTEM_DEFINITION as $name => $define) {
            $exment['system:' . $name] = $define['icon'];
        }
        foreach (Define::MENU_GROUP_DEFINITION as $name => $define) {
            $exment['group:' . $name] = $define['icon'];
        }
        foreach (MenuArranger::ADMIN_GROUPS as $name => [$icon]) {
            $exment['group:' . $name] = $icon;
        }
        foreach (AdminMenuOrderAndNamesTest::templateTableIcons() as $name => $icon) {
            $exment['table:' . $name] = $icon;
        }
        foreach (array_map('strval', array_keys(static::TABLE_ICONS)) as $name) {
            $icon = $menus[$name];
            $this->assertArrayHasKey($icon, $images, $name);
            $others = $exment;
            foreach ($menus as $menu => $other) {
                if ($menu !== $name) {
                    $others['sales_pack:' . $menu] = $other;
                }
            }
            foreach ($others as $label => $other) {
                $this->assertNotSame($icon, $other, $name . ' / ' . $label);
                if (isset($other, $images[$other])) {
                    $this->assertNotSame($images[$icon], $images[$other], $name . ' / ' . $label);
                }
            }
        }
    }

    /**
     * The icons of the menus of Exment, of its groups and of the tables and the menus of
     * system_template and of every template in templates/.
     *
     * @return array<string, string> label => icon
     */
    protected function allIcons(): array
    {
        $icons = [];
        foreach (Define::MENU_SYSTEM_DEFINITION as $name => $define) {
            $icons['system:' . $name] = $define['icon'];
        }
        foreach (Define::MENU_GROUP_DEFINITION as $name => $define) {
            $icons['group:' . $name] = $define['icon'];
        }
        foreach (MenuArranger::ADMIN_GROUPS as $name => [$icon]) {
            $icons['admin_group:' . $name] = $icon;
        }
        $icons['custom:safety_check'] = SafetyCheckInstaller::ICON;

        $files = array_merge([exment_package_path('system_template/config.json')], glob(exment_package_path('templates/*/config.json')) ?: []);
        $this->assertGreaterThan(5, count($files));
        foreach ($files as $file) {
            $template = basename(dirname($file));
            $json = json_decode(strval(file_get_contents($file)), true);
            $this->assertIsArray($json, $file);
            foreach ($json['custom_tables'] ?? [] as $table) {
                if (!empty($table['options']['icon'])) {
                    $icons[$template . ':table:' . $table['table_name']] = strval($table['options']['icon']);
                }
            }
            foreach ($json['admin_menu'] ?? [] as $menu) {
                if (!empty($menu['icon'])) {
                    $icons[$template . ':menu:' . ($menu['menu_type'] ?? '') . ':' . ($menu['menu_name'] ?? '')] = strval($menu['icon']);
                }
            }
        }
        return array_map('strval', $icons);
    }

    /**
     * With the Lucide icons on (Feature management -> "Icon set") no Font Awesome picture among
     * the Lucide ones: every icon of a menu, a group, a table or a menu of a template has its Lucide
     * picture (fa-scissors, fa-hdd-o, fa-random, ... had none).
     */
    public function testEveryIconHasALucidePicture(): void
    {
        $images = AdminMenuOrderAndNamesTest::lucideImages();
        $missing = [];
        foreach ($this->allIcons() as $label => $icon) {
            if (!isset($images[$icon])) {
                $missing[] = $label . ' (' . $icon . ')';
            }
        }
        $this->assertSame([], $missing);
        foreach (['fa-scissors', 'fa-hdd-o', 'fa-random', 'fa-street-view', 'fa-flickr', 'fa-product-hunt'] as $icon) {
            $this->assertArrayHasKey($icon, $images, $icon);
        }
    }

    /**
     * The guests (fa-id-card-o) drew in Lucide the picture of the employees of the HR pack
     * (fa-id-card): now an icon whose Lucide picture no other menu, group or table has.
     */
    public function testTheGuestsHaveAPictureOfTheirOwn(): void
    {
        $images = AdminMenuOrderAndNamesTest::lucideImages();
        $guests = Define::MENU_SYSTEM_DEFINITION['guests']['icon'];
        $this->assertSame('fa-street-view', $guests);
        $this->assertArrayHasKey($guests, $images);
        $icons = $this->allIcons();
        $this->assertSame('fa-id-card', $icons['hr_pack:table:hr_employee'] ?? null);
        foreach ($icons as $label => $icon) {
            if ($label === 'system:guests') {
                continue;
            }
            $this->assertNotSame($guests, $icon, $label);
            if (isset($images[$icon])) {
                $this->assertNotSame($images[$guests], $images[$icon], $label);
            }
        }
    }

    /**
     * The safety check at the top, as Exment puts it on a site without the group "hr" (a new site
     * before the HR pack).
     */
    protected function safetyCheckAtTheTop(): \stdClass
    {
        // a site without the group "hr"
        DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'hr')->update(['menu_name' => 'hr_of_the_test_' . uniqid()]);
        SafetyCheckInstaller::removeMenu();
        SafetyCheckInstaller::ensureMenu();
        $menu = $this->row('custom', 'safety_check');
        $this->assertNotNull($menu);
        $this->assertSame(0, intval($menu->parent_id));
        $this->assertSame(SafetyCheckInstaller::TOP_ORDER, intval($menu->order));
        $this->assertSame(SafetyCheckInstaller::ICON, $menu->icon);
        return $menu;
    }

    /**
     * Import the group "hr" of the HR pack (only the group: the tables are not needed here).
     */
    protected function importGroupHr(): int
    {
        $json = json_decode(strval(file_get_contents(exment_package_path('templates/hr_pack/config.json'))), true);
        $group = null;
        foreach ($json['admin_menu'] as $menu) {
            if ($menu['menu_type'] === 'parent_node' && $menu['menu_name'] === 'hr') {
                $group = $menu;
            }
        }
        $this->assertNotNull($group);
        unset($group['options']);
        (new TemplateImporter())->import(['admin_menu' => [$group]]);

        $id = DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'hr')->value('id');
        $this->assertNotNull($id);
        return intval($id);
    }

    public function testTheHrPackTakesTheSafetyCheckIntoItsGroup(): void
    {
        $menu = $this->safetyCheckAtTheTop();
        $hr = $this->importGroupHr();

        $moved = $this->row('custom', 'safety_check');
        $this->assertSame(intval($menu->id), intval($moved->id ?? 0));
        $this->assertSame($hr, intval($moved->parent_id ?? 0));
        $this->assertSame(intval(Menu::where('parent_id', $hr)->where('id', '<>', $menu->id)->max('order')) + 1, intval($moved->order ?? 0));

        // the pack again: nothing more
        $after = $this->snapshot();
        $this->importGroupHr();
        $this->assertFalse(SafetyCheckInstaller::placeMenuInGroup());
        $this->assertEquals($after, $this->snapshot());
    }

    public function testTheHrPackLeavesASafetyCheckTheAdministratorChanged(): void
    {
        $master = intval(DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'master')->value('id'));
        $this->assertGreaterThan(0, $master);
        $changes = [
            'moved' => ['parent_id' => $master],
            'ordered' => ['order' => 7],
            'renamed' => ['title' => '安否の確認（全社）'],
            'icon' => ['icon' => 'fa-life-ring'],
        ];
        foreach ($changes as $label => $change) {
            $menu = $this->safetyCheckAtTheTop();
            DB::table('admin_menu')->where('id', $menu->id)->update($change);
            $before = (array) $this->row('custom', 'safety_check');

            $hr = $this->importGroupHr();

            $after = (array) $this->row('custom', 'safety_check');
            $this->assertNotSame($hr, intval($after['parent_id']), $label);
            foreach (['parent_id', 'order', 'title', 'icon'] as $key) {
                $this->assertEquals($before[$key], $after[$key], $label . ': ' . $key);
            }
        }
    }
}
