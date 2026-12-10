<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\DB;

/**
 * The menus of the admin pages that had none (ISS03082) on an updated site: added at the end of
 * their group, nothing else moves.
 */
class AdminPagesMenuMigrationTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;
    use OldAdminMenuTrait;

    protected const MENUS = ['log_alerts', 'log_integrity', 'country_filter', 'document_layout', 'document_issuer'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        DB::table('admin_menu')->where('menu_type', 'system')->whereIn('menu_name', static::MENUS)->delete();
    }

    protected function migrate(): void
    {
        $migration = require base_path('vendor/exceedone/exment/database/migrations/2027_03_27_000001_add_menus_of_admin_pages_without_one.php');
        $migration->up();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function snapshot(): array
    {
        return DB::table('admin_menu')->orderBy('id')->get(['id', 'parent_id', 'order', 'title'])->map(function ($row) {
            return (array) $row;
        })->all();
    }

    protected function parentOf(string $name): ?string
    {
        $row = DB::table('admin_menu')->where('menu_type', 'system')->where('menu_name', $name)->first();
        if (!isset($row)) {
            return null;
        }
        return strval(DB::table('admin_menu')->where('id', $row->parent_id)->value('menu_name'));
    }

    /**
     * @param string[] $candidates
     */
    protected function groupOf(array $candidates): ?string
    {
        foreach ($candidates as $group) {
            if (DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', $group)->exists()) {
                return $group;
            }
        }
        return null;
    }

    public function testTheMenusAreAddedAtTheEndOfTheirGroup(): void
    {
        // an administrator arranged the menu as they like
        $admin = DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'admin')->value('id');
        DB::table('admin_menu')->where('parent_id', $admin)->where('menu_type', 'system')->where('menu_name', 'system')->update(['order' => 500]);
        $before = $this->snapshot();

        $this->migrate();

        // the menus there before: the same
        $ids = array_column($before, 'id');
        $after = array_values(array_filter($this->snapshot(), function ($row) use ($ids) {
            return in_array($row['id'], $ids, true);
        }));
        $this->assertEquals($before, $after);

        $expected = [
            'log_alerts' => $this->groupOf(['admin_logs', 'admin']),
            'log_integrity' => $this->groupOf(['admin_logs', 'admin']),
            'country_filter' => $this->groupOf(['admin_user', 'admin']),
            'document_layout' => $this->groupOf(['admin_data', 'admin']),
            'document_issuer' => $this->groupOf(['admin_data', 'admin']),
        ];
        foreach ($expected as $name => $group) {
            $this->assertSame($group, $this->parentOf($name), $name);
            $row = DB::table('admin_menu')->where('menu_type', 'system')->where('menu_name', $name)->first();
            $this->assertSame(\Exceedone\Exment\Model\Define::MENU_SYSTEM_DEFINITION[$name]['uri'], $row->uri);
            // at the end of the group
            $max = intval(DB::table('admin_menu')->where('parent_id', $row->parent_id)->where('menu_name', '<>', $name)->whereNotIn('menu_name', static::MENUS)->max('order'));
            $this->assertGreaterThan($max, intval($row->order), $name);
        }

        // again: nothing more
        $this->migrate();
        foreach (static::MENUS as $name) {
            $this->assertSame(1, DB::table('admin_menu')->where('menu_type', 'system')->where('menu_name', $name)->count(), $name);
        }
    }

    public function testASiteOf71GetsThemInAdminSetting(): void
    {
        $this->makeOldAdminMenu();
        $this->migrate();
        foreach (static::MENUS as $name) {
            $this->assertSame('admin', $this->parentOf($name), $name);
        }
    }

    public function testASiteWithoutTheGroupsGetsNothing(): void
    {
        foreach (DB::table('admin_menu')->where('menu_type', 'parent_node')->whereIn('menu_name', ['admin', 'admin_data', 'admin_user', 'admin_logs'])->get() as $row) {
            DB::table('admin_menu')->where('id', $row->id)->update(['menu_name' => 'mine_' . $row->menu_name]);
        }
        $this->migrate();
        foreach (static::MENUS as $name) {
            $this->assertNull($this->parentOf($name), $name);
        }
    }

    public function testAMenuTheSiteHasStaysWhereItIs(): void
    {
        $master = DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'master')->value('id');
        DB::table('admin_menu')->insert([
            'parent_id' => $master, 'order' => 7, 'title' => 'Our alerts', 'icon' => 'fa-bell', 'uri' => 'log_alerts',
            'menu_type' => 'system', 'menu_name' => 'log_alerts', 'menu_target' => 'log_alerts', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->migrate();
        $this->assertSame('master', $this->parentOf('log_alerts'));
        $this->assertSame(1, DB::table('admin_menu')->where('menu_type', 'system')->where('menu_name', 'log_alerts')->count());
    }
}
