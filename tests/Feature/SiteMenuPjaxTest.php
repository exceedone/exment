<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\MenuFavorites;
use Exceedone\Exment\Services\Site\SiteMenu;
use Exceedone\Exment\Tests\TestDefine;

/**
 * ISS03011: with the feature "site_theme" the left menu is split into the settings and the site.
 * pjax swaps only the content, not the menu: "Back to the site" on the settings kept the menu of
 * the settings on the dashboard until F5 (with the favorites of the menu on too). Each page tells
 * the area of its menu (X-PJAX-Version, the sidebar's data-exm-area) so pjax loads the whole page
 * when the area changes, and the link between the two menus is not followed by pjax.
 */
class SiteMenuPjaxTest extends FeatureTestBase
{
    /** @var array<string, mixed> the features before the test (put back afterwards) */
    protected $featuresBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        // the views of the package (a site gets them published on its update: exment:update)
        \Illuminate\Support\Facades\View::prependNamespace('admin', exment_package_path('resources/views/vendor/admin'));
        config(['exment.features_locked' => '']);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        $this->featuresBefore = Features::settings();
        unset($this->featuresBefore[Features::SITE_THEME], $this->featuresBefore[MenuFavorites::FEATURE]);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        System::features($this->featuresBefore);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function useFeatures(bool $siteTheme, bool $favorites = false): void
    {
        $settings = Features::settings();
        $settings[Features::SITE_THEME] = ['enabled' => $siteTheme, 'role_groups' => null, 'menu' => true];
        $settings[MenuFavorites::FEATURE] = ['enabled' => $favorites, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
    }

    /** @return array<string, string> */
    protected function pjax(): array
    {
        return ['X-PJAX' => 'true', 'X-PJAX-Container' => '#pjax-container'];
    }

    public function testOffNothingChanges(): void
    {
        $this->useFeatures(false);
        $this->assertNull(SiteMenu::pjaxVersion());

        $response = $this->get(admin_url(''))->assertOk();
        $response->assertHeaderMissing(SiteMenu::PJAX_VERSION_HEADER);
        $page = strval($response->getContent());
        $this->assertStringContainsString('id="exm-sidebar-menu"', $page);
        $this->assertStringNotContainsString('data-exm-area=', $page);
        $this->assertStringNotContainsString('exment-site-area-switch', $page);
    }

    public function testThePagesOfTheSiteAndOfTheSettingsTellTheirArea(): void
    {
        $this->useFeatures(true);

        // the dashboard: the menu of the site, the link to the settings loads the whole page
        $response = $this->get(admin_url(''))->assertOk()->assertHeader(SiteMenu::PJAX_VERSION_HEADER, 'exment-site');
        $page = strval($response->getContent());
        $this->assertStringContainsString('id="exm-sidebar-menu" data-exm-area="site"', $page);
        $this->assertSwitchLinkWithoutPjax($page, strval(exmtrans('feature.features.site_theme_to_admin')));
        $this->assertStringContainsString('vendor/exment/js/site-menu.js', $page);

        // a page of the settings: the menu of the settings, "Back to the site" loads the whole page
        System::clearRequestSession();
        $response = $this->get(admin_url('system'))->assertOk()->assertHeader(SiteMenu::PJAX_VERSION_HEADER, 'exment-admin');
        $page = strval($response->getContent());
        $this->assertStringContainsString('id="exm-sidebar-menu" data-exm-area="admin"', $page);
        $this->assertSwitchLinkWithoutPjax($page, strval(exmtrans('feature.features.site_theme_to_site')));
    }

    public function testAPageLoadedByPjaxTellsItsAreaToo(): void
    {
        $this->useFeatures(true);

        // the dashboard opened by pjax from a page of the settings: another version, pjax loads the whole page
        $this->withHeaders($this->pjax())->get(admin_url(''))->assertOk()
            ->assertHeader(SiteMenu::PJAX_VERSION_HEADER, 'exment-site');
        System::clearRequestSession();
        $this->withHeaders($this->pjax())->get(admin_url('system'))->assertOk()
            ->assertHeader(SiteMenu::PJAX_VERSION_HEADER, 'exment-admin');
    }

    public function testWithTheFavoritesTheMenuOfTheSiteStaysWhole(): void
    {
        $this->useFeatures(true, true);
        $this->assertTrue(MenuFavorites::on());

        $page = strval($this->get(admin_url(''))->assertOk()->assertHeader(SiteMenu::PJAX_VERSION_HEADER, 'exment-site')->getContent());
        $this->assertStringContainsString('id="exm-menu-favorites"', $page);
        $this->assertStringContainsString('id="exm-menu-search"', $page);
        // the favorites above the menu, the menu of the site under them as without the favorites
        $favorites = intval(strpos($page, 'id="exm-menu-favorites"'));
        $menu = intval(strpos($page, 'id="exm-sidebar-menu"'));
        $this->assertGreaterThan($favorites, $menu);
        $this->assertStringContainsString('data-exm-area="site"', $page);
        $this->assertStringContainsString('href="' . admin_url('data/user') . '"', substr($page, $menu));
        $this->assertSwitchLinkWithoutPjax($page, strval(exmtrans('feature.features.site_theme_to_admin')));
    }

    public function testWithoutTheSplitTheFavoritesKeepTheWholeMenu(): void
    {
        $this->useFeatures(false, true);

        $page = strval($this->get(admin_url(''))->assertOk()->getContent());
        $menu = intval(strpos($page, 'id="exm-sidebar-menu"'));
        $this->assertGreaterThan(0, $menu);
        $rest = substr($page, $menu);
        // the data of every day and the settings, in one menu
        $this->assertStringContainsString('href="' . admin_url('data/user') . '"', $rest);
        $this->assertStringContainsString('href="' . admin_url('table') . '"', $rest);
    }

    public function testTheFoldersOfTheSettingsOnTheSiteLinkToTheRestInTheAdminScreens(): void
    {
        $tree = [
            // its first setting is where "Admin screens" at the end of the menu goes: no link of its own
            ['id' => 10, 'title' => 'users', 'menu_name' => 'admin_user', 'children' => [
                ['id' => 11, 'title' => 'logins', 'uri' => 'loginuser'],
                ['id' => 12, 'title' => 'people', 'uri' => 'data/user'],
            ]],
            ['id' => 1, 'title' => 'data', 'menu_name' => 'admin_data', 'children' => [
                ['id' => 2, 'title' => 'mail', 'uri' => 'data/mail_template'],
                ['id' => 3, 'title' => 'tables', 'uri' => 'table'],
            ]],
            ['id' => 4, 'title' => 'system', 'menu_name' => 'admin', 'children' => [
                ['id' => 5, 'title' => 'trash', 'uri' => 'trash'],
            ]],
            ['id' => 6, 'title' => 'work', 'menu_name' => 'work', 'children' => [
                ['id' => 7, 'title' => 'customers', 'uri' => 'data/customer'],
            ]],
        ];
        $site = SiteMenu::withLinksToTheSettings(SiteMenu::filter($tree, \Exceedone\Exment\Services\Site\AreaMap::SITE), $tree);
        $this->assertSame(['users', 'data', 'system', 'work'], array_column($site, 'title'));
        // the same page as "Admin screens" (SiteMenu::switchLink()): not twice
        $this->assertCount(1, $site[0]['children']);
        array_shift($site);
        // the folder with settings in the admin screens: the link to its first one, last, not a favorite
        $more = $site[0]['children'][1];
        $this->assertSame('table', $more['uri']);
        $this->assertSame('', $more['id']);
        $this->assertTrue($more['nopjax']);
        $this->assertSame(strval(exmtrans('feature.features.site_theme_more_settings')), $more['title']);
        // nothing more of it in the admin screens, a folder a person made: no link
        $this->assertCount(1, $site[1]['children']);
        $this->assertCount(1, $site[2]['children']);
    }

    public function testAFolderWithOneItemIsDrawnAsThatItem(): void
    {
        $tree = [
            ['id' => 1, 'title' => 'automation', 'menu_name' => 'admin_automation', 'icon' => 'fa-random', 'children' => [
                ['id' => 2, 'title' => 'workflow', 'uri' => 'workflow', 'icon' => 'fa-share-alt'],
            ]],
            ['id' => 3, 'title' => 'logs', 'menu_name' => 'admin_logs', 'children' => [
                ['id' => 4, 'title' => 'log', 'uri' => 'log_management'],
                ['id' => 5, 'title' => 'operation', 'uri' => 'auth/logs'],
            ]],
            // a folder a person made: the same (MenuVisibility::withoutGroupsOfOne)
            ['id' => 6, 'title' => 'work', 'menu_name' => 'work', 'children' => [
                ['id' => 7, 'title' => 'customers', 'uri' => 'data/customer'],
            ]],
            // a folder with a folder of one in it: the item
            ['id' => 8, 'title' => 'tools', 'menu_name' => 'admin_tools', 'children' => [
                ['id' => 9, 'title' => 'inner', 'menu_name' => 'inner', 'children' => [['id' => 10, 'title' => 'backup', 'uri' => 'backup']]],
            ]],
            // only the link "More settings in the admin screens": the folder stays
            ['id' => 11, 'title' => 'site settings', 'menu_name' => 'admin_users', 'children' => [
                ['id' => '', 'title' => 'more', 'uri' => 'table', 'site_more_settings' => true],
            ]],
        ];
        $drawn = \Exceedone\Exment\Services\MenuVisibility::withoutGroupsOfOne($tree);
        $this->assertSame(['workflow', 'logs', 'customers', 'backup', 'site settings'], array_column($drawn, 'title'));
        $this->assertSame(2, $drawn[0]['id']);
        $this->assertSame('workflow', $drawn[0]['uri']);
        $this->assertArrayNotHasKey('children', $drawn[0]);
        $this->assertCount(2, $drawn[1]['children']);
        $this->assertSame('data/customer', $drawn[2]['uri']);
        $this->assertSame(10, $drawn[3]['id']);
        $this->assertCount(1, $drawn[4]['children']);
    }

    public function testAnAdministratorGetsTheWayIntoTheAdminScreensOnTheSite(): void
    {
        $this->useFeatures(true);

        $page = strval($this->get(admin_url(''))->assertOk()->getContent());
        $menu = substr($page, intval(strpos($page, 'id="exm-sidebar-menu"')));
        // "Admin screens" at the end of the menu, the whole page
        $this->assertSwitchLinkWithoutPjax($page, strval(exmtrans('feature.features.site_theme_to_admin')));
        // "More settings in the admin screens" in the folders of the settings of the site, the whole page
        $folders = \Exceedone\Exment\Model\Menu::query()->where('menu_type', 'parent_node')->whereIn('menu_name', SiteMenu::SETTINGS_FOLDERS)->pluck('id')->all();
        $this->assertNotEmpty($folders);
        // (a folder whose first setting is where "Admin screens" goes has no link of its own)
        if (strpos($menu, 'exment-site-more-settings') !== false) {
            $this->assertSame(1, preg_match('/<li data-menu-id="" class="exment-site-more-settings">\s*<a ([^>]*)>.*?<span>([^<]*)<\/span>/s', $menu, $m));
            $this->assertStringContainsString('data-nopjax', strval($m[1] ?? ''));
            $this->assertSame(strval(exmtrans('feature.features.site_theme_more_settings')), html_entity_decode(strval($m[2] ?? ''), ENT_QUOTES));
        }

        // in the admin screens: Feature management in the menu, no link "more settings"
        System::clearRequestSession();
        $page = strval($this->get(admin_url('system'))->assertOk()->getContent());
        $this->assertStringNotContainsString('exment-site-more-settings', $page);
        if (\Exceedone\Exment\Model\Menu::query()->where('menu_type', 'system')->where('menu_name', 'feature')->exists()) {
            $this->assertStringContainsString('href="' . admin_url('feature') . '"', $page);
        }
    }

    public function testAUserWithoutSettingsGetsNoWayIntoTheAdminScreens(): void
    {
        $this->useFeatures(true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));

        $page = strval($this->get(admin_url(''))->assertOk()->getContent());
        $this->assertStringNotContainsString('exment-site-more-settings', $page);
        $this->assertStringNotContainsString('exment-site-area-switch', $page);
        $this->assertStringNotContainsString(strval(exmtrans('feature.features.site_theme_to_admin')), $page);
    }

