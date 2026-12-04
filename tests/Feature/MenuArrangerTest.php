<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Services\MenuArranger;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\DB;

/**
 * "Arrange in the standard order" (Services\MenuArranger, ISS02819): also a
 * site with other menus among the admin settings (Exment SaaS) gets the menu
 * of a new site; the other menus stay, and "Undo" puts everything back.
 */
class MenuArrangerTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;
    use OldAdminMenuTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        // a site of 7.1: one "Admin Setting" with a menu of its own in the middle, "Manage Master" third, "HOME"
        $this->makeOldAdminMenu();
        DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'master')->update(['order' => 3, 'title' => 'マスター管理']);
        DB::table('admin_menu')->where('menu_type', 'system')->where('menu_name', 'home')->update(['title' => 'HOME']);
        DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'admin')->update(['title' => '管理者設定']);
        $admin = DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'admin')->value('id');
        DB::table('admin_menu')->insert([
            'parent_id' => $admin, 'order' => 4, 'title' => 'テナント設定', 'icon' => 'fa-building', 'uri' => 'tenant-settings',
            'menu_type' => 'custom', 'menu_name' => 'tenant-settings', 'menu_target' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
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

    /**
     * @return string[]
     */
    protected function children(string $parent): array
    {
        $id = DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', $parent)->value('id');
        $this->assertNotNull($id, $parent);
        return DB::table('admin_menu')->where('parent_id', $id)->orderBy('order')->orderBy('id')->pluck('menu_name')->map(function ($name) {
            return strval($name);
        })->all();
    }

    public function testASiteWithOtherMenusGetsTheStandardOrder(): void
    {
        $arranger = new MenuArranger();
        $this->assertNotEmpty($arranger->plan());
        $arranger->arrange();

        $this->assertSame(['custom_table', 'studio', 'menu', 'workflow', 'mail_template', 'template'], array_values(array_intersect($this->children('admin_data'), ['custom_table', 'studio', 'menu', 'workflow', 'mail_template', 'notify', 'cell_style_preset', 'template'])));
        $this->assertSame(['loginuser', 'role_group', 'login_setting', 'api_setting'], array_values(array_intersect($this->children('admin_user'), ['loginuser', 'role_group', 'login_setting', 'api_setting', 'operation_log'])));
        $system = $this->children('admin');
        $this->assertSame('system', $system[0]);
        $this->assertContains('tenant-settings', $system, 'a menu of the site stays in "Settings: System"');
        $this->assertSame(90, intval(DB::table('admin_menu')->where('menu_name', 'master')->value('order')));
        // the file server, then the menus of plugins the machine may have (e.g. the mail of the groupware)
        $groupware = $this->children('groupware');
        $this->assertSame('file_server', $groupware[0] ?? null);
        $others = array_slice($groupware, 1);
        $this->assertSame([], DB::table('admin_menu')->whereIn('menu_name', $others)->where('menu_type', '<>', 'plugin')->pluck('menu_name')->all(), 'only plugins after the file server');
        $this->assertSame(trans('exment::exment.menu.arrange.title_home', [], \Exceedone\Exment\Model\Menu::siteLocale()), DB::table('admin_menu')->where('menu_name', 'home')->value('title'));

        // arranged: nothing more to do
        $this->assertSame([], (new MenuArranger())->plan());
    }

    public function testUndoPutsTheMenuBack(): void
    {
        $before = $this->snapshot();
        $arranger = new MenuArranger();
        $arranger->arrange();
        $this->assertTrue($arranger->canRestore());

        $this->assertTrue($arranger->restore());
        $this->assertEquals($before, $this->snapshot(), 'the same rows, parents, orders and titles; the groups it made are gone');
        $this->assertFalse((new MenuArranger())->canRestore());
    }

    /**
     * The official sales plugins (the sales app and the sales and billing one) go into the group
     * "Sales & customers" of the feature map, as ExmentPM goes into "Projects".
     */
    public function testTheSalesPluginsGoIntoTheSalesGroup(): void
    {
        foreach (['ExmentCRM' => 'exment_crm', 'ExmentSales' => 'exment_sales'] as $name => $menuName) {
            // the plugin of the machine if it is installed there (the names are unique), else a new one
            $plugin = \Exceedone\Exment\Model\Plugin::query()->where('plugin_name', $name)->first() ?? new \Exceedone\Exment\Model\Plugin();
            $plugin->uuid = $plugin->uuid ?: (string) \Illuminate\Support\Str::uuid();
            $plugin->plugin_name = $name;
            $plugin->plugin_view_name = $name;
            $plugin->plugin_types = \Exceedone\Exment\Enums\PluginType::PAGE;
            $plugin->active_flg = true;
            $plugin->version = '0.1.0';
            $plugin->save();
            DB::table('admin_menu')->insert([
                'parent_id' => 0, 'order' => 50, 'title' => $name, 'icon' => 'fa-briefcase', 'uri' => '',
                'menu_type' => 'plugin', 'menu_name' => $menuName, 'menu_target' => strval($plugin->id), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        (new MenuArranger())->arrange();

        $this->assertEqualsCanonicalizing(['exment_crm', 'exment_sales'], array_values(array_intersect($this->children('sales'), ['exment_crm', 'exment_sales'])));
    }

    public function testATitleAnAdministratorGaveStays(): void
    {
        DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'master')->update(['title' => 'Our masters']);
        (new MenuArranger())->arrange();
        $this->assertSame('Our masters', DB::table('admin_menu')->where('menu_name', 'master')->value('title'));
    }
}
