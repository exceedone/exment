<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\PluginDistribution\AdminNotices;
use Exceedone\Exment\Services\Site\RoutePrefixes;
use Exceedone\Exment\Tests\TestDefine;

/**
 * ISS03105: the prefixes of the three layers (public, app, manage), the words they may not
 * use and their checks. Only the values are decided: no URL of a site changes.
 */
class RoutePrefixesTest extends FeatureTestBase
{
    /** @var array<string, mixed> */
    protected array $configBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->configBefore = [
            'admin.route.prefix' => config('admin.route.prefix'),
            'exment.public_route_prefix' => config('exment.public_route_prefix'),
            'exment.manage_route_prefix' => config('exment.manage_route_prefix'),
        ];
    }

    protected function tearDown(): void
    {
        config($this->configBefore);
        Features::reset();
        parent::tearDown();
    }

    /**
     * @param string|null $public
     * @param string|null $app
     * @param string|null $manage
     */
    protected function prefixes($public, $app, $manage): void
    {
        config([
            'exment.public_route_prefix' => $public,
            'admin.route.prefix' => $app,
            'exment.manage_route_prefix' => $manage,
        ]);
    }

    public function testTheManagePrefixIsComputedWhenItIsNotSet(): void
    {
        // a site of today with "/admin": the settings would be under it
        $this->prefixes(null, 'admin', null);
        $this->assertSame(['public' => '', 'app' => 'admin', 'manage' => 'admin/manage'], RoutePrefixes::all());

        // a site without a prefix (a new install from 7.2.1)
        $this->prefixes(null, '', null);
        $this->assertSame(['public' => '', 'app' => '', 'manage' => 'manage'], RoutePrefixes::all());

        // another word
        $this->prefixes('', 'exment', '');
        $this->assertSame('exment/manage', RoutePrefixes::managePrefix());

        // slashes typed around are taken off
        $this->prefixes('/p/', '/app/', ' /admin/ ');
        $this->assertSame(['public' => 'p', 'app' => 'app', 'manage' => 'admin'], RoutePrefixes::all());
    }

    public function testTheNewSiteAsDecided(): void
    {
        // public: none, app: app, manage: admin
        $this->prefixes('', 'app', 'admin');
        $this->assertSame(['public' => '', 'app' => 'app', 'manage' => 'admin'], RoutePrefixes::all());
        $this->assertSame([], RoutePrefixes::validate(RoutePrefixes::all()));
    }

    public function testTheSitesOfTodayAreRight(): void
    {
        $this->assertSame([], RoutePrefixes::validate(['public' => '', 'app' => 'admin', 'manage' => null]));
        $this->assertSame([], RoutePrefixes::validate(['public' => '', 'app' => '', 'manage' => null]));
        $this->assertSame([], RoutePrefixes::validate(['public' => '', 'app' => 'admin', 'manage' => 'admin/manage']));
        $this->assertSame([], RoutePrefixes::validate(['public' => '', 'app' => '', 'manage' => 'manage']));
        // the app prefix keeps the rule it had (capital letters too)
        $this->assertSame([], RoutePrefixes::validate(['public' => '', 'app' => 'Exment', 'manage' => null]));
        // this test site
        $this->assertSame([], RoutePrefixes::validate([
            'public' => config('exment.public_route_prefix'),
            'app' => config('admin.route.prefix'),
            'manage' => config('exment.manage_route_prefix'),
        ]));
    }

    public function testTheForm(): void
    {
        $this->assertSame('', RoutePrefixes::normalize(null));
        $this->assertSame('admin', RoutePrefixes::normalize('/admin/'));
        $this->assertSame('admin/manage', RoutePrefixes::normalize('admin/manage', 2));
        $this->assertNull(RoutePrefixes::normalize('admin/manage'));
        $this->assertNull(RoutePrefixes::normalize('a/b/c', 2));
        $this->assertNull(RoutePrefixes::normalize('a//b', 2));
        $this->assertNull(RoutePrefixes::normalize('../admin', 2));
        $this->assertNull(RoutePrefixes::normalize('管理'));

        $this->assertSame(['public' => 'format'], RoutePrefixes::validate(['public' => 'a/b', 'app' => 'app', 'manage' => 'admin']));
        $this->assertSame(['public' => 'format'], RoutePrefixes::validate(['public' => 'P', 'app' => 'app', 'manage' => 'admin']));
        $this->assertSame(['app' => 'format'], RoutePrefixes::validate(['public' => '', 'app' => 'a b', 'manage' => 'admin']));
        $this->assertSame(['manage' => 'format'], RoutePrefixes::validate(['public' => '', 'app' => 'app', 'manage' => 'a/b/c']));
        $this->assertSame(['manage' => 'format'], RoutePrefixes::validate(['public' => '', 'app' => 'app', 'manage' => 'Admin']));
    }

    public function testTheReservedWords(): void
    {
        foreach (['api', 'oauth', 'webapi', 'publicform', 'share', 'install', 'theme-assets', '_ignition'] as $word) {
            $this->assertSame(['public' => 'reserved'], RoutePrefixes::validate(['public' => $word, 'app' => 'app', 'manage' => 'admin']), $word);
            $this->assertSame(['app' => 'reserved'], RoutePrefixes::validate(['public' => '', 'app' => $word, 'manage' => 'admin']), $word);
            $this->assertSame(['manage' => 'reserved'], RoutePrefixes::validate(['public' => '', 'app' => 'app', 'manage' => $word]), $word);
        }
        $this->assertSame(['app' => 'reserved'], RoutePrefixes::validate(['public' => '', 'app' => 'API', 'manage' => 'admin']));
    }

    public function testNoTwoPrefixesAreTheSameButPublicAndApp(): void
    {
        // public and app may be the same (the top page tells them apart)
        $this->assertSame([], RoutePrefixes::validate(['public' => '', 'app' => '', 'manage' => 'admin']));
        $this->assertSame([], RoutePrefixes::validate(['public' => 'site', 'app' => 'site', 'manage' => 'admin']));
        // the settings never
        $this->assertSame(['manage' => 'same'], RoutePrefixes::validate(['public' => '', 'app' => 'app', 'manage' => 'app']));
        $this->assertSame(['manage' => 'same'], RoutePrefixes::validate(['public' => 'p', 'app' => 'app', 'manage' => 'p']));
    }

    public function testTwoSegmentsOfTheSettingsAreInsideTheAppPrefix(): void
    {
        $this->assertSame([], RoutePrefixes::validate(['public' => '', 'app' => 'admin', 'manage' => 'admin/manage']));
        $this->assertSame([], RoutePrefixes::validate(['public' => '', 'app' => 'app', 'manage' => 'app/settings']));
        $this->assertSame(['manage' => 'nested'], RoutePrefixes::validate(['public' => '', 'app' => 'app', 'manage' => 'admin/manage']));
        $this->assertSame(['manage' => 'nested'], RoutePrefixes::validate(['public' => '', 'app' => '', 'manage' => 'admin/manage']));
        // its second segment is not one the app uses
        $this->assertSame(['manage' => 'used'], RoutePrefixes::validate(['public' => '', 'app' => 'admin', 'manage' => 'admin/data']));
        $this->assertSame(['manage' => 'used'], RoutePrefixes::validate(['public' => '', 'app' => 'admin', 'manage' => 'admin/table']));
    }

    public function testWithoutTheAppPrefixTheOthersDoNotTakeItsWords(): void
    {
        $this->assertSame(['manage' => 'used'], RoutePrefixes::validate(['public' => '', 'app' => '', 'manage' => 'system']));
        $this->assertSame(['public' => 'used'], RoutePrefixes::validate(['public' => 'data', 'app' => '', 'manage' => 'manage']));
        // "app" is the mobile app of Studio under the app prefix
        $this->assertSame(['public' => 'used'], RoutePrefixes::validate(['public' => 'app', 'app' => '', 'manage' => 'manage']));
        // with an app prefix, its words are free outside it
        $this->assertSame([], RoutePrefixes::validate(['public' => 'data', 'app' => 'app', 'manage' => 'system']));
    }

    public function testTheWordsOfThePublicPagesComeFromTheRoutes(): void
    {
        $segments = RoutePrefixes::routeSegments();
        $this->assertNotEmpty($segments);
        foreach ($segments as $segment) {
            $this->assertFalse(str_starts_with($segment, '{'), $segment);
        }
        $words = RoutePrefixes::reservedWords();
        foreach (RoutePrefixes::RESERVED as $word) {
            $this->assertContains($word, $words);
        }
        foreach (['data', 'table', 'system', 'auth', 'dashboard', 'plugins'] as $word) {
            $this->assertContains($word, $words);
            $this->assertTrue(RoutePrefixes::isReserved($word), $word);
        }
        $app = RoutePrefixes::appPrefix();
        if ($app !== '') {
            $this->assertContains('data', RoutePrefixes::routeSegments($app));
            $this->assertContains(strtolower($app), $words);
        }
        $this->assertFalse(RoutePrefixes::isReserved('contact'));
        $this->assertFalse(RoutePrefixes::isReserved('recruit'));
    }

    public function testTheFeaturesAreThereOffAndHidden(): void
    {
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        foreach ([Features::ADMIN_AREA, Features::ADMIN_BAR, Features::PUBLIC_SITE] as $key) {
            $this->assertTrue(Features::exists($key), $key);
            $definition = Features::definitions()[$key];
            // the public site is on Feature management since the public forms use it (PublicFormRoutesTest)
            if ($key === Features::PUBLIC_SITE) {
                $this->assertFalse($definition['hidden'], $key);
                $this->assertFalse($definition['who'], $key);
                $this->assertFalse($definition['default'], $key);
                $this->assertFalse(Features::setting($key)['enabled'], $key);
                continue;
            }
            $this->assertTrue($definition['hidden'], $key);
            $this->assertFalse($definition['who'], $key);
            $this->assertFalse($definition['default'], $key);
            $this->assertFalse(Features::setting($key)['enabled'], $key);
            $this->assertNotContains(Features::label($key), AdminNotices::newFeatures(), $key);
        }
        // their URLs are stopped while they are off
        $this->assertSame(Features::ADMIN_AREA, Features::forPath('manage/system'));
        $this->assertSame(Features::ADMIN_BAR, Features::forPath('admin_bar', true));
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->assertFalse(Features::allowed(Features::ADMIN_AREA));
        $this->assertFalse(Features::allowed(Features::ADMIN_BAR));
        $this->assertFalse(Features::allowed(Features::PUBLIC_SITE));

        // not on the page of Feature management yet
        $html = strval($this->get(admin_url('feature'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent());
        $this->assertStringNotContainsString('name="features[admin_area]', $html);
        $this->assertStringNotContainsString('name="features[admin_bar]', $html);
        $this->assertStringContainsString('name="features[public_site]', $html);
        $this->assertStringContainsString('name="features[studio]', $html);
    }
}