    public function testTheNameOfTheFeatureSaysWhatItDoes(): void
    {
        $locale = app()->getLocale();
        try {
            app()->setLocale('ja');
            $this->assertSame('メニューを業務と管理に分ける', Features::label(Features::SITE_THEME));
            $this->assertStringContainsString('「' . exmtrans('feature.features.site_theme_to_admin') . '」', strval(Features::description(Features::SITE_THEME)));
            app()->setLocale('en');
            $this->assertSame('Split the menu into work and admin', Features::label(Features::SITE_THEME));
        } finally {
            app()->setLocale($locale);
        }
        // shown on Feature management
        // (in the language the request used)
        $page = strval($this->get(admin_url('feature'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent());
        $this->assertStringContainsString(e(Features::label(Features::SITE_THEME)), $page);
    }

    protected function assertSwitchLinkWithoutPjax(string $page, string $title): void
    {
        $this->assertSame(1, preg_match('/<li class="exment-site-area-switch">\s*(?:\{\{--.*?--\}\}\s*)?<a ([^>]*)>.*?<span>([^<]*)<\/span>/s', $page, $m), 'the link between the two menus');
        $this->assertStringContainsString('data-nopjax', strval($m[1] ?? ''));
        $this->assertSame($title, html_entity_decode(strval($m[2] ?? ''), ENT_QUOTES));
    }
}
