<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Services\MenuTitle;
use Exceedone\Exment\Services\SafetyCheck\SafetyCheckInstaller;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\DB;

/**
 * ISS03068, after the order and the names of the menu:
 * - the menus of Exment that had the icon of another menu (the settings of the safety check, the
 *   menu, the issuer of the documents) have one of their own: on a new site, and on a site made
 *   before through the migration 2027_03_30_000001 while the icon is still the one Exment gave;
 * - the safety check, at the top on a site without the group "hr", goes into that group when the
 *   HR pack brings it later, while it is still where Exment put it.
 */
class AdminMenuDistinctIconsTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected const MIGRATION = '2027_03_30_000001_admin_menu_distinct_icons.php';

    /** menu_name => [the icon before, the new one] */
    protected const ICONS = [
        'safety_check_setting' => ['fa-heartbeat', 'fa-sliders'],
        'menu' => ['fa-sitemap', 'fa-bars'],
        'document_issuer' => ['fa-building', 'fa-address-card'],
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
        $this->assertSame('fa-star', $this->row('system', 'menu')->icon ?? null);

        // again: nothing more
        $after = $this->snapshot();
        $this->migrate();
        $this->assertEquals($after, $this->snapshot());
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
