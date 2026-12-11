<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Site\AdminBar;
use Exceedone\Exment\Tests\TestDefine;

/**
 * ISS03105 / ISS03083: the bar at the very top of the screens (feature "admin_bar"). Off at first:
 * nothing on the page, no stylesheet or script asked for. On: the links between the layers (the
 * settings only for a user who sees one, the public site only while its feature is on), the menu
 * to add things and "edit this page" for what the user may do.
 */
class AdminBarTest extends FeatureTestBase
{
    /** @var array<string, mixed> the features before the test (put back afterwards) */
    protected $featuresBefore = [];

    /** @var mixed */
    protected $lockedBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lockedBefore = config('exment.features_locked');
        config(['exment.features_locked' => '']);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        $this->featuresBefore = Features::settings();
        // a test before that stopped half way may have left them on: off at the start
        unset($this->featuresBefore[Features::ADMIN_BAR], $this->featuresBefore[Features::PUBLIC_SITE]);
        $this->turn([Features::ADMIN_BAR => false, Features::PUBLIC_SITE => false]);
        AdminBar::reset();
    }

    protected function tearDown(): void
    {
        System::features($this->featuresBefore);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
        AdminBar::reset();
        config(['exment.features_locked' => $this->lockedBefore]);
        parent::tearDown();
    }

    public function testOffNothingIsOnThePage(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->assertFalse(AdminBar::on());
        $this->assertSame('', $this->barOf('data/user'));

        $page = $this->page();
        $this->assertStringNotContainsString('exm-admin-bar', $page);
        $this->assertStringNotContainsString('admin-bar.css', $page);
        $this->assertStringNotContainsString('admin-bar.js', $page);
    }

    public function testOnTheBarIsAtTheTopOfThePage(): void
    {
        $this->turn([Features::ADMIN_BAR => true]);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->assertTrue(AdminBar::on());

        $page = $this->page();
        $this->assertStringContainsString('id="' . AdminBar::ID . '"', $page);
        $this->assertStringContainsString('admin-bar.css', $page);
        $this->assertStringContainsString('admin-bar.js', $page);
        $this->assertMatchesRegularExpression('/<body[^>]*class="[^"]*\b' . AdminBar::CLASS_NAME . '\b/', $page);
        // above the header
        $this->assertLessThan(strpos($page, 'class="main-header"'), strpos($page, 'id="' . AdminBar::ID . '"'));
    }

    public function testTheLinksOfTheLayersForAnAdministrator(): void
    {
        $this->turn([Features::ADMIN_BAR => true]);

        // on a screen of every day: "app" is where you are
        $html = $this->barOf('data/user');
        $this->assertStringContainsString('aria-label="' . e(exmtrans('admin_bar.label')) . '"', $html);
        $this->assertMatchesRegularExpression('/<a href="' . preg_quote(e(admin_url('')), '/') . '" class="exm-ab-layer exm-ab-layer-app"[^>]*aria-current="page"/', $html);
        $this->assertStringContainsString('exm-ab-layer-manage', $html);
        // the public site is off
        $this->assertStringNotContainsString('exm-ab-layer-public', $html);
        // the menu to add things and "edit this page" (the columns of the table)
        $this->assertStringContainsString('href="' . e(admin_url('data/user/create')) . '"', $html);
        $this->assertStringContainsString('href="' . e(admin_url('table/create')) . '"', $html);
        $this->assertStringContainsString('href="' . e(admin_url('column/user')) . '"', $html);

        // on a setting: "manage" is where you are
        $html = $this->barOf('system');
        $this->assertMatchesRegularExpression('/class="exm-ab-layer exm-ab-layer-manage"[^>]*aria-current="page"/', $html);
        $this->assertDoesNotMatchRegularExpression('/class="exm-ab-layer exm-ab-layer-app"[^>]*aria-current/', $html);
        // no table on the screen: nothing to edit
        $this->assertStringNotContainsString('exm-ab-edit', $html);
    }

    public function testThePublicSiteOnlyWhileItsFeatureIsOn(): void
    {
        $this->turn([Features::ADMIN_BAR => true, Features::PUBLIC_SITE => true]);
        $html = $this->barOf('data/user');
        $this->assertStringContainsString('<a href="' . e(url('/')) . '" class="exm-ab-layer exm-ab-layer-public"', $html);
    }

    public function testNoLinkToTheSettingsWithoutThem(): void
    {
        $this->turn([Features::ADMIN_BAR => true]);
        $html = $this->barOf('data/user', TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertStringContainsString('exm-ab-layer-app', $html);
        $this->assertStringNotContainsString('exm-ab-layer-manage', $html);
        $this->assertStringNotContainsString(e(admin_url('table/create')), $html);
        $this->assertStringNotContainsString(e(admin_url('column/user')), $html);
        // the user menu is always there
        $this->assertStringContainsString('exm-ab-user', $html);
        $this->assertStringContainsString(e(admin_url('auth/logout')), $html);
    }

    /**
     * @param array<string, bool> $features
     */
    protected function turn(array $features): void
    {
        $values = [];
        foreach ($features as $key => $on) {
            $values[$key] = ['enabled' => $on, 'role_groups' => null];
        }
        Features::save($values);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /**
     * The bar on a request of the path. The page itself is not asked (see SiteMenuTest).
     */
    protected function barOf(string $path, string $loginId = TestDefine::TESTDATA_USER_LOGINID_ADMIN): string
    {
        System::clearRequestSession();
        System::clearCache();
        $this->be(LoginUser::findOrFail($loginId));
        $this->app->instance('request', \Illuminate\Http\Request::create(admin_url($path)));
        return AdminBar::render();
    }

    /** The dashboard, the whole page (as DarkModeTest). */
    protected function page(): string
    {
        System::clearRequestSession();
        return strval($this->get(admin_url())->getContent());
    }
}
