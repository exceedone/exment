<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\MenuArranger;
use Exceedone\Exment\Services\MenuVisibility;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\DB;

/**
 * The menu of a new site since 7.4.0 (ISS03082): the settings in the eight groups of the admin
 * screens. A site with the menu before keeps it; "Arrange in the standard order" arranges each
 * site in its own layout; who sees the groups follows the permissions of the pages in them.
 */
class AdminMenuGroupsTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;
    use OldAdminMenuTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    protected function tearDown(): void
    {
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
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

    public function testANewSiteHasTheGroupsOfTheAdminScreens(): void
    {
        $arranger = new MenuArranger();
        $this->assertTrue($arranger->grouped());
        $this->assertSame(MenuArranger::GROUPED_LAYOUT, $arranger->layout());
        // every group has an icon, an order after "Master" and a title in each language
        foreach (MenuArranger::ADMIN_GROUPS as $name => [$icon, $order, $key]) {
            $row = DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', $name)->first();
            $this->assertNotNull($row, $name);
            $this->assertSame($icon, $row->icon, $name);
            $this->assertSame($order, intval($row->order), $name);
            foreach (['en', 'ja', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $locale) {
                $this->assertStringNotContainsString('exment::', strval(trans('exment::exment.' . $key, [], $locale)), "$name $locale");
            }
        }
        // a new site is already in the standard order: nothing of the settings moves
        $settings = array_map(function ($name) {
            return strval(DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', $name)->value('title'));
        }, array_keys(MenuArranger::ADMIN_GROUPS));
        foreach ($arranger->plan() as $change) {
            $this->assertNotContains($change['to'], $settings, $change['title']);
        }
    }

    public function testArrangingANewSiteKeepsTheGroups(): void
    {
        // an administrator moved the trash and the menu editor
        $master = DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'master')->value('id');
        DB::table('admin_menu')->where('menu_type', 'system')->whereIn('menu_name', ['trash', 'menu'])->update(['parent_id' => $master, 'order' => 50]);

        $arranger = new MenuArranger();
        $this->assertNotEmpty($arranger->plan());
        $arranger->arrange();

        $this->assertSame(['backup', 'version_thinning', 'storage_usage', 'mail_queue', 'trash'], $this->children('admin_tools'));
        $this->assertSame(['appearance', 'menu'], $this->children('admin_appearance'));
        // not the three groups of the settings before
        $this->assertNotContains('menu', $this->children('admin_data'));
        $this->assertSame([], (new MenuArranger())->plan());

        $this->assertTrue($arranger->restore());
        $this->assertSame(intval($master), intval(DB::table('admin_menu')->where('menu_type', 'system')->where('menu_name', 'trash')->value('parent_id')));
    }

    public function testASiteWithTheMenuBeforeKeepsItsLayout(): void
    {
        $this->makeOldAdminMenu();
        $arranger = new MenuArranger();
        $this->assertFalse($arranger->grouped());
        $this->assertSame(MenuArranger::LAYOUT, $arranger->layout());
        $this->assertNull(MenuArranger::groupOf('log_alerts'));

        $arranger->arrange();
        foreach (MenuArranger::GROUPS_SINCE_740 as $group) {
            $this->assertFalse(DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', $group)->exists(), $group);
        }
        $this->assertContains('workflow', $this->children('admin_data'));
    }

    public function testAMenuMadeLaterGoesIntoItsGroup(): void
    {
        $this->assertSame('admin_logs', MenuArranger::groupOf('log_alerts'));
        $this->assertSame('admin_data', MenuArranger::groupOf('document_layout'));
        $this->assertNull(MenuArranger::groupOf('no_such_menu'));
        DB::table('admin_menu')->where('menu_type', 'parent_node')->where('menu_name', 'admin_logs')->delete();
        $this->assertNull(MenuArranger::groupOf('log_alerts'), 'the group was removed by an administrator');
    }

    /**
     * @return array<string, string[]> the groups of the admin screens the user sees, with the items
     */
    protected function adminGroupsOf(string $loginId): array
    {
        System::clearRequestSession();
        Features::reset();
        $user = LoginUser::findOrFail($loginId);
        $this->be($user);
        $groups = [];
        foreach (MenuVisibility::forUser($user)->tree() as $node) {
            $name = strval($node['menu_name'] ?? '');
            if (!array_key_exists($name, MenuArranger::ADMIN_GROUPS)) {
                continue;
            }
            $groups[$name] = array_map(function ($child) {
                return strval($child['menu_name'] ?? '');
            }, $node['children'] ?? []);
        }
        return $groups;
    }

    public function testTheGroupsFollowThePermissions(): void
    {
        // the system administrator: every group
        $admin = $this->adminGroupsOf(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertSame(array_keys(MenuArranger::ADMIN_GROUPS), array_keys($admin));

        // a user of the data: none of the settings only the system administrators may open
        $user = $this->adminGroupsOf(TestDefine::TESTDATA_USER_LOGINID_USER2);
        foreach (['admin_user', 'admin_appearance', 'admin_plugins', 'admin', 'admin_logs'] as $group) {
            $this->assertArrayNotHasKey($group, $user, $group);
        }
        foreach (['template', 'cell_style_preset', 'document_layout', 'document_issuer', 'meili_setting'] as $item) {
            $this->assertNotContains($item, $user['admin_data'] ?? [], $item);
        }
        foreach (['backup', 'version_thinning', 'storage_usage', 'mail_queue'] as $item) {
            $this->assertNotContains($item, $user['admin_tools'] ?? [], $item);
        }
    }
}
