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
 *   menu, the issuer and the layouts of the documents) have one of their own: on a new site, and
 *   on a site made before through the migration 2027_03_30_000001 while the icon is still the one
 *   Exment gave;
 * - the guests and the performance log, for the Lucide icons: through the migration
 *   2027_03_31_000001 (also on a site that ran 2027_03_30_000001 before, when it did not have them);
 * - the safety check, at the top on a site without the group "hr", goes into that group when the
 *   HR pack brings it later, while it is still where Exment put it.
 */
class AdminMenuDistinctIconsTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected const MIGRATION = '2027_03_30_000001_admin_menu_distinct_icons.php';

    /** The guests and the performance log, after MIGRATION */
    protected const MIGRATION_GUESTS_AND_LOGS = '2027_03_31_000001_admin_menu_icons_guest_and_logs.php';

    /** The order and the names, before MIGRATION */
    protected const MIGRATION_ORDER_AND_NAMES = '2027_03_29_000001_admin_menu_order_and_names.php';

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

    /**
     * The migrations of the icons, in their order (MIGRATION, then MIGRATION_GUESTS_AND_LOGS), or only the ones given.
     */
    protected function migrate(string ...$files): void
    {
        foreach ($files ?: [static::MIGRATION, static::MIGRATION_GUESTS_AND_LOGS] as $file) {
            $migration = require exment_package_path('database/migrations/' . $file);
            $migration->up();
        }
    }

    protected function tableMenu(string $name, string $icon): int
    {
        DB::table('admin_menu')->where('menu_type', 'table')->where('menu_name', $name)->delete();
        return DB::table('admin_menu')->insertGetId([
            'parent_id' => 0, 'order' => 99, 'title' => $name, 'icon' => $icon, 'uri' => $name,
            'menu_type' => 'table', 'menu_name' => $name, 'menu_target' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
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

        // the migration has nothing to change on a new site
        $before = $this->snapshot();
        $this->migrate();
        $this->assertEquals($before, $this->snapshot());
    }

    public function testTheMigrationChangesOnlyTheIconsExmentGave(): void
    {
        foreach (static::ICONS as $name => [$old]) {
            DB::table('admin_menu')->where('id', $this->systemRow($name)->id)->update(['icon' => $old]);
        }
        // an icon the administrator chose
        DB::table('admin_menu')->where('id', $this->systemRow('menu')->id)->update(['icon' => 'fa-star']);

        $this->migrate();

        $this->assertSame('fa-sliders', $this->row('system', 'safety_check_setting')->icon ?? null);
        $this->assertSame('fa-address-card', $this->row('system', 'document_issuer')->icon ?? null);
        $this->assertSame('fa-columns', $this->row('system', 'document_layout')->icon ?? null);
        $this->assertSame('fa-street-view', $this->row('system', 'guests')->icon ?? null);
        $this->assertSame('fa-star', $this->row('system', 'menu')->icon ?? null);

        // again: nothing more
        $after = $this->snapshot();
        $this->migrate();
        $this->assertEquals($after, $this->snapshot());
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

    public function testTheMigrationChangesOnlyTheTableIconsExmentGave(): void
    {
        foreach (static::TABLE_ICONS as $name => [$old]) {
            // the table and its menu as the sales pack made them before
            $row = DB::table('custom_tables')->where('table_name', $name)->first();
            if (isset($row)) {
                $options = json_decode(strval($row->options ?? ''), true);
                $options = is_array($options) ? $options : [];
                $options['icon'] = $old;
                DB::table('custom_tables')->where('id', $row->id)->update(['options' => json_encode($options)]);
            } else {
                DB::table('custom_tables')->insert([
                    'suuid' => substr(md5($name . uniqid()), 0, 20), 'table_name' => $name, 'table_view_name' => $name,
                    'options' => json_encode(['icon' => $old, 'search_enabled' => '1']), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('admin_menu')->where('menu_type', 'table')->where('menu_name', $name)->delete();
            DB::table('admin_menu')->insert([
                'parent_id' => 0, 'order' => 99, 'title' => $name, 'icon' => $old, 'uri' => $name,
                'menu_type' => 'table', 'menu_name' => $name, 'menu_target' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // an icon the administrator chose for the invoices (the table and the menu)
        $invoice = DB::table('custom_tables')->where('table_name', 'sales_invoice')->first();
        $this->assertNotNull($invoice);
        $options = json_decode(strval($invoice->options), true);
        $options['icon'] = 'fa-jpy';
        DB::table('custom_tables')->where('id', $invoice->id)->update(['options' => json_encode($options)]);
        DB::table('admin_menu')->where('menu_type', 'table')->where('menu_name', 'sales_invoice')->update(['icon' => 'fa-jpy']);

        $options = function (string $name): array {
            $options = json_decode(strval(DB::table('custom_tables')->where('table_name', $name)->value('options')), true);
            return is_array($options) ? $options : [];
        };
        $icon = function (string $name) use ($options): ?string {
            return $options($name)['icon'] ?? null;
        };
        $activityOptions = array_merge($options('sales_activity'), ['icon' => 'fa-address-book']);

        $this->migrate();

        $this->assertSame('fa-address-book', $icon('sales_activity'));
        $this->assertSame('fa-address-book', $this->row('table', 'sales_activity')->icon ?? null);
        $this->assertSame('fa-calculator', $icon('sales_quote'));
        $this->assertSame('fa-calculator', $this->row('table', 'sales_quote')->icon ?? null);
        $this->assertEquals($activityOptions, $options('sales_activity'), 'the other options stay');
        $this->assertSame('fa-jpy', $icon('sales_invoice'));
        $this->assertSame('fa-jpy', $this->row('table', 'sales_invoice')->icon ?? null);

        // again: nothing more
        $after = $this->snapshot();
        $tables = DB::table('custom_tables')->orderBy('id')->pluck('options', 'id')->all();
        $this->migrate();
        $this->assertEquals($after, $this->snapshot());
        $this->assertEquals($tables, DB::table('custom_tables')->orderBy('id')->pluck('options', 'id')->all());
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
     * The menu of the performance log (templates/system_logs) had "fa-brands fa-blogger", no icon
     * in Font Awesome 4 nor in Lucide: fa-area-chart, on a site made before while it is still that one.
     */
    public function testTheMigrationGivesThePerformanceLogItsIcon(): void
    {
        $json = json_decode(strval(file_get_contents(exment_package_path('templates/system_logs/config.json'))), true);
        $this->assertSame('fa-area-chart', $json['admin_menu'][0]['icon'] ?? null);

        $insert = function (string $icon): int {
            return $this->tableMenu('system_logs', $icon);
        };

        $id = $insert('fa-brands fa-blogger');
        $this->migrate();
        $this->assertSame('fa-area-chart', DB::table('admin_menu')->where('id', $id)->value('icon'));
        $after = $this->snapshot();
        $this->migrate();
        $this->assertEquals($after, $this->snapshot());

        // an icon the administrator chose
        $id = $insert('fa-star');
        $this->migrate();
        $this->assertSame('fa-star', DB::table('admin_menu')->where('id', $id)->value('icon'));
    }

    /**
     * 2027_03_30_000001 stays as it was first released (e6877ec9d): a site that ran it then has
     * the guests and the performance log only through 2027_03_31_000001.
     */
    public function testASiteThatRanTheFirstIconMigrationGetsTheTwoIconsAfter(): void
    {
        $first = strval(file_get_contents(exment_package_path('database/migrations/' . static::MIGRATION)));
        $this->assertStringNotContainsString('fa-street-view', $first);
        $this->assertStringNotContainsString('system_logs', $first);

        // a site before the icons: the four of 2027_03_30, the guests and the performance log
        foreach (static::ICONS as $name => [$old]) {
            DB::table('admin_menu')->where('id', $this->systemRow($name)->id)->update(['icon' => $old]);
        }
        $logs = $this->tableMenu('system_logs', 'fa-brands fa-blogger');

        // 2027_03_30_000001 as it ran then: the guests and the performance log stay
        $this->migrate(static::MIGRATION);
        $this->assertSame('fa-sliders', $this->row('system', 'safety_check_setting')->icon ?? null);
        $this->assertSame('fa-bars', $this->row('system', 'menu')->icon ?? null);
        $this->assertSame('fa-id-card-o', $this->row('system', 'guests')->icon ?? null);
        $this->assertSame('fa-brands fa-blogger', DB::table('admin_menu')->where('id', $logs)->value('icon'));

        // then the update with 2027_03_31_000001
        $this->migrate(static::MIGRATION_GUESTS_AND_LOGS);
        foreach (static::ICONS as $name => [, $icon]) {
            $this->assertSame($icon, $this->row('system', $name)->icon ?? null, $name);
        }
        $this->assertSame('fa-area-chart', DB::table('admin_menu')->where('id', $logs)->value('icon'));

        // both again: nothing more
        $after = $this->snapshot();
        $this->migrate();
        $this->assertEquals($after, $this->snapshot());
    }

    /**
     * The guests from every icon Exment gave them end at fa-street-view through the migrations of
     * 8.0.0 in their order: fa-user-secret (before), fa-id-card-o (7.3.x after its migration
     * 2027_03_16_000001, or a site that ran 2027_03_29_000001). An icon the administrator chose stays.
     */
    public function testTheGuestsEndAtTheirIconFromEveryVersion(): void
    {
        foreach (['fa-user-secret' => 'fa-street-view', 'fa-id-card-o' => 'fa-street-view', 'fa-star' => 'fa-star'] as $before => $expected) {
            $id = $this->systemRow('guests')->id;
            DB::table('admin_menu')->where('id', $id)->update(['icon' => $before]);

            $this->migrate(static::MIGRATION_ORDER_AND_NAMES, static::MIGRATION, static::MIGRATION_GUESTS_AND_LOGS);
            $this->assertSame($expected, DB::table('admin_menu')->where('id', $id)->value('icon'), $before);

            // 2027_03_31_000001 alone (2027_03_29_000001 ran before with the icon it had then)
            DB::table('admin_menu')->where('id', $id)->update(['icon' => $before]);
            $this->migrate(static::MIGRATION_GUESTS_AND_LOGS);
            $this->assertSame($expected, DB::table('admin_menu')->where('id', $id)->value('icon'), $before);
        }
        // the role groups keep fa-user-secret
        $this->assertSame('fa-user-secret', $this->systemRow('role_group')->icon);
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
