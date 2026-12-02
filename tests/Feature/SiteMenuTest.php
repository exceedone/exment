<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Site\AreaMap;
use Exceedone\Exment\Services\Site\SiteMenu;
use Exceedone\Exment\Tests\TestDefine;

/**
 * ISS03011 stage 1 (2): with the feature "site_theme", the left menu is split into the menu of
 * the settings and the menu of the screens of every day. Off (at first), it is one as before.
 */
class SiteMenuTest extends FeatureTestBase
{
    /** @var array<string, mixed> the features before the test (put back afterwards) */
    protected $featuresBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->featuresBefore = Features::settings();
    }

    protected function tearDown(): void
    {
        System::features($this->featuresBefore);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    public function testOffTheMenuIsOneAsBefore(): void
    {
        $this->useFeature(false);
        $this->assertFalse(SiteMenu::enabled());

        $html = $this->sidebarOf('system');
        $this->assertStringContainsString($this->href('table'), $html);
        $this->assertStringContainsString($this->href('data/user'), $html);
        $this->assertStringNotContainsString('exment-site-area-switch', $html);
    }

    public function testOnTheSettingsShowTheMenuOfTheSettings(): void
    {
        $this->useFeature(true);

        $html = $this->sidebarOf('system');
        $this->assertStringContainsString($this->href('table'), $html);
        $this->assertStringNotContainsString($this->href('data/user'), $html);
        // back to the site
        $this->assertStringContainsString('exment-site-area-switch', $html);
        $this->assertStringContainsString(strval(exmtrans('feature.features.site_theme_to_site')), $html);
    }

    public function testOnTheSiteShowsTheMenuOfEveryDay(): void
    {
        $this->useFeature(true);

        $html = $this->sidebarOf('data/user');
        $this->assertStringContainsString($this->href('data/user'), $html);
        $menu = substr($html, 0, intval(strpos($html, 'exment-site-area-switch')));
        $this->assertStringNotContainsString($this->href('table'), $menu);
        $this->assertStringNotContainsString($this->href('auth/menu'), $menu);
        // to the admin screens (the administrator sees settings)
        $this->assertStringContainsString(strval(exmtrans('feature.features.site_theme_to_admin')), $html);
    }

    public function testAUserWithoutSettingsGetsNoLinkToTheAdminScreens(): void
    {
        $this->useFeature(true);

        $html = $this->sidebarOf('data/user', TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertStringNotContainsString(strval(exmtrans('feature.features.site_theme_to_admin')), $html);
    }

    public function testTheAreaOfAnItem(): void
    {
        $this->assertSame(AreaMap::ADMIN, SiteMenu::areaOfItem(['uri' => 'table']));
        $this->assertSame(AreaMap::SITE, SiteMenu::areaOfItem(['uri' => 'data/customer']));
        // a link to another site, a page of a plugin, an address in no area: the site
        $this->assertSame(AreaMap::SITE, SiteMenu::areaOfItem(['uri' => 'https://example.com/table']));
        $this->assertSame(AreaMap::SITE, SiteMenu::areaOfItem(['uri' => 'plugins/sample']));
        $this->assertSame(AreaMap::SITE, SiteMenu::areaOfItem(['uri' => 'somewhere-else']));
        // under "auth" (the login): the menu and the operation log are settings, the own settings are of the site
        $this->assertSame(AreaMap::ADMIN, SiteMenu::areaOfItem(['uri' => 'auth/menu']));
        $this->assertSame(AreaMap::ADMIN, SiteMenu::areaOfItem(['uri' => 'auth/logs']));
        $this->assertSame(AreaMap::SITE, SiteMenu::areaOfItem(['uri' => 'auth/setting']));
        $this->assertSame(AreaMap::NONE, AreaMap::areaOfPath('auth/login'));

        // a folder stays while one of its items is there
        $tree = [
            ['title' => 'folder', 'children' => [['uri' => 'table'], ['uri' => 'data/a']]],
            ['title' => 'only settings', 'children' => [['uri' => 'system']]],
        ];
        $site = SiteMenu::filter($tree, AreaMap::SITE);
        $this->assertCount(1, $site);
        $this->assertSame([['uri' => 'data/a']], $site[0]['children']);
        $this->assertCount(2, SiteMenu::filter($tree, AreaMap::ADMIN));
    }

    public function testAnItemOfTheSettingsPutInAFolderOfEveryDayStaysThere(): void
    {
        \DB::beginTransaction();
        try {
            // a folder of every day (a table's data in it), and an item of the settings put in it
            $folder = Menu::create(['parent_id' => 0, 'order' => 900, 'title' => 'work', 'icon' => 'fa-folder', 'uri' => '', 'menu_type' => MenuType::PARENT_NODE, 'menu_name' => 'work_folder']);
            $table = \Exceedone\Exment\Model\CustomTable::getEloquent('user');
            Menu::create(['parent_id' => $folder->id, 'order' => 1, 'title' => 'users', 'icon' => 'fa-user', 'uri' => '', 'menu_type' => MenuType::TABLE, 'menu_name' => 'user_in_work', 'menu_target' => $table->id]);
            $setting = Menu::create(['parent_id' => $folder->id, 'order' => 2, 'title' => 'tables', 'icon' => 'fa-table', 'uri' => '', 'menu_type' => MenuType::SYSTEM, 'menu_name' => 'custom_table']);
            $this->assertSame(AreaMap::SITE, $setting->fresh()->site_area, 'kept in the folder of every day');
            $this->assertSame(AreaMap::SITE, SiteMenu::areaOfItem($setting->fresh()->toArray()));

            // moved out to the top: its address decides again
            $setting->parent_id = 0;
            $setting->save();
            $this->assertNull($setting->fresh()->site_area);

            // a folder of settings only: no mark
            $settingsFolder = Menu::create(['parent_id' => 0, 'order' => 901, 'title' => 'settings', 'icon' => 'fa-folder', 'uri' => '', 'menu_type' => MenuType::PARENT_NODE, 'menu_name' => 'settings_folder']);
            Menu::create(['parent_id' => $settingsFolder->id, 'order' => 1, 'title' => 'system', 'icon' => 'fa-cogs', 'uri' => '', 'menu_type' => MenuType::SYSTEM, 'menu_name' => 'system']);
            $setting->parent_id = $settingsFolder->id;
            $setting->save();
            $this->assertNull($setting->fresh()->site_area);
        } finally {
            \DB::rollBack();
        }
    }

    public function testTheItemsPutBeforeAreMarkedByTheMigration(): void
    {
        \DB::beginTransaction();
        try {
            $folder = Menu::create(['parent_id' => 0, 'order' => 900, 'title' => 'work', 'icon' => 'fa-folder', 'uri' => '', 'menu_type' => MenuType::PARENT_NODE, 'menu_name' => 'work_folder2']);
            $table = \Exceedone\Exment\Model\CustomTable::getEloquent('user');
            Menu::create(['parent_id' => $folder->id, 'order' => 1, 'title' => 'users', 'icon' => 'fa-user', 'uri' => '', 'menu_type' => MenuType::TABLE, 'menu_name' => 'user_in_work2', 'menu_target' => $table->id]);
            $setting = Menu::create(['parent_id' => $folder->id, 'order' => 2, 'title' => 'plugins', 'icon' => 'fa-plug', 'uri' => '', 'menu_type' => MenuType::SYSTEM, 'menu_name' => 'plugin']);
            // as before the column: no mark yet
            \DB::table($setting->getTable())->where('id', $setting->id)->update(['site_area' => null]);

            $this->assertGreaterThanOrEqual(1, SiteMenu::markHandPlaced());
            $this->assertSame(AreaMap::SITE, $setting->fresh()->site_area);
            // the menus of the settings at their places are not marked
            $exmentFolders = \DB::table($setting->getTable())->whereIn('menu_name', SiteMenu::EXMENT_FOLDERS)->pluck('id')->all();
            $this->assertSame(0, \DB::table($setting->getTable())->whereIn('parent_id', $exmentFolders)->whereNotNull('site_area')->count());
        } finally {
            \DB::rollBack();
        }
    }

    protected function useFeature(bool $enabled): void
    {
        $settings = Features::settings();
        $settings[Features::SITE_THEME] = ['enabled' => $enabled, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
    }

    /**
     * The left menu (its items and the link between the two menus) on a request of the path. The
     * page itself is not asked: a whole admin page ends the request (exit) in a test.
     */
    protected function sidebarOf(string $path, string $loginId = TestDefine::TESTDATA_USER_LOGINID_ADMIN): string
    {
        System::clearRequestSession();
        System::clearCache();
        $this->be(LoginUser::findOrFail($loginId));
        $this->app->instance('request', \Illuminate\Http\Request::create(admin_url($path)));
        $html = strval(\Exment::sidebarMenuHtml());
        if (SiteMenu::enabled() && !is_null($link = SiteMenu::switchLink())) {
            $html .= '<li class="exment-site-area-switch"><a href="' . e($link['url']) . '">' . e($link['title']) . '</a></li>';
        }
        return $html;
    }

    protected function href(string $path): string
    {
        return 'href="' . admin_url($path) . '"';
    }
}
