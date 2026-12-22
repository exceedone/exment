<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Services\Site\AreaMap;
use Illuminate\Support\Facades\Route;

/**
 * ISS03011 stage 1: every route of Exment is in an area (admin, site or none). A new screen
 * has to be put in its area in AreaMap, or this test fails.
 */
class SiteAreaMapTest extends FeatureTestBase
{
    public function testEveryRouteIsInAnArea(): void
    {
        $missing = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            // the routes of the application itself and of the packages outside Exment's prefix
            if (!$this->isExmentRoute($uri)) {
                continue;
            }
            if (AreaMap::areaOfPath($uri) === null) {
                $missing[AreaMap::firstPart($uri)] = $uri;
            }
        }
        ksort($missing);
        $this->assertSame([], $missing, 'routes in no area of AreaMap (add their first part to ADMIN_PATHS, SITE_PATHS or NONE_PATHS)');
    }

    public function testNoPathIsInTwoAreas(): void
    {
        $this->assertSame([], array_values(array_intersect(AreaMap::ADMIN_PATHS, AreaMap::SITE_PATHS)));
        $this->assertSame([], array_values(array_intersect(AreaMap::ADMIN_PATHS, AreaMap::NONE_PATHS)));
        $this->assertSame([], array_values(array_intersect(AreaMap::SITE_PATHS, AreaMap::NONE_PATHS)));
        $this->assertSame([], array_values(array_intersect(AreaMap::PUBLIC_PATHS, AreaMap::ADMIN_PATHS)));
        $this->assertSame([], array_values(array_intersect(AreaMap::PUBLIC_PATHS, AreaMap::SITE_PATHS)));
        $this->assertSame([], array_values(array_intersect(AreaMap::PUBLIC_PATHS, AreaMap::NONE_PATHS)));
    }

    public function testTheAreaOfAPath(): void
    {
        $prefix = trim(strval(config('admin.route.prefix')), '/');
        $p = function (string $path) use ($prefix) {
            return $prefix === '' ? $path : $prefix . '/' . $path;
        };
        $this->assertSame(AreaMap::ADMIN, AreaMap::areaOfPath($p('table/customer/edit')));
        $this->assertSame(AreaMap::ADMIN, AreaMap::areaOfPath($p('system')));
        $this->assertSame(AreaMap::SITE, AreaMap::areaOfPath($p('data/customer')));
        $this->assertSame(AreaMap::SITE, AreaMap::areaOfPath($prefix));
        $this->assertSame(AreaMap::NONE, AreaMap::areaOfPath($p('api/data/customer')));
        // the login by SAML: these routes exist only while a SAML login setting is saved
        $this->assertSame(AreaMap::NONE, AreaMap::areaOfPath($p('saml/login/{provider}/acs')));
        $this->assertSame(AreaMap::NONE, AreaMap::areaOfPath($p('saml/logout')));
        // the pages before the login (ISS03105): where they are now
        $this->assertSame(AreaMap::PUBLIC, AreaMap::areaOfPath('publicform/abc'));
        $this->assertSame(AreaMap::PUBLIC, AreaMap::areaOfPath('share/token'));
        $this->assertSame(AreaMap::PUBLIC, AreaMap::areaOfPath('receive/token'));
        $this->assertSame(AreaMap::NONE, AreaMap::areaOfPath('publicformapi/abc'));
        $this->assertNull(AreaMap::areaOfPath($p('not-a-screen-of-exment')));
    }

    public function testTheCurrentAreaOfARequest(): void
    {
        $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        // nothing changes on the screens: the pages answer as before
        $this->get(admin_url('system'))->assertOk();
        $this->assertSame(AreaMap::ADMIN, AreaMap::current());
        $this->get(admin_url('data/user'))->assertOk();
        $this->assertSame(AreaMap::SITE, AreaMap::current());
    }

    private function isExmentRoute(string $uri): bool
    {
        $prefix = trim(strval(config('admin.route.prefix')), '/');
        if ($prefix === '') {
            // without a prefix, every route that is not the application's own
            return !in_array($uri, ['up'], true) && !str_starts_with($uri, 'telescope') && !str_starts_with($uri, 'horizon');
        }
        return $uri === $prefix || str_starts_with($uri, $prefix . '/');
    }
}
