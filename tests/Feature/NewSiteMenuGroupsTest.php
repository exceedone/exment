<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\DB;

/**
 * The first menu of a new site (system_template, ISS02819; since 8.0.0 ISS03082):
 * the settings in the eight groups of the admin screens, the master data under
 * "Master", the file server under "Groupware". "admin" (Admin: Settings) keeps
 * its name, so what is added under it later (the migrations, the feature
 * management, the safety check) still finds it.
 */
class NewSiteMenuGroupsTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    /**
     * @return string[]
     */
    protected function children(string $parent): array
    {
        $id = DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', $parent)->value('id');
        $this->assertNotNull($id, "the parent $parent");
        return DB::table('admin_menu')->where('parent_id', $id)->orderBy('order')->orderBy('id')->pluck('menu_name')->map(function ($name) {
            return strval($name);
        })->all();
    }

    public function testTheSettingsAreInTheGroupsOfTheAdminScreens(): void
    {
        // no "notify": its page only says that the notifications moved (GitHub #2289)
        $this->assertSame(['custom_table', 'studio', 'template', 'cell_style_preset', 'mail_template', 'document_layout', 'document_issuer', 'meili_setting'], $this->children('admin_data'));
        $this->assertSame(['loginuser', 'role_group', 'login_setting', 'guests', 'account_inactivity', 'access_reviews', 'api_setting', 'country_filter'], $this->children('admin_user'));
        $this->assertSame(['workflow', 'automations', 'scheduled_jobs', 'sync'], $this->children('admin_automation'));
        $this->assertSame(['appearance', 'menu'], $this->children('admin_appearance'));
        $this->assertSame(['plugin'], $this->children('admin_plugins'));
        // the safety check is added under "admin" by its installer, and the table of the system logs
        // (a site that has it, 7.0) by the migration 2026_11_18 (a test before may have made that table);
        // the storage conversion is in the system template (and added by its migration on a site before)
        $this->assertSame(['system', 'feature', 'safety_check_setting', 'tuning', 'maintenance', 'storage_conversion'], array_values(array_diff($this->children('admin'), ['safety_check', 'system_logs'])));
        // the operation log with the log management
        $this->assertSame(['log_management', 'operation_log', 'log_alerts', 'log_integrity', 'insights', 'security_check'], $this->children('admin_logs'));
        $this->assertSame(['backup', 'version_thinning', 'storage_usage', 'mail_queue', 'trash'], $this->children('admin_tools'));
    }

    // GitHub #2289: a site made with the menu of 7.2.1 to 7.2.x loses the item, and only that one
    public function testTheOldNotifyItemIsRemovedOnlyWhileItIsThatItem(): void
    {
        $parent = DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'admin_data')->value('id');
        $row = ['parent_id' => $parent, 'order' => 6, 'title' => '通知', 'icon' => 'fa-bell', 'menu_type' => 'system', 'menu_name' => 'notify', 'created_at' => now(), 'updated_at' => now()];
        $old = DB::table('admin_menu')->insertGetId($row + ['uri' => 'notify', 'menu_target' => 'notify']);
        $elsewhere = DB::table('admin_menu')->insertGetId(array_merge($row, ['uri' => 'data/information', 'menu_target' => 'notify']));
        $withChild = DB::table('admin_menu')->insertGetId($row + ['uri' => 'notify', 'menu_target' => 'notify']);
        DB::table('admin_menu')->insert(['parent_id' => $withChild, 'order' => 1, 'title' => 'x', 'icon' => '', 'uri' => 'system', 'menu_type' => 'system', 'menu_name' => 'system', 'menu_target' => 'system', 'created_at' => now(), 'updated_at' => now()]);

        $migration = require __DIR__ . '/../../database/migrations/2026_12_11_000000_remove_old_notify_menu.php';
        $migration->up();
        $migration->up();

        $this->assertFalse(DB::table('admin_menu')->where('id', $old)->exists());
        $this->assertTrue(DB::table('admin_menu')->where('id', $elsewhere)->exists());
        $this->assertTrue(DB::table('admin_menu')->where('id', $withChild)->exists());
        $this->assertSame(['custom_table', 'studio', 'template', 'cell_style_preset', 'mail_template', 'document_layout', 'document_issuer', 'meili_setting'], array_values(array_diff($this->children('admin_data'), ['notify'])));
    }

    public function testTheSystemTemplateAndTheLayoutHaveTheStorageConversionMenuLast(): void
    {
        $config = json_decode(strval(file_get_contents(dirname(__DIR__, 2) . '/system_template/config.json')), true);
        $admin = array_values(array_map(function ($m) {
            return $m['menu_name'];
        }, array_filter($config['admin_menu'], function ($m) {
            return ($m['parent_name'] ?? null) === 'admin' && $m['menu_type'] === 'system';
        })));
        $this->assertSame('storage_conversion', end($admin));
        $layout = collect(\Exceedone\Exment\Services\MenuArranger::LAYOUT)->first(function ($g) {
            return $g[0] === 'admin';
        });
        $this->assertSame(['system', 'storage_conversion'], end($layout[1]));
        $grouped = collect(\Exceedone\Exment\Services\MenuArranger::GROUPED_LAYOUT)->first(function ($g) {
            return $g[0] === 'admin';
        });
        $this->assertSame(['system', 'storage_conversion'], end($grouped[1]));
    }

    public function testTheGroupsAreInOrder(): void
    {
        $roots = DB::table('admin_menu')->where('parent_id', 0)->orderBy('order')->orderBy('id')->pluck('menu_name')->map(function ($name) {
            return strval($name);
        })->all();
        $groups = ['home', 'groupware', 'master', 'admin_data', 'admin_user', 'admin_automation', 'admin_appearance', 'admin_plugins', 'admin', 'admin_logs', 'admin_tools'];
        $this->assertSame($groups, array_values(array_intersect($roots, $groups)));
        $this->assertSame(['file_server'], $this->children('groupware'));
        $this->assertSame(['base_info', 'organization', 'user', 'information'], $this->children('master'));
    }

    public function testAGroupIsMadeInTheOrderOfTheFeatureMap(): void
    {
        $id = \Exceedone\Exment\Model\Menu::groupParentId('project');
        $this->assertNotNull($id);
        $this->assertSame($id, \Exceedone\Exment\Model\Menu::groupParentId('project'), 'the second time finds it');
        $this->assertNull(\Exceedone\Exment\Model\Menu::groupParentId('no_such_group'));
        $row = DB::table('admin_menu')->where('id', $id)->first();
        $this->assertSame(0, intval($row->parent_id));
        $this->assertSame('parent_node', $row->menu_type);
        $this->assertSame(\Exceedone\Exment\Model\Menu::systemTitle('project'), $row->title);

        $roots = DB::table('admin_menu')->where('parent_id', 0)->orderBy('order')->orderBy('id')->pluck('menu_name')->map(function ($name) {
            return strval($name);
        })->all();
        $known = array_values(array_intersect($roots, ['home', 'groupware', 'project', 'master', 'admin_data', 'admin_user', 'admin']));
        $this->assertSame(['home', 'groupware', 'project', 'master', 'admin_data', 'admin_user', 'admin'], $known);
    }

    public function testAGroupWithNothingToShowIsHidden(): void
    {
        $admin = \Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        // the menus of a feature turned off are taken out of the tree before the check
        $this->assertFalse($admin->visible(['menu_type' => 'parent_node', 'menu_name' => 'groupware']));
        $this->assertFalse($admin->visible(['menu_type' => 'parent_node', 'menu_name' => 'groupware', 'children' => []]));
        $this->assertTrue($admin->visible(['menu_type' => 'parent_node', 'menu_name' => 'groupware', 'children' => [['menu_type' => 'custom', 'uri' => 'https://example.com/']]]));
        // a group of the admin screens of 8.0.0 with nothing in it to show
        $this->assertFalse($admin->visible(['menu_type' => 'parent_node', 'menu_name' => 'admin_logs', 'children' => []]));
        $this->assertFalse($admin->visible(['menu_type' => 'parent_node', 'menu_name' => 'admin_tools']));
        // a parent an administrator made, empty: shown as before (MenuNullUriTest)
        $this->assertTrue($admin->visible(['menu_type' => 'parent_node', 'menu_name' => 'my_folder', 'uri' => null]));
    }

    public function testEveryMenuOfTheTemplateIsASystemMenuOrATable(): void
    {
        $config = json_decode((string) file_get_contents(exment_package_path('system_template/config.json')), true);
        foreach ($config['admin_menu'] as $menu) {
            if ($menu['menu_type'] === 'system') {
                $this->assertArrayHasKey($menu['menu_name'], Define::MENU_SYSTEM_DEFINITION, $menu['menu_name']);
            }
        }
        $this->assertArrayHasKey('workflow_task', Define::MENU_SYSTEM_DEFINITION);
        $this->assertNotSame('menu.system_definitions.workflow_task', exmtrans('menu.system_definitions.workflow_task'));
    }
}
