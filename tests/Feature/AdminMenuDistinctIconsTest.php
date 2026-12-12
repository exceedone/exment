<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\MenuArranger;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\DB;

/**
 * No two menus of Exment with the same icon (the menu folded shows only the icons): on a new
 * site (system_template, Define), and on a site made before through the migration
 * 2027_03_16_000001 while the icon is still the one Exment gave. The new icons are the ones of
 * 8.0.0.
 */
class AdminMenuDistinctIconsTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected const MIGRATION = '2027_03_16_000001_admin_menu_distinct_icons_before_800.php';

    /** menu_type => menu_name => [the icon before, the new one (as 8.0.0)] */
    protected const ICONS = [
        'system' => [
            'safety_check_setting' => ['fa-heartbeat', 'fa-sliders'],
            'backup' => ['fa-database', 'fa-floppy-o'],
            'menu' => ['fa-sitemap', 'fa-bars'],
            'guests' => ['fa-user-secret', 'fa-id-card-o'],
            'cell_style_preset' => ['fa-paint-brush', 'fa-eyedropper'],
        ],
        'parent_node' => [
            'admin_user' => ['fa-users', 'fa-user-circle'],
        ],
    ];

    /** A group may have the icon of the page it is named after: group => menu */
    protected const NAMED = ['admin' => 'system', 'admin_data' => 'studio'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    protected function migrate(): void
    {
        $migration = require __DIR__ . '/../../database/migrations/' . static::MIGRATION;
        $migration->up();
    }

    protected function row(string $type, string $name): ?\stdClass
    {
        $row = DB::table('admin_menu')->where('menu_type', $type)->where('menu_name', $name)->orderBy('id')->first();
        return $row instanceof \stdClass ? $row : null;
    }

    protected function ensureRow(string $type, string $name): \stdClass
    {
        $row = $this->row($type, $name);
        if (!isset($row)) {
            $id = DB::table('admin_menu')->insertGetId([
                'parent_id' => 0, 'order' => 99, 'title' => $name,
                'icon' => $type === 'system' ? Define::MENU_SYSTEM_DEFINITION[$name]['icon'] : MenuArranger::SETTINGS[$name][0],
                'uri' => $type === 'system' ? Define::MENU_SYSTEM_DEFINITION[$name]['uri'] : null,
                'menu_type' => $type, 'menu_name' => $name, 'menu_target' => $type === 'system' ? $name : null,
                'created_at' => now(), 'updated_at' => now(),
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
        return DB::table('admin_menu')->orderBy('id')->get(['id', 'parent_id', 'order', 'title', 'icon', 'updated_at'])->map(function ($row) {
            return (array) $row;
        })->all();
    }

    /**
     * The menus of a new site (system_template) with their icons, and the menus Exment adds to it
     * later: the safety check (its installer) and the group "hr" (the HR pack).
     *
     * @return array<string, string> type:name => icon
     */
    protected function newSiteIcons(): array
    {
        $json = json_decode(strval(file_get_contents(__DIR__ . '/../../system_template/config.json')), true);
        $tables = [];
        foreach ($json['custom_tables'] ?? [] as $table) {
            $tables[$table['table_name']] = $table['options']['icon'] ?? null;
        }
        $icons = [];
        foreach ($json['admin_menu'] ?? [] as $menu) {
            $type = $menu['menu_type'] ?? null;
            $name = strval($menu['menu_name'] ?? '');
            $icon = $menu['icon'] ?? null;
            if (!isset($icon) && $type === 'system') {
                $icon = Define::MENU_SYSTEM_DEFINITION[$name]['icon'] ?? null;
            }
            if (!isset($icon) && $type === 'table') {
                $icon = $tables[$menu['menu_target_name'] ?? $name] ?? null;
            }
            $this->assertNotEmpty($icon, "$type:$name");
            $icons["$type:$name"] = strval($icon);
        }
        $icons['custom:safety_check'] = 'fa-heartbeat';
        $icons['parent_node:hr'] = Define::MENU_GROUP_DEFINITION['hr']['icon'];
        return $icons;
    }

    public function testNoTwoMenusOfANewSiteHaveTheSameIcon(): void
    {
        $icons = $this->newSiteIcons();
        // the six menus are there
        foreach (static::ICONS as $type => $menus) {
            foreach (array_keys($menus) as $name) {
                $this->assertArrayHasKey("$type:$name", $icons);
            }
        }
        $byIcon = [];
        foreach ($icons as $key => $icon) {
            $byIcon[$icon][] = $key;
        }
        foreach ($byIcon as $icon => $keys) {
            foreach (static::NAMED as $group => $page) {
                if (in_array("parent_node:$group", $keys, true) && in_array("system:$page", $keys, true)) {
                    $keys = array_values(array_diff($keys, ["parent_node:$group"]));
                }
            }
            $this->assertLessThanOrEqual(1, count($keys), $icon . ': ' . implode(', ', $keys));
        }
    }

    public function testANewSiteHasTheIconsOf800(): void
    {
        foreach (static::ICONS['system'] as $name => [, $icon]) {
            $this->assertSame($icon, Define::MENU_SYSTEM_DEFINITION[$name]['icon'], $name);
        }
        $this->assertSame('fa-user-circle', MenuArranger::SETTINGS['admin_user'][0]);
        // the menus they were the same as keep theirs
        $this->assertSame('fa-users', Define::MENU_GROUP_DEFINITION['hr']['icon']);
        $this->assertSame('fa-database', Define::MENU_GROUP_DEFINITION['master']['icon']);
        $this->assertSame('fa-user-secret', Define::MENU_SYSTEM_DEFINITION['role_group']['icon']);
        $this->assertSame('fa-paint-brush', Define::MENU_SYSTEM_DEFINITION['appearance']['icon']);

        // the rows of a new site have them
        foreach (static::ICONS as $type => $menus) {
            foreach ($menus as $name => [, $icon]) {
                DB::table('admin_menu')->where('id', $this->ensureRow($type, $name)->id)->update(['icon' => $icon]);
            }
        }

        // the migration has nothing to change on a new site
        $before = $this->snapshot();
        $this->migrate();
        $this->assertEquals($before, $this->snapshot());
    }

    public function testTheMigrationChangesOnlyTheIconsExmentGave(): void
    {
        foreach (static::ICONS as $type => $menus) {
            foreach ($menus as $name => [$old]) {
                DB::table('admin_menu')->where('id', $this->ensureRow($type, $name)->id)->update(['icon' => $old]);
            }
        }
        // an icon the administrator chose
        DB::table('admin_menu')->where('id', $this->ensureRow('system', 'menu')->id)->update(['icon' => 'fa-star']);
        DB::table('admin_menu')->where('id', $this->ensureRow('parent_node', 'admin_user')->id)->update(['icon' => 'fa-user']);
        // the menus with the same old icon that keep it
        $organization = DB::table('admin_menu')->where('menu_type', 'table')->where('menu_name', 'organization')->value('icon');
        $master = DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'master')->value('icon');

        $this->migrate();

        $this->assertSame('fa-sliders', $this->row('system', 'safety_check_setting')->icon ?? null);
        $this->assertSame('fa-floppy-o', $this->row('system', 'backup')->icon ?? null);
        $this->assertSame('fa-id-card-o', $this->row('system', 'guests')->icon ?? null);
        $this->assertSame('fa-eyedropper', $this->row('system', 'cell_style_preset')->icon ?? null);
        $this->assertSame('fa-star', $this->row('system', 'menu')->icon ?? null);
        $this->assertSame('fa-user', $this->row('parent_node', 'admin_user')->icon ?? null);
        $this->assertSame($organization, DB::table('admin_menu')->where('menu_type', 'table')->where('menu_name', 'organization')->value('icon'));
        $this->assertSame($master, DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'master')->value('icon'));

        // again: nothing more
        $after = $this->snapshot();
        $this->migrate();
        $this->assertEquals($after, $this->snapshot());

        // the other two with the old icon change too
        DB::table('admin_menu')->where('id', $this->row('system', 'menu')->id)->update(['icon' => 'fa-sitemap']);
        DB::table('admin_menu')->where('id', $this->row('parent_node', 'admin_user')->id)->update(['icon' => 'fa-users']);
        $this->migrate();
        $this->assertSame('fa-bars', $this->row('system', 'menu')->icon ?? null);
        $this->assertSame('fa-user-circle', $this->row('parent_node', 'admin_user')->icon ?? null);
    }
}
