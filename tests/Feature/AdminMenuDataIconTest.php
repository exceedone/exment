<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Services\MenuArranger;
use Exceedone\Exment\Services\MenuTitle;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\DB;

/**
 * The group "Admin: Data" (admin_data) has the same icon on a new site and on a site updated from
 * before 8.0.0: fa-table, through the migration 2027_04_04_000001 while the icon is still the one
 * Exment gave before (fa-th-large). As AdminMenuDistinctIconsTest.
 */
class AdminMenuDataIconTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected const MIGRATION = '2027_04_04_000001_admin_menu_data_icon_as_new_sites.php';

    protected const OLD = 'fa-th-large';

    protected const NEW = 'fa-table';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        MenuTitle::reset();
    }

    protected function migrate(bool $down = false): void
    {
        $migration = require exment_package_path('database/migrations/' . static::MIGRATION);
        if ($down) {
            $migration->down();
        } else {
            $migration->up();
        }
    }

    /**
     * The id of the group admin_data (made when the site of the test has none).
     */
    protected function groupId(): int
    {
        $id = DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'admin_data')->orderBy('id')->value('id');
        if (!isset($id)) {
            $id = DB::table('admin_menu')->insertGetId([
                'parent_id' => 0, 'order' => 91, 'title' => 'Admin: Data', 'icon' => static::NEW, 'uri' => null,
                'menu_type' => 'parent_node', 'menu_name' => 'admin_data', 'menu_target' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        return intval($id);
    }

    protected function icon(int $id): ?string
    {
        $icon = DB::table('admin_menu')->where('id', $id)->value('icon');
        return isset($icon) ? strval($icon) : null;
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

    public function testANewSiteHasTheIcon(): void
    {
        $json = json_decode(strval(file_get_contents(exment_package_path('system_template/config.json'))), true);
        $icon = null;
        foreach ($json['admin_menu'] as $menu) {
            if ($menu['menu_type'] === 'parent_node' && $menu['menu_name'] === 'admin_data') {
                $icon = $menu['icon'] ?? null;
            }
        }
        $this->assertSame(static::NEW, $icon);
        $this->assertSame(static::NEW, MenuArranger::ADMIN_GROUPS['admin_data'][0]);
        $this->assertSame(static::NEW, MenuArranger::SETTINGS['admin_data'][0]);

        // the migration has nothing to change on a new site
        $this->groupId();
        $before = $this->snapshot();
        $this->migrate();
        $this->assertEquals($before, $this->snapshot());
    }

    public function testTheMigrationChangesOnlyTheIconExmentGave(): void
    {
        $id = $this->groupId();
        DB::table('admin_menu')->where('id', $id)->update(['icon' => static::OLD]);

        $this->migrate();
        $this->assertSame(static::NEW, $this->icon($id));

        // again: nothing more
        $after = $this->snapshot();
        $this->migrate();
        $this->assertEquals($after, $this->snapshot());

        // an icon the administrator chose stays
        DB::table('admin_menu')->where('id', $id)->update(['icon' => 'fa-star']);
        $this->migrate();
        $this->assertSame('fa-star', $this->icon($id));
    }

    public function testDownGivesBackTheIconBefore(): void
    {
        $id = $this->groupId();
        DB::table('admin_menu')->where('id', $id)->update(['icon' => static::OLD]);

        $this->migrate();
        $this->assertSame(static::NEW, $this->icon($id));
        $this->migrate(true);
        $this->assertSame(static::OLD, $this->icon($id));

        // an icon the administrator chose stays
        DB::table('admin_menu')->where('id', $id)->update(['icon' => 'fa-star']);
        $this->migrate(true);
        $this->assertSame('fa-star', $this->icon($id));
    }
}
