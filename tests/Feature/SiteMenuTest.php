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
        // the settings as they are in the database, not as a test before left them in the cache
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        $this->featuresBefore = Features::settings();
        // a test before that stopped half way may have left the feature on: off at the start
        unset($this->featuresBefore[Features::SITE_THEME]);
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
        // Exment's own items of the settings (the tables, the menu) are not in the menu of the site.
        // Looked up by their rows: a folder a person made that holds a screen of every day stays
        // whole on the site with its links (SiteMenu::keepPlaces()), and a test before may have
        // left such a folder with a link to the tables (IMenuTest).
        $ids = $this->exmentSettingItemIds(['custom_table', 'menu']);
        $this->assertNotEmpty($ids);
        foreach ($ids as $id) {
            $this->assertStringNotContainsString('data-menu-id="' . $id . '"', $menu, "the item $id of the settings");
        }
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

        // a folder stays while one of its items is there (a folder Exment made: by the addresses)
        $tree = [
            ['title' => 'folder', 'menu_name' => 'admin_data', 'children' => [['uri' => 'table'], ['uri' => 'data/a']]],
            ['title' => 'only settings', 'children' => [['uri' => 'system']]],
        ];
        $site = SiteMenu::filter($tree, AreaMap::SITE);
        $this->assertCount(1, $site);
        $this->assertSame([['uri' => 'data/a']], $site[0]['children']);
        $this->assertCount(2, SiteMenu::filter($tree, AreaMap::ADMIN));
    }

    public function testAnItemOfTheSettingsPutInAFolderOfEveryDayStaysThere(): void
    {
        $tree = [
            // a folder a person made: a table's data and an item of the settings
            ['title' => 'work', 'menu_name' => 'work', 'children' => [['uri' => 'data/a'], ['uri' => 'table']]],
            // a folder of settings only
            ['title' => 'mine', 'menu_name' => 'mine', 'children' => [['uri' => 'system']]],
            // a folder Exment made holds settings and tables together: by their addresses
            ['title' => 'admin data', 'menu_name' => 'admin_data', 'children' => [['uri' => 'data/mail_template'], ['uri' => 'workflow']]],
        ];
        $site = SiteMenu::filter($tree, AreaMap::SITE);
        $this->assertSame(['work', 'admin data'], array_column($site, 'title'));
        $this->assertSame(['data/a', 'table'], array_column($site[0]['children'], 'uri'), 'the setting stays with the folder of every day');
        $this->assertSame(['data/mail_template'], array_column($site[1]['children'], 'uri'));

        $admin = SiteMenu::filter($tree, AreaMap::ADMIN);
        $this->assertSame(['mine', 'admin data'], array_column($admin, 'title'));
        $this->assertSame(['workflow'], array_column($admin[1]['children'], 'uri'));

        // moved out of the folder: by its address again
        $moved = [
            ['title' => 'work', 'menu_name' => 'work', 'children' => [['uri' => 'data/a']]],
            ['uri' => 'table'],
        ];
        $this->assertSame(['table'], array_column(SiteMenu::filter($moved, AreaMap::ADMIN), 'uri'));
    }

    public function testTheMenuOfTheSiteKeepsAPlaceGivenOnTheScreen(): void
    {
        $this->useFeature(true);
        \DB::beginTransaction();
        try {
            $folder = Menu::create(['parent_id' => 0, 'order' => 900, 'title' => 'work', 'icon' => 'fa-folder', 'uri' => '', 'menu_type' => MenuType::PARENT_NODE, 'menu_name' => 'work_folder']);
            $table = \Exceedone\Exment\Model\CustomTable::getEloquent('user');
            Menu::create(['parent_id' => $folder->id, 'order' => 1, 'title' => 'users', 'icon' => 'fa-user', 'uri' => '', 'menu_type' => MenuType::TABLE, 'menu_name' => 'user_in_work', 'menu_target' => $table->id]);
            Menu::create(['parent_id' => $folder->id, 'order' => 2, 'title' => 'tables', 'icon' => 'fa-table', 'uri' => '', 'menu_type' => MenuType::SYSTEM, 'menu_name' => 'custom_table']);
            \Exceedone\Exment\Services\MenuVisibility::forgetRows();

            $html = $this->sidebarOf('data/user');
            $menu = substr($html, 0, intval(strpos($html, 'exment-site-area-switch')));
            $this->assertStringContainsString($this->href('table'), $menu, 'the setting put in the folder of every day is in the menu of every day');
        } finally {
            \DB::rollBack();
            \Exceedone\Exment\Services\MenuVisibility::forgetRows();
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

    /**
     * The ids of the system items of these targets that are Exment's own: at the top of the menu
     * or in a folder of Exment (not in a folder a person made).
     *
     * @param array<int, string> $targets
     * @return array<int, int>
     */
    protected function exmentSettingItemIds(array $targets): array
    {
        $folders = Menu::query()->where(function ($query) {
            $query->whereIn('menu_name', SiteMenu::EXMENT_FOLDERS);
        })->pluck('id')->map(fn ($id) => intval($id))->all();
        $folders[] = 0;
        return Menu::query()->where('menu_type', MenuType::SYSTEM)->whereIn('menu_target', $targets)
            ->whereIn('parent_id', $folders)->pluck('id')->map(fn ($id) => intval($id))->all();
    }

    protected function href(string $path): string
    {
        return 'href="' . admin_url($path) . '"';
    }
}
