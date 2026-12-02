<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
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
