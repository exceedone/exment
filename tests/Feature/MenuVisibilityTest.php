<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\MenuVisibility;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\DB;

/**
 * Who sees which menu (ISS02831): what the left menu, the editing of the
 * menus and the template export show, for each thing that hides a menu -
 * a feature not used (Feature management), demo mode, the menu of a plugin
 * turned off, the permissions, a group with nothing to show, a group only
 * for some role groups, and a system administrator.
 *
 * Written before the decision was moved into one place
 * (Services\MenuVisibility), to keep the results as they were.
 */
class MenuVisibilityTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    /** @var int a role group of user1 only */
    protected $roleGroupId;

    /** @var string */
    protected $pluginName;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Features::reset();
        config(['exment.features_locked' => '']);
        $this->makeMenus();
    }

    protected function tearDown(): void
    {
        config(['exment.demo_mode' => false]);
        MenuVisibility::reset();
        Features::reset();
        System::clearRequestSession();
        parent::tearDown();
    }

    // the menus of the test ------------------------------------------------------------

    /**
     * @param array<string, mixed> $row
     */
    protected function insertMenu(array $row): int
    {
        if (isset($row['options']) && is_array($row['options'])) {
            $row['options'] = json_encode($row['options']);
        }
        return intval(DB::table('admin_menu')->insertGetId($row + [
            'parent_id' => 0,
            'order' => 900,
            'icon' => 'fa-star',
            'uri' => null,
            'menu_target' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    protected function makeMenus(): void
    {
        $role = new RoleGroup();
        $role->role_group_name = 'mvis_role';
        $role->role_group_view_name = 'mvis_role';
        $role->save();
        $this->roleGroupId = intval($role->id);
        $user1 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        RoleGroupUserOrganization::insert(['role_group_id' => $role->id, 'role_group_user_org_type' => 'user', 'role_group_target_id' => $user1->base_user_id]);

        $plugin = new Plugin();
        $plugin->uuid = (string)\Illuminate\Support\Str::uuid();
        $plugin->plugin_name = $this->pluginName = 'MvisTestPlugin';
        $plugin->plugin_view_name = 'Mvis';
        $plugin->plugin_types = \Exceedone\Exment\Enums\PluginType::PAGE;
        $plugin->active_flg = false;
        $plugin->version = '1.0.0';
        $plugin->save();

        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        $organization = CustomTable::getEloquent(SystemTableName::ORGANIZATION);

        // a group of the site with something in it for everyone
        $open = $this->insertMenu(['title' => 'mvis-open', 'menu_type' => 'parent_node', 'menu_name' => 'mvis_open']);
        $this->insertMenu(['parent_id' => $open, 'order' => 1, 'title' => 'mvis-table', 'menu_type' => 'table', 'menu_name' => 'mvis_table', 'menu_target' => $table->id]);
        $this->insertMenu(['parent_id' => $open, 'order' => 2, 'title' => 'mvis-sys-menu', 'menu_type' => 'system', 'menu_name' => 'mvis_sys_menu', 'menu_target' => 'menu']);
        $this->insertMenu(['parent_id' => $open, 'order' => 3, 'title' => 'mvis-sys-studio', 'menu_type' => 'system', 'menu_name' => 'mvis_sys_studio', 'menu_target' => 'studio']);
        $this->insertMenu(['parent_id' => $open, 'order' => 4, 'title' => 'mvis-studio-link', 'menu_type' => 'custom', 'menu_name' => 'mvis_studio_link', 'uri' => 'studio']);
        $this->insertMenu(['parent_id' => $open, 'order' => 5, 'title' => 'mvis-sys-backup', 'menu_type' => 'system', 'menu_name' => 'mvis_sys_backup', 'menu_target' => 'backup']);
        $this->insertMenu(['parent_id' => $open, 'order' => 6, 'title' => 'mvis-plugin', 'menu_type' => 'plugin', 'menu_name' => 'mvis_plugin', 'menu_target' => $plugin->id]);
        $this->insertMenu(['parent_id' => $open, 'order' => 7, 'title' => 'mvis-org', 'menu_type' => 'table', 'menu_name' => 'mvis_org', 'menu_target' => $organization->id]);
        $this->insertMenu(['parent_id' => $open, 'order' => 8, 'title' => 'mvis-ext', 'menu_type' => 'custom', 'menu_name' => 'mvis_ext', 'uri' => 'https://example.com/mvis']);
        // a menu of a table or a plugin that is not there any more
        $this->insertMenu(['parent_id' => $open, 'order' => 9, 'title' => 'mvis-gone-table', 'menu_type' => 'table', 'menu_name' => 'mvis_gone_table', 'menu_target' => 999999]);
        $this->insertMenu(['parent_id' => $open, 'order' => 10, 'title' => 'mvis-gone-plugin', 'menu_type' => 'plugin', 'menu_name' => 'mvis_gone_plugin', 'menu_target' => 999999]);

        // a group only for a role group (user1's)
        $limited = $this->insertMenu(['title' => 'mvis-limited', 'menu_type' => 'parent_node', 'menu_name' => 'mvis_limited', 'options' => ['visible_role_groups' => [$this->roleGroupId]]]);
        $this->insertMenu(['parent_id' => $limited, 'title' => 'mvis-limited-ext', 'menu_type' => 'custom', 'menu_name' => 'mvis_limited_ext', 'uri' => 'https://example.com/limited']);

        // a group with only the settings of the administrators in it
        $admin = $this->insertMenu(['title' => 'mvis-admin', 'menu_type' => 'parent_node', 'menu_name' => 'mvis_admin']);
        $this->insertMenu(['parent_id' => $admin, 'title' => 'mvis-admin-role', 'menu_type' => 'system', 'menu_name' => 'mvis_admin_role', 'menu_target' => 'role_group']);

        // a group of the feature map with only a menu of a feature in it
        $map = $this->insertMenu(['title' => 'mvis-map', 'menu_type' => 'parent_node', 'menu_name' => 'hr']);
        $this->insertMenu(['parent_id' => $map, 'title' => 'mvis-map-studio', 'menu_type' => 'custom', 'menu_name' => 'mvis_map_studio', 'uri' => 'studio']);

        // a group of the site with only a menu of a feature in it
        $site = $this->insertMenu(['title' => 'mvis-site', 'menu_type' => 'parent_node', 'menu_name' => 'mvis_site']);
        $this->insertMenu(['parent_id' => $site, 'title' => 'mvis-site-studio', 'menu_type' => 'custom', 'menu_name' => 'mvis_site_studio', 'uri' => 'studio']);

        // groups with nothing in them: one of the feature map, one of the site
        $this->insertMenu(['title' => 'mvis-empty-map', 'menu_type' => 'parent_node', 'menu_name' => 'sales']);
        $this->insertMenu(['title' => 'mvis-empty-site', 'menu_type' => 'parent_node', 'menu_name' => 'mvis_empty_site']);

        System::clearRequestSession();
    }

    /**
     * @param array<string, mixed> $settings
     */
    protected function setFeatures(array $settings): void
    {
        Features::save($settings);
        System::clearRequestSession();
        Features::reset();
    }

    protected function login(string $loginId): LoginUser
    {
        System::clearRequestSession();
        Features::reset();
        $user = LoginUser::findOrFail($loginId);
        $this->be($user);
        return $user;
    }

    // what each place shows -----------------------------------------------------------

    /**
     * The rows of the menu (Menu::allNodes()) of the test, by their title.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function rows(bool $withHidden = false): array
    {
        $menu = new Menu();
        if ($withHidden) {
            $menu->withHidden();
        }
        return collect($menu->allNodes())->filter(function ($row) {
            return str_starts_with(strval($row['title']), 'mvis-');
        })->keyBy('title')->all();
    }

    /**
     * The titles of the left menu of the user, as the sidebar walks the tree:
     * a node the user sees, and in it the children the user sees.
     *
     * @return string[]
     */
    protected function leftMenu(LoginUser $user): array
    {
        $titles = [];
        $walk = function (array $nodes) use (&$walk, &$titles, $user) {
            foreach ($nodes as $node) {
                if (!$user->visible($node)) {
                    continue;
                }
                $titles[] = strval($node['title']);
                if (isset($node['children'])) {
                    $walk($node['children']);
                }
            }
        };
        $walk((new Menu())->toTree());
        return array_values(array_filter($titles, function ($title) {
            return str_starts_with($title, 'mvis-');
        }));
    }

    /**
     * The left menu as the page shows it.
     */
    protected function sidebar(): string
    {
        $response = $this->get(admin_url('data/' . TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL));
        $response->assertOk();
        $html = strval($response->getContent());
        // the menu itself (not the favorites above it)
        $this->assertSame(1, preg_match('/<ul class="sidebar-menu"(?: id="exm-sidebar-menu")?>/', $html, $m, PREG_OFFSET_CAPTURE));
        $start = intval($m[0][1] ?? 0);
        $end = strpos($html, '<!-- /.sidebar-menu -->');
        $this->assertNotFalse($end);
        return substr($html, intval($start), intval($end) - intval($start));
    }

    /**
     * The menus a template takes (TemplateExporter::setTemplateMenu), of the test.
     *
     * @param string[] $targetTables
     * @return string[]
     */
    protected function exported(array $targetTables = []): array
    {
        /** @var array<string, mixed> $config */
        $config = [];
        $method = new \ReflectionMethod(\Exceedone\Exment\Services\TemplateImportExport\TemplateExporter::class, 'setTemplateMenu');
        $method->setAccessible(true);
        $method->invokeArgs(null, [&$config, $targetTables, false]);
        $names = array_map('strval', array_column($config['admin_menu'] ?? [], 'menu_name'));
        return array_values(array_filter($names, function ($name) {
            return str_starts_with($name, 'mvis_') || in_array($name, ['hr', 'sales'], true);
        }));
    }

    // the tests --------------------------------------------------------------------------

    public function testTheRowsOfTheMenu(): void
    {
        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => null, 'menu' => true]]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $rows = $this->rows();
        // the menus of a table or a plugin that is not there: never
        $this->assertArrayNotHasKey('mvis-gone-table', $rows);
        $this->assertArrayNotHasKey('mvis-gone-plugin', $rows);
        // what a row gets: the uri, the icon
        $this->assertSame('data/' . TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL, $rows['mvis-table']['uri']);
        $this->assertSame('auth/menu', $rows['mvis-sys-menu']['uri']);
        $this->assertSame('plugins/mvis_test_plugin', $rows['mvis-plugin']['uri']);
        $this->assertNull($rows['mvis-open']['uri']);
        $this->assertArrayNotHasKey('feature_hidden', $rows['mvis-sys-studio']);
        // the same with the hidden ones, nothing is hidden
        $this->assertSame(array_keys($rows), array_keys($this->rows(true)));
    }

    public function testAFeatureNotUsed(): void
    {
        $this->setFeatures(['studio' => ['enabled' => false, 'role_groups' => null, 'menu' => true]]);
        $admin = $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);

        // its system menu and a menu to its page: not in the menu of the pages
        $rows = $this->rows();
        $this->assertArrayNotHasKey('mvis-sys-studio', $rows);
        $this->assertArrayNotHasKey('mvis-studio-link', $rows);
        $this->assertArrayNotHasKey('mvis-map-studio', $rows);
        $this->assertArrayHasKey('mvis-table', $rows);

        // kept and marked for the editing and the templates
        $hidden = $this->rows(true);
        foreach (['mvis-sys-studio', 'mvis-studio-link', 'mvis-map-studio', 'mvis-site-studio'] as $title) {
            $this->assertTrue($hidden[$title]['feature_hidden'] ?? false, $title);
        }
        $this->assertArrayNotHasKey('feature_hidden', $hidden['mvis-table']);

        // the left menu: a group of the feature map with nothing left goes,
        // a group of the site with nothing left stays (as an empty group of the site)
        $left = $this->leftMenu($admin);
        $this->assertNotContains('mvis-sys-studio', $left);
        $this->assertNotContains('mvis-studio-link', $left);
        $this->assertNotContains('mvis-map', $left);
        $this->assertContains('mvis-site', $left);
        $this->assertNotContains('mvis-site-studio', $left);

        // a template takes them all
        $exported = $this->exported();
        foreach (['mvis_sys_studio', 'mvis_studio_link', 'hr', 'mvis_map_studio', 'mvis_site', 'mvis_site_studio'] as $name) {
            $this->assertContains($name, $exported, $name);
        }

        // the editing of the menus shows them, marked
        $page = $this->get(admin_url('auth/menu'));
        $page->assertOk();
        $page->assertSee('mvis-sys-studio');
        $page->assertSee('mvis-studio-link');
        $page->assertSee(exmtrans('menu.feature_hidden'));
    }

    public function testTheMenuOfAFeatureTurnedOff(): void
    {
        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => null, 'menu' => false]]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $rows = $this->rows();
        // the system menu goes, a menu to the page stays (the page is there)
        $this->assertArrayNotHasKey('mvis-sys-studio', $rows);
        $this->assertArrayHasKey('mvis-studio-link', $rows);
        $this->assertTrue($this->rows(true)['mvis-sys-studio']['feature_hidden'] ?? false);
    }

    public function testAFeatureForSomeRoleGroups(): void
    {
        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => [$this->roleGroupId], 'menu' => true]]);

        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertArrayHasKey('mvis-sys-studio', $this->rows());
        $this->assertArrayHasKey('mvis-studio-link', $this->rows());

        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertArrayNotHasKey('mvis-sys-studio', $this->rows());
        $this->assertArrayNotHasKey('mvis-studio-link', $this->rows());
        $this->assertTrue($this->rows(true)['mvis-studio-link']['feature_hidden'] ?? false);

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertArrayHasKey('mvis-sys-studio', $this->rows());
    }

    public function testDemoMode(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertArrayHasKey('mvis-sys-backup', $this->rows());

        config(['exment.demo_mode' => true]);
        // not in the menu, not in the editing either, not in a template
        $this->assertArrayNotHasKey('mvis-sys-backup', $this->rows());
        $this->assertArrayNotHasKey('mvis-sys-backup', $this->rows(true));
        $this->assertNotContains('mvis_sys_backup', $this->exported());
        $this->assertArrayHasKey('mvis-sys-menu', $this->rows());
    }

    public function testTheMenuOfAPluginTurnedOff(): void
    {
        $admin = $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertContains('mvis-plugin', $this->leftMenu($admin));

        $this->setFeatures([Features::PLUGIN_PREFIX . $this->pluginName => ['menu' => false]]);
        $admin = $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertArrayNotHasKey('mvis-plugin', $this->rows());
        $this->assertTrue($this->rows(true)['mvis-plugin']['feature_hidden'] ?? false);
        $this->assertNotContains('mvis-plugin', $this->leftMenu($admin));
        $this->assertContains('mvis_plugin', $this->exported());
    }

    public function testThePermissions(): void
    {
        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => null, 'menu' => true]]);

        $admin = $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertSame([
            'mvis-open', 'mvis-table', 'mvis-sys-menu', 'mvis-sys-studio', 'mvis-studio-link', 'mvis-sys-backup', 'mvis-plugin', 'mvis-org', 'mvis-ext',
            'mvis-limited', 'mvis-limited-ext',
            'mvis-admin', 'mvis-admin-role',
            'mvis-map', 'mvis-map-studio',
            'mvis-site', 'mvis-site-studio',
            'mvis-empty-site',
        ], $this->leftMenu($admin));

        $user2 = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $left = $this->leftMenu($user2);
        // a table the user may see, an outside URL
        $this->assertContains('mvis-open', $left);
        $this->assertContains('mvis-table', $left);
        $this->assertContains('mvis-ext', $left);
        // the settings of the administrators: not, nor their group
        $this->assertNotContains('mvis-sys-menu', $left);
        $this->assertNotContains('mvis-sys-backup', $left);
        $this->assertNotContains('mvis-admin', $left);
        $this->assertNotContains('mvis-admin-role', $left);
        // a group only for user1's role group: not
        $this->assertNotContains('mvis-limited', $left);
        $this->assertNotContains('mvis-limited-ext', $left);
        // the groups with nothing in them
        $this->assertNotContains('mvis-empty-map', $left);
        $this->assertSame($left, $this->leftMenu($user2), 'the same the second time');

        // with a table of the target tables, a template takes the menus of those tables
        // and the groups they are in (as the user who exports sees them)
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertSame(['mvis_open', 'mvis_table'], $this->exported([TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL]));
    }

    public function testAGroupForSomeRoleGroups(): void
    {
        $this->assertContains('mvis-limited', $this->leftMenu($this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)));
        $this->assertContains('mvis-limited-ext', $this->leftMenu($this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)));
        $this->assertNotContains('mvis-limited', $this->leftMenu($this->login(TestDefine::TESTDATA_USER_LOGINID_USER2)));
        $this->assertContains('mvis-limited', $this->leftMenu($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN)));

        // the editing of the menus and a template: the group is there, whoever looks
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertArrayHasKey('mvis-limited', $this->rows(true));
        $this->assertContains('mvis_limited', $this->exported());
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertArrayHasKey('mvis-limited', $this->rows());
    }

    /**
     * A group only for some role groups (e.g. the group of a pack, for the role groups of the
     * pack) with tables in it: a user who is not in those role groups but has a permission on a
     * table of it (given by another role group) sees the group with that table, and nothing else
     * of it; with no permission on a table of it, not the group.
     */
    public function testAGroupForSomeRoleGroupsShowsTheTablesOfTheUser(): void
    {
        $this->setFeatures([\Exceedone\Exment\Services\Features::SITE_THEME => ['enabled' => false, 'role_groups' => null, 'menu' => true]]);
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        $none = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NO_PERMISSION);
        $pack = $this->insertMenu(['title' => 'mvis-pack', 'menu_type' => 'parent_node', 'menu_name' => 'mvis_pack', 'options' => ['visible_role_groups' => [$this->roleGroupId]]]);
        $this->insertMenu(['parent_id' => $pack, 'order' => 1, 'title' => 'mvis-pack-table', 'menu_type' => 'table', 'menu_name' => 'mvis_pack_table', 'menu_target' => $table->id]);
        $this->insertMenu(['parent_id' => $pack, 'order' => 2, 'title' => 'mvis-pack-none', 'menu_type' => 'table', 'menu_name' => 'mvis_pack_none', 'menu_target' => $none->id]);
        $this->insertMenu(['parent_id' => $pack, 'order' => 3, 'title' => 'mvis-pack-ext', 'menu_type' => 'custom', 'menu_name' => 'mvis_pack_ext', 'uri' => 'https://example.com/pack']);
        $closed = $this->insertMenu(['title' => 'mvis-closed', 'menu_type' => 'parent_node', 'menu_name' => 'mvis_closed', 'options' => ['visible_role_groups' => [$this->roleGroupId]]]);
        $this->insertMenu(['parent_id' => $closed, 'title' => 'mvis-closed-none', 'menu_type' => 'table', 'menu_name' => 'mvis_closed_none', 'menu_target' => $none->id]);

        // user2: not in the role group; a permission on the first table only
        $user2 = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $tree = $this->treeTitles(MenuVisibility::forUser($user2)->tree());
        $this->assertContains('mvis-pack', $tree);
        $this->assertContains('mvis-pack-table', $tree);
        foreach (['mvis-pack-none', 'mvis-pack-ext', 'mvis-closed', 'mvis-closed-none'] as $title) {
            $this->assertNotContains($title, $tree, $title);
        }
        $this->assertSame($tree, $this->treeTitles(app(\Exceedone\Exment\Exment::class)->menu()), 'the sidebar');
        // the page: the group with one menu for user2 is drawn as that menu (withoutGroupsOfOne)
        $sidebar = $this->sidebar();
        $this->assertStringContainsString('<span>mvis-pack-table</span>', $sidebar);
        foreach (['mvis-pack', 'mvis-pack-none', 'mvis-pack-ext', 'mvis-closed', 'mvis-closed-none'] as $title) {
            $this->assertStringNotContainsString('<span>' . $title . '</span>', $sidebar, $title);
        }

        // user1: in the role group, sees all of it the permissions allow
        $user1 = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $tree = $this->treeTitles(MenuVisibility::forUser($user1)->tree());
        foreach (['mvis-pack', 'mvis-pack-table', 'mvis-pack-ext'] as $title) {
            $this->assertContains($title, $tree, $title);
        }

        // a system administrator: everything
        $admin = $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $tree = $this->treeTitles(MenuVisibility::forUser($admin)->tree());
        foreach (['mvis-pack', 'mvis-pack-table', 'mvis-pack-none', 'mvis-pack-ext', 'mvis-closed', 'mvis-closed-none'] as $title) {
            $this->assertContains($title, $tree, $title);
        }
    }

    public function testTheOrganizationsNotUsed(): void
    {
        $admin = $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertContains('mvis-org', $this->leftMenu($admin));

        System::organization_available(false);
        $admin = $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertNotContains('mvis-org', $this->leftMenu($admin));
        // the row is there: only the left menu leaves it out
        $this->assertArrayHasKey('mvis-org', $this->rows());
    }

    public function testTheLeftMenuOfThePage(): void
    {
        // the one menu of the site: with the site theme on, the menu is split by area (the
        // settings in the menu of the settings) and this page shows the menu of the screens
        $this->setFeatures([
            'studio' => ['enabled' => false, 'role_groups' => null, 'menu' => true],
            \Exceedone\Exment\Services\Features::SITE_THEME => ['enabled' => false, 'role_groups' => null, 'menu' => true],
        ]);

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $sidebar = $this->sidebar();
        // (the groups with one menu, mvis-limited and mvis-admin, are drawn as that menu)
        foreach (['mvis-open', 'mvis-table', 'mvis-sys-menu', 'mvis-plugin', 'mvis-limited-ext', 'mvis-admin-role', 'mvis-site', 'mvis-empty-site'] as $title) {
            $this->assertStringContainsString('<span>' . $title . '</span>', $sidebar, $title);
        }
        foreach (['mvis-limited', 'mvis-admin', 'mvis-sys-studio', 'mvis-studio-link', 'mvis-map', 'mvis-empty-map', 'mvis-gone-table', 'mvis-gone-plugin'] as $title) {
            $this->assertStringNotContainsString('<span>' . $title . '</span>', $sidebar, $title);
        }

        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $sidebar = $this->sidebar();
        foreach (['mvis-open', 'mvis-table', 'mvis-ext'] as $title) {
            $this->assertStringContainsString('<span>' . $title . '</span>', $sidebar, $title);
        }
        foreach (['mvis-sys-menu', 'mvis-limited', 'mvis-admin', 'mvis-sys-studio', 'mvis-map', 'mvis-empty-map'] as $title) {
            $this->assertStringNotContainsString('<span>' . $title . '</span>', $sidebar, $title);
        }
    }

    /**
     * A group with one menu the user sees is drawn as that menu: its icon, title and link, at
     * the place of the group (a plain item of the menu, not a folder to open). A group with two
     * menus stays a folder; a group of two with one the user sees is drawn as that one. Only the
     * drawing: the tree and the rows are as they were.
     */
    public function testAGroupWithOneMenuIsDrawnAsThatMenu(): void
    {
        $this->setFeatures([\Exceedone\Exment\Services\Features::SITE_THEME => ['enabled' => false, 'role_groups' => null, 'menu' => true]]);
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        $none = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NO_PERMISSION);
        $one = $this->insertMenu(['title' => 'mvis-one', 'icon' => 'fa-folder', 'menu_type' => 'parent_node', 'menu_name' => 'mvis_one']);
        $oneChild = $this->insertMenu(['parent_id' => $one, 'title' => 'mvis-one-child', 'icon' => 'fa-rocket', 'menu_type' => 'table', 'menu_name' => 'mvis_one_child', 'menu_target' => $table->id]);
        $two = $this->insertMenu(['title' => 'mvis-two', 'icon' => 'fa-folder', 'menu_type' => 'parent_node', 'menu_name' => 'mvis_two']);
        $twoSeen = $this->insertMenu(['parent_id' => $two, 'order' => 1, 'title' => 'mvis-two-seen', 'icon' => 'fa-anchor', 'menu_type' => 'table', 'menu_name' => 'mvis_two_seen', 'menu_target' => $table->id]);
        $this->insertMenu(['parent_id' => $two, 'order' => 2, 'title' => 'mvis-two-none', 'icon' => 'fa-ban', 'menu_type' => 'table', 'menu_name' => 'mvis_two_none', 'menu_target' => $none->id]);
        // a group whose one menu is a group of one
        $outer = $this->insertMenu(['title' => 'mvis-outer', 'menu_type' => 'parent_node', 'menu_name' => 'mvis_outer']);
        $inner = $this->insertMenu(['parent_id' => $outer, 'title' => 'mvis-inner', 'menu_type' => 'parent_node', 'menu_name' => 'mvis_inner']);
        $deep = $this->insertMenu(['parent_id' => $inner, 'title' => 'mvis-deep', 'icon' => 'fa-leaf', 'menu_type' => 'custom', 'menu_name' => 'mvis_deep', 'uri' => 'https://example.com/deep']);
        System::clearRequestSession();
        $href = admin_url('data/' . TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);

        // a system administrator: one menu in mvis-one, two in mvis-two
        $admin = $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $sidebar = $this->sidebar();
        // mvis-one: its menu, at its place, with the menu's icon, title and link; no folder
        $this->assertMatchesRegularExpression('/<li data-menu-id="' . $oneChild . '">\s*<a href="' . preg_quote($href, '/') . '"[^>]*>\s*<i class="fa fa-rocket"><\/i>\s*<span>mvis-one-child<\/span>/', $sidebar);
        $this->assertStringNotContainsString('<span>mvis-one</span>', $sidebar);
        $this->assertStringNotContainsString('data-menu-id="' . $one . '"', $sidebar);
        // the page of that menu: it is an item of the top of the menu (not in a folder), the
        // one the menu marks "active" on its page as any item at the top (the link is the page)
        $this->assertSame([], $this->foldersAround($sidebar, 'data-menu-id="' . $oneChild . '"'));
        // mvis-two: the folder with its two menus, as before
        $this->assertStringContainsString('<li class="treeview" data-menu-id="' . $two . '">', $sidebar);
        foreach (['mvis-two', 'mvis-two-seen', 'mvis-two-none'] as $title) {
            $this->assertStringContainsString('<span>' . $title . '</span>', $sidebar, $title);
        }
        $this->assertSame([strval($two)], $this->foldersAround($sidebar, 'data-menu-id="' . $twoSeen . '"'));
        // a group of one in a group: the menu at the end
        $this->assertStringContainsString('<span>mvis-deep</span>', $sidebar);
        $this->assertSame([], $this->foldersAround($sidebar, 'data-menu-id="' . $deep . '"'));
        foreach (['mvis-outer', 'mvis-inner'] as $title) {
            $this->assertStringNotContainsString('<span>' . $title . '</span>', $sidebar, $title);
        }
        // only the drawing: the tree has the groups
        $tree = $this->treeTitles(MenuVisibility::forUser($admin)->tree());
        foreach (['mvis-one', 'mvis-one-child', 'mvis-two', 'mvis-outer', 'mvis-inner', 'mvis-deep'] as $title) {
            $this->assertContains($title, $tree, $title);
        }

        // user2: a permission on the table of mvis-two-seen only, mvis-two is drawn as it
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $sidebar = $this->sidebar();
        $this->assertMatchesRegularExpression('/<li data-menu-id="' . $twoSeen . '">\s*<a href="' . preg_quote($href, '/') . '"[^>]*>\s*<i class="fa fa-anchor"><\/i>\s*<span>mvis-two-seen<\/span>/', $sidebar);
        $this->assertSame([], $this->foldersAround($sidebar, 'data-menu-id="' . $twoSeen . '"'));
        foreach (['mvis-two', 'mvis-two-none'] as $title) {
            $this->assertStringNotContainsString('<span>' . $title . '</span>', $sidebar, $title);
        }
        // the rows are as they were
        $this->assertSame($two, intval(Menu::query()->where('menu_name', 'mvis_two')->value('id')));
        $this->assertSame($two, intval(Menu::query()->where('menu_name', 'mvis_two_seen')->value('parent_id')));
    }

    public function testWithoutGroupsOfOne(): void
    {
        $tree = [
            ['id' => 1, 'title' => 'one', 'icon' => 'fa-folder', 'children' => [
                ['id' => 2, 'title' => 'child', 'icon' => 'fa-rocket', 'uri' => 'data/a'],
            ]],
            ['id' => 3, 'title' => 'two', 'children' => [
                ['id' => 4, 'title' => 'a', 'uri' => 'data/a'],
                ['id' => 5, 'title' => 'b', 'uri' => 'data/b'],
            ]],
            ['id' => 6, 'title' => 'empty', 'children' => []],
            ['id' => 7, 'title' => 'leaf', 'uri' => 'data/c'],
            ['id' => 8, 'title' => 'outer', 'children' => [
                ['id' => 9, 'title' => 'inner', 'children' => [['id' => 10, 'title' => 'deep', 'uri' => 'data/d']]],
            ]],
            // a group whose one menu is a group of two: the group of two in its place
            ['id' => 11, 'title' => 'wrap', 'children' => [
                ['id' => 12, 'title' => 'pair', 'children' => [['id' => 13, 'title' => 'x', 'uri' => 'x'], ['id' => 14, 'title' => 'y', 'uri' => 'y']]],
            ]],
            // the link to the admin screens of the site is not drawn alone
            ['id' => 15, 'title' => 'more', 'children' => [['id' => '', 'title' => 'more settings', 'uri' => 'table', 'site_more_settings' => true]]],
        ];
        $drawn = MenuVisibility::withoutGroupsOfOne($tree);
        $this->assertSame(['child', 'two', 'empty', 'leaf', 'deep', 'pair', 'more'], array_column($drawn, 'title'));
        $this->assertSame(['id' => 2, 'title' => 'child', 'icon' => 'fa-rocket', 'uri' => 'data/a'], $drawn[0]);
        $this->assertSame($tree[1], $drawn[1]);
        $this->assertSame($tree[2], $drawn[2]);
        $this->assertSame($tree[3], $drawn[3]);
        $this->assertSame(['id' => 10, 'title' => 'deep', 'uri' => 'data/d'], $drawn[4]);
        $this->assertSame($tree[5]['children'][0], $drawn[5]);
        $this->assertSame($tree[6], $drawn[6]);
    }

    /**
     * The ids of the folders (li.treeview) an item of the drawn menu is in, the nearest first.
     *
     * @return string[]
     */
    protected function foldersAround(string $sidebar, string $needle): array
    {
        $at = strpos($sidebar, $needle);
        $this->assertNotFalse($at, $needle);
        $before = substr($sidebar, 0, intval($at));
        preg_match_all('/<li class="treeview" data-menu-id="([^"]*)">|<\/li>|<li\b[^>]*>/', $before, $m, PREG_SET_ORDER);
        $stack = [];
        foreach ($m as $tag) {
            if ($tag[0] === '</li>') {
                array_pop($stack);
            } else {
                $stack[] = isset($tag[1]) && $tag[1] !== '' ? $tag[1] : null;
            }
        }
        return array_values(array_reverse(array_filter($stack, 'is_string')));
    }

    // Services\MenuVisibility itself ---------------------------------------------------

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @return string[]
     */
    protected function treeTitles(array $nodes): array
    {
        $titles = [];
        foreach ($nodes as $node) {
            $titles[] = strval($node['title']);
            if (isset($node['children'])) {
                $titles = array_merge($titles, $this->treeTitles($node['children']));
            }
        }
        return array_values(array_filter($titles, function ($title) {
            return str_starts_with($title, 'mvis-');
        }));
    }

    public function testTheTreeIsTheLeftMenu(): void
    {
        foreach ([TestDefine::TESTDATA_USER_LOGINID_ADMIN, TestDefine::TESTDATA_USER_LOGINID_USER1, TestDefine::TESTDATA_USER_LOGINID_USER2] as $loginId) {
            foreach ([true, false] as $studio) {
                $this->setFeatures(['studio' => ['enabled' => $studio, 'role_groups' => null, 'menu' => true]]);
                $user = $this->login($loginId);
                $tree = $this->treeTitles(MenuVisibility::forUser($user)->tree());
                $this->assertSame($this->leftMenu($user), $tree, "user $loginId, studio " . ($studio ? 'on' : 'off'));
                $this->assertSame($tree, $this->treeTitles(app(\Exceedone\Exment\Exment::class)->menu()), 'the sidebar');
            }
        }
    }

    public function testACacheHoldsOnlyTheRows(): void
    {
        /** @var array<string, mixed> $cache */
        $cache = [];
        $loads = 0;
        MenuVisibility::cacheRowsWith(function ($key, $load) use (&$cache, &$loads) {
            $this->assertSame(MenuVisibility::ROWS_CACHE_KEY, $key);
            if (!array_key_exists($key, $cache)) {
                $loads++;
                $cache[$key] = $load();
            }
            return $cache[$key];
        }, function ($key) use (&$cache) {
            unset($cache[$key]);
        });
        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => [$this->roleGroupId], 'menu' => true]]);

        // user1 fills the cache: user2 still does not get the menus of the feature
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertArrayHasKey('mvis-sys-studio', $this->rows());
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertArrayNotHasKey('mvis-sys-studio', $this->rows());
        $this->assertTrue($this->rows(true)['mvis-sys-studio']['feature_hidden'] ?? false);
        $this->assertSame(1, $loads, 'read once');
        foreach ($cache[MenuVisibility::ROWS_CACHE_KEY] as $row) {
            $this->assertArrayNotHasKey('feature_hidden', $row, 'the cache has the rows only');
        }

        // a menu saved: read again
        $menu = Menu::where('menu_name', 'mvis_ext')->firstOrFail();
        $menu->title = 'mvis-ext-renamed';
        $menu->save();
        $this->assertArrayHasKey('mvis-ext-renamed', $this->rows());
        $this->assertSame(2, $loads);
    }

    public function testTheAnswersOfAUserAreHisOwn(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $limited = collect((new Menu())->toTree())->firstWhere('menu_name', 'mvis_limited');
        $this->assertIsArray($limited);

        // in one request, nothing cleared between them
        $user1 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $user2 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertTrue($user1->visible($limited));
        $this->assertFalse($user2->visible($limited));
        $this->assertTrue($user1->visible($limited));
        $this->assertFalse(MenuVisibility::forUser($user2)->isVisible($limited));
    }

    public function testARuleHidesMore(): void
    {
        MenuVisibility::addHideRule(function (array $item, LoginUser $user) {
            return array_get($item, 'menu_name') === 'mvis_limited_ext' && !$user->isAdministrator();
        });
        $this->assertNotContains('mvis-limited', $this->leftMenu($this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)), 'the group with nothing else in it goes too');
        $this->assertContains('mvis-limited-ext', $this->leftMenu($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN)));
    }

    public function testTheTreeOfATemplate(): void
    {
        $this->setFeatures(['studio' => ['enabled' => false, 'role_groups' => null, 'menu' => true]]);
        $admin = $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertSame(['mvis-open', 'mvis-table'], $this->treeTitles(MenuVisibility::forUser($admin)->exportTree([TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL])));
        $all = $this->treeTitles(MenuVisibility::forUser($admin)->exportTree());
        foreach (['mvis-sys-studio', 'mvis-limited', 'mvis-admin-role', 'mvis-empty-map', 'mvis-sys-backup'] as $title) {
            $this->assertContains($title, $all, $title);
        }
        $this->assertNotContains('mvis-gone-table', $all);
    }

    /**
     * The number of the nodes of the left menu (the groups and the menus in them).
     *
     * @param array<int, mixed> $nodes
     */
    protected function countNodes(array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            $count++;
            if (is_array($node) && isset($node['children']) && is_array($node['children'])) {
                $count += $this->countNodes($node['children']);
            }
        }
        return $count;
    }

    /**
     * The left menu is worked out once in a request, for each user (the sidebar, the favorites and
     * the menu of the site design ask for it on every page): each menu is decided at most once,
     * and the left menu asked again is not gone through again.
     */
    public function testTheLeftMenuIsWorkedOutOnceInTheRequest(): void
    {
        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => null, 'menu' => true]]);
        foreach ([TestDefine::TESTDATA_USER_LOGINID_ADMIN, TestDefine::TESTDATA_USER_LOGINID_USER1, TestDefine::TESTDATA_USER_LOGINID_USER2] as $loginId) {
            $user = $this->login($loginId);
            $expected = $this->leftMenu($user);
            System::clearRequestSession();
            CountingMenuVisibility::$calls = 0;
            CountingMenuVisibility::$computed = 0;

            $size = $this->countNodes((new Menu())->toTree());
            System::clearRequestSession();
            $visibility = new CountingMenuVisibility($user);
            $tree = $visibility->tree();
            $calls = CountingMenuVisibility::$calls;
            $computed = CountingMenuVisibility::$computed;
            $this->assertSame($expected, $this->treeTitles($tree), "user $loginId");
            $this->assertGreaterThan(0, $computed);
            $this->assertLessThanOrEqual($size, $computed, "user $loginId: each menu decided at most once ($computed of $size)");

            // asked again in the request (the sidebar, the favorites...): the same, not gone through again
            foreach (range(1, 5) as $i) {
                $this->assertSame($tree, (new CountingMenuVisibility($user))->tree());
                $this->assertSame($tree, app(\Exceedone\Exment\Exment::class)->menu());
            }
            $this->assertSame($calls, CountingMenuVisibility::$calls, "user $loginId: not gone through again");
            $this->assertSame($computed, CountingMenuVisibility::$computed);
            // a menu asked by itself (the nodes of the tree as read again, not hashed beforehand):
            // the same key as in the tree, nothing decided again, and no key left in the tree
            foreach ((new Menu())->toTree() as $node) {
                $visibility->isVisible($node);
            }
            $this->assertSame($computed, CountingMenuVisibility::$computed, "user $loginId: the same answers");
            $this->assertStringNotContainsString('__menu_visibility_signature', strval(json_encode($tree)));
            fwrite(STDERR, sprintf("\n[menu memo] user %s: %d nodes, isVisibleIn %d calls / %d decided for 6 left menus\n", $loginId, $size, CountingMenuVisibility::$calls, CountingMenuVisibility::$computed));
        }
    }

    /**
     * What changes in the request is seen in the left menu: a menu saved, a rule added, demo
     * mode, the features (saved: the request session is cleared), the permissions (after
     * System::clearRequestSession(), as the answers of the users), another user.
     */
    public function testTheLeftMenuSeesAChangeInTheRequest(): void
    {
        $this->setFeatures(['studio' => ['enabled' => true, 'role_groups' => null, 'menu' => true]]);
        $admin = $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $titles = function ($user = null) {
            return $this->treeTitles(MenuVisibility::forUser($user)->tree());
        };
        $this->assertContains('mvis-ext', $titles());
        $this->assertContains('mvis-sys-backup', $titles());

        // a menu saved
        $menu = Menu::where('menu_name', 'mvis_ext')->firstOrFail();
        $menu->title = 'mvis-ext-renamed';
        $menu->save();
        $this->assertContains('mvis-ext-renamed', $titles());
        $this->assertNotContains('mvis-ext', $titles());

        // demo mode
        config(['exment.demo_mode' => true]);
        $this->assertNotContains('mvis-sys-backup', $titles());
        config(['exment.demo_mode' => false]);
        $this->assertContains('mvis-sys-backup', $titles());

        // a rule
        MenuVisibility::addHideRule(function (array $item, LoginUser $user) {
            return array_get($item, 'menu_name') === 'mvis_table';
        });
        $this->assertNotContains('mvis-table', $titles());

        // a feature turned off
        Features::save(['studio' => ['enabled' => false, 'role_groups' => null, 'menu' => true]]);
        $this->assertNotContains('mvis-sys-studio', $titles());

        // another user in the same request: his own
        $user1 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $user2 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertContains('mvis-limited-ext', $titles($user1));
        $this->assertNotContains('mvis-limited-ext', $titles($user2));
        $this->assertContains('mvis-limited-ext', $titles($admin));

        // the permissions: user1 taken out of the role group of the group, then the request session cleared
        RoleGroupUserOrganization::where('role_group_id', $this->roleGroupId)->delete();
        System::clearRequestSession();
        $this->assertNotContains('mvis-limited-ext', $titles($user1));
    }
}

/**
 * MenuVisibility that counts how often a menu is asked (isVisibleIn) and decided (compute).
 */
class CountingMenuVisibility extends MenuVisibility
{
    /** @var int */
    public static $calls = 0;

    /** @var int */
    public static $computed = 0;

    protected function isVisibleIn($item, array $targetTables, bool $tablesOnly): bool
    {
        static::$calls++;
        return parent::isVisibleIn($item, $targetTables, $tablesOnly);
    }

    protected function compute(array $item, array $targetTables, bool $tablesOnly = false): bool
    {
        static::$computed++;
        return parent::compute($item, $targetTables, $tablesOnly);
    }
}
