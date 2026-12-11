<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\TopController;
use Exceedone\Exment\Middleware\ApiContentType;
use Exceedone\Exment\Middleware\LogOperation;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Installer\InstallingForm;
use Exceedone\Exment\Services\Site\RoutePrefixes;
use Exceedone\Exment\Services\Site\RoutePrefixMessages;
use Exceedone\Exment\Tests\InstalledStateTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ViewErrorBag;

/**
 * ISS03105 (PR B): the three prefixes on the setup page, what a new site writes to .env, the
 * API apart from the screens (EXMENT_API_ROUTE_PREFIX) and "/". A site of today (no new key
 * in .env) keeps every URL.
 */
class RouteLayersInstallTest extends FeatureTestBase
{
    use InstalledStateTrait;

    /** @var array<string, mixed> */
    protected array $configBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->configBefore = [
            'admin.route.prefix' => config('admin.route.prefix'),
            'exment.public_route_prefix' => config('exment.public_route_prefix'),
            'exment.manage_route_prefix' => config('exment.manage_route_prefix'),
            'exment.api_route_prefix' => config('exment.api_route_prefix'),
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
     * @param string|null $api null: not in .env
     */
    protected function prefixes($public, $app, $manage, $api): void
    {
        config([
            'exment.public_route_prefix' => $public,
            'admin.route.prefix' => $app,
            'exment.manage_route_prefix' => $manage,
            'exment.api_route_prefix' => $api,
        ]);
    }

    // the setup page ----------------------------------------------------------------------

    public function testTheSetupPageHasTheThreeFieldsWithTheValuesOfANewSite(): void
    {
        $html = view('exment::install.installing')->with('errors', new ViewErrorBag())->render();
        foreach (['EXMENT_PUBLIC_ROUTE_PREFIX' => '', 'ADMIN_ROUTE_PREFIX' => 'app', 'EXMENT_MANAGE_ROUTE_PREFIX' => 'admin'] as $field => $value) {
            $this->assertStringContainsString('name="' . $field . '"', $html);
            $this->assertMatchesRegularExpression('/name="' . $field . '"[^>]*value="' . $value . '"/', $html, $field);
        }
        // the API is not on the page
        $this->assertStringNotContainsString('name="EXMENT_API_ROUTE_PREFIX"', $html);
        foreach (['public', 'app', 'manage'] as $layer) {
            $this->assertStringContainsString(e(exmtrans('install.route_prefix.label.' . $layer)), $html);
            $this->assertStringContainsString('data-preview="' . $layer . '"', $html);
        }
        // the examples and "empty: none"
        $this->assertStringContainsString(e(exmtrans('install.route_prefix.help.public', ['url' => url('/')])), $html);
        $this->assertStringContainsString('EXMENT_MANAGE_ROUTE_PREFIX', $html);
    }

    public function testTheSetupPageChecksAsValidate(): void
    {
        // the values of a new site
        $this->assertSame([], RoutePrefixMessages::errorsForFields(['public' => '', 'app' => 'app', 'manage' => 'admin']));
        // as a site of today
        $this->assertSame([], RoutePrefixMessages::errorsForFields(['public' => '', 'app' => '', 'manage' => '']));
        $this->assertSame([], RoutePrefixMessages::errorsForFields(['public' => '', 'app' => 'admin', 'manage' => 'admin/manage']));

        $cases = [
            [['public' => 'a/b', 'app' => 'app', 'manage' => 'admin'], 'EXMENT_PUBLIC_ROUTE_PREFIX', 'format'],
            [['public' => '', 'app' => 'api', 'manage' => 'admin'], 'ADMIN_ROUTE_PREFIX', 'reserved'],
            [['public' => '', 'app' => 'app', 'manage' => 'app'], 'EXMENT_MANAGE_ROUTE_PREFIX', 'same'],
            [['public' => '', 'app' => 'app', 'manage' => 'admin/manage'], 'EXMENT_MANAGE_ROUTE_PREFIX', 'nested'],
            [['public' => 'data', 'app' => '', 'manage' => 'admin'], 'EXMENT_PUBLIC_ROUTE_PREFIX', 'used'],
        ];
        foreach ($cases as [$prefixes, $field, $error]) {
            $errors = RoutePrefixMessages::errorsForFields($prefixes);
            $this->assertSame([$field], array_keys($errors), $field . ' ' . $error);
            $layer = array_search($field, RoutePrefixMessages::ENV_KEYS, true);
            $this->assertSame(RoutePrefixMessages::message(strval($layer), $error), $errors[$field]);
            $this->assertStringContainsString($field, $errors[$field], 'the message tells the key of .env');
            $this->assertStringNotContainsString('install.route_prefix', $errors[$field], 'translated');
        }
    }

    public function testTheWordsAreInTheSevenLanguages(): void
    {
        $base = dirname(__DIR__, 2) . '/resources/lang';
        $keys = [
            'label.public', 'label.app', 'label.manage', 'label.api',
            'help.public', 'help.app', 'help.manage', 'help.manage_later', 'help.rule',
            'preview', 'preview_items.public', 'preview_items.app', 'preview_items.manage',
            'error.format', 'error.reserved', 'error.same', 'error.nested', 'error.used',
            'notice_subject', 'notice',
        ];
        foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $lang) {
            $words = include $base . '/' . $lang . '/exment.php';
            foreach ($keys as $key) {
                $value = array_get($words, 'install.route_prefix.' . $key);
                $this->assertIsString($value, $lang . ' ' . $key);
                $this->assertNotSame('', $value, $lang . ' ' . $key);
            }
            foreach (['error.format', 'error.reserved', 'error.same', 'error.nested', 'error.used'] as $key) {
                $value = strval(array_get($words, 'install.route_prefix.' . $key));
                $this->assertStringContainsString(':label', $value, $lang . ' ' . $key);
                $this->assertStringContainsString(':key', $value, $lang . ' ' . $key);
            }
        }
    }

    public function testANewSiteWritesTheFourKeys(): void
    {
        $this->assertSame([
            'EXMENT_PUBLIC_ROUTE_PREFIX' => '',
            'ADMIN_ROUTE_PREFIX' => 'app',
            'EXMENT_MANAGE_ROUTE_PREFIX' => 'admin',
            'EXMENT_API_ROUTE_PREFIX' => '',
        ], InstallingForm::prefixEnv(['public' => '', 'app' => 'app', 'manage' => 'admin']));

        // typed with slashes; the manage prefix left empty: computed and written
        $this->assertSame([
            'EXMENT_PUBLIC_ROUTE_PREFIX' => 'p',
            'ADMIN_ROUTE_PREFIX' => 'admin',
            'EXMENT_MANAGE_ROUTE_PREFIX' => 'admin/manage',
            'EXMENT_API_ROUTE_PREFIX' => '',
        ], InstallingForm::prefixEnv(['public' => '/p/', 'app' => ' admin ', 'manage' => '']));

        // an old form (only ADMIN_ROUTE_PREFIX)
        request()->merge(['ADMIN_ROUTE_PREFIX' => '']);
        $prefixes = InstallingForm::prefixesFromRequest();
        $this->assertSame([], RoutePrefixes::validate($prefixes));
        $this->assertSame('manage', InstallingForm::prefixEnv($prefixes)['EXMENT_MANAGE_ROUTE_PREFIX']);
    }

    public function testAPrefixThatCollidesIsRefusedBeforeAnythingIsWritten(): void
    {
        $path = base_path('.env');
        $before = (string) file_get_contents($path);
        request()->merge([
            'EXMENT_PUBLIC_ROUTE_PREFIX' => '',
            'ADMIN_ROUTE_PREFIX' => 'app',
            'EXMENT_MANAGE_ROUTE_PREFIX' => 'app',
        ]);
        $this->useInstalledState(false);
        try {
            $response = (new InstallingForm())->post();
        } finally {
            $this->restoreInstalledState();
        }
        $this->assertSame(302, $response->getStatusCode());
        $this->assertTrue(session()->has('errors'));
        $this->assertTrue(session('errors')->has('EXMENT_MANAGE_ROUTE_PREFIX'));
        $this->assertSame($before, (string) file_get_contents($path), '.env is not touched');
    }

    // the API --------------------------------------------------------------------------------

    public function testASiteOfTodayKeepsItsApi(): void
    {
        // no EXMENT_API_ROUTE_PREFIX: under the app prefix, as before
        foreach (['', 'admin', 'exment'] as $app) {
            $this->prefixes(null, $app, null, null);
            $this->assertSame($app, RoutePrefixes::apiPrefix(), $app);
            $this->assertFalse(RoutePrefixes::apiSeparated(), $app);
            $this->assertSame(admin_base_path('api/mcp'), RoutePrefixes::apiBasePath('api/mcp'), $app);
            $this->assertSame(admin_urls('api', 'mcp'), exment_api_urls('api', 'mcp'), $app);
            $this->assertSame(admin_urls('oauth', 'token'), exment_api_urls('oauth', 'token'), $app);
            $this->assertSame([ltrim(admin_base_path('api/*'), '/')], RoutePrefixes::requestPatterns('api/*'), $app);
        }
        // this test site: the routes of the API and OAuth are where they were
        $this->prefixes(
            $this->configBefore['exment.public_route_prefix'],
            $this->configBefore['admin.route.prefix'],
            $this->configBefore['exment.manage_route_prefix'],
            $this->configBefore['exment.api_route_prefix']
        );
        $uris = collect(Route::getRoutes()->getRoutes())->map(function ($route) {
            return trim($route->uri(), '/');
        })->all();
        $app = trim(strval(config('admin.route.prefix')), '/');
        $under = function (string $path) use ($app) {
            return ltrim(($app === '' ? '' : $app . '/') . $path, '/');
        };
        $this->assertContains($under('webapi/data/{tableKey}'), $uris);
        if (System::api_available()) {
            $this->assertContains($under('api/mcp'), $uris);
            $this->assertContains($under('api/data/{tableKey}'), $uris);
            $this->assertContains($under('oauth/token'), $uris);
            $this->assertContains($under('oauth/authorize'), $uris);
        }
        if (System::publicform_available()) {
            $publicformapi = trim(strval(config('exment.publicformapi_route_prefix', 'publicformapi')), '/');
            $this->assertNotEmpty(array_filter($uris, function ($uri) use ($publicformapi) {
                return str_starts_with($uri, $publicformapi . '/{form_key}/');
            }));
        }
    }

    public function testANewSiteHasItsApiAtTheTop(): void
    {
        // the setup writes EXMENT_API_ROUTE_PREFIX empty: /api while the screens are at /app
        $this->prefixes('', 'app', 'admin', '');
        $this->assertSame('', RoutePrefixes::apiPrefix());
        $this->assertTrue(RoutePrefixes::apiSeparated());
        $this->assertSame('/api/mcp', RoutePrefixes::apiBasePath('api/mcp'));
        $this->assertSame(url('/api/mcp'), exment_api_urls('api', 'mcp'));
        $this->assertSame(url('/oauth/token'), exment_api_url('oauth/token'));
        $this->assertSame('/api/data/x', RoutePrefixes::basePathFor('api/data/x'));
        $this->assertSame('/app/data/x', RoutePrefixes::basePathFor('data/x'));
        $this->assertSame(['app/oauth/*', 'oauth/*'], RoutePrefixes::requestPatterns('oauth/*'));
        $this->assertSame(['app/webapi/*'], RoutePrefixes::requestPatterns('webapi/*'));

        // the path of a request after its prefix
        $this->assertSame('api/data/x', RoutePrefixes::relativePath('api/data/x'));
        $this->assertSame('oauth/token', RoutePrefixes::relativePath('/oauth/token'));
        $this->assertSame('data/x', RoutePrefixes::relativePath('app/data/x'));
        $this->assertSame('webapi/data/x', RoutePrefixes::relativePath('app/webapi/data/x'));
        $this->assertNull(RoutePrefixes::relativePath('app/api/data/x'), 'the API is not under the screens');
        $this->assertNull(RoutePrefixes::relativePath('data/x'));
        $this->assertTrue(RoutePrefixes::isApiPath('api/data/x'));
        $this->assertFalse(RoutePrefixes::isApiPath('app/webapi/data/x'));
        $this->assertTrue(RoutePrefixes::isApiPath('oauth/token', true));
        $this->assertFalse(RoutePrefixes::isApiPath('oauth/token'));

        // the middleware that read the path of the API
        $this->assertSame('mcp', ApiContentType::apiPath(Request::create('/api/mcp', 'POST')));
        $this->assertTrue(ApiContentType::isMcp(Request::create('/api/mcp', 'POST')));
        // the features of the API are found under the API's prefix too
        $this->assertSame(Features::forPath('data/x', true), Features::forRequest(Request::create('/api/data/x')));
        $this->assertNull(Features::forRequest(Request::create('/elsewhere/data/x')));

        // the credentials of OAuth are hidden in the log at the API's place too
        $this->assertContains('client_secret', LogOperation::getHideColumnsByPath('oauth/token'));
        $this->assertStringNotContainsString('0123456789abcdef', LogOperation::hidePathParams('oauth/clients/0123456789abcdef0123'));
        $this->assertStringNotContainsString('0123456789abcdef', LogOperation::hidePathParams('app/oauth/clients/0123456789abcdef0123'));
    }

    public function testTheApiPrefixIsChecked(): void
    {
        $this->assertSame([], RoutePrefixes::validate(['public' => '', 'app' => 'app', 'manage' => 'admin', 'api' => '']));
        $this->assertSame([], RoutePrefixes::validate(['public' => '', 'app' => 'app', 'manage' => 'admin', 'api' => null]));
        $this->assertSame([], RoutePrefixes::validate(['public' => '', 'app' => 'app', 'manage' => 'admin', 'api' => 'app']));
        $this->assertSame(['api' => 'format'], RoutePrefixes::validate(['public' => '', 'app' => 'app', 'manage' => 'admin', 'api' => 'a/b']));
        $this->assertSame(['api' => 'reserved'], RoutePrefixes::validate(['public' => '', 'app' => 'app', 'manage' => 'admin', 'api' => 'files']));
        $this->assertSame(['api' => 'same'], RoutePrefixes::validate(['public' => '', 'app' => 'app', 'manage' => 'admin', 'api' => 'admin']));
        $this->assertSame(['api' => 'used'], RoutePrefixes::validate(['public' => '', 'app' => '', 'manage' => 'manage', 'api' => 'data']));
    }

    // the collisions at the boot ---------------------------------------------------------------

    public function testAWrongEnvIsToldNotStopped(): void
    {
        $this->prefixes('', 'app', 'app', null);
        $this->assertSame(['manage' => RoutePrefixes::ERROR_SAME], RoutePrefixes::problems());
        // nothing is thrown: the site goes on
        RoutePrefixes::warnIfWrong();

        $this->prefixes('', 'app', 'admin', '');
        $this->assertSame([], RoutePrefixes::problems());
        // this test site
        $this->prefixes(
            $this->configBefore['exment.public_route_prefix'],
            $this->configBefore['admin.route.prefix'],
            $this->configBefore['exment.manage_route_prefix'],
            $this->configBefore['exment.api_route_prefix']
        );
        $this->assertSame([], RoutePrefixes::problems());
    }

    // "/" --------------------------------------------------------------------------------------

    public function testTheTopOfASiteOfTodayIsAsBefore(): void
    {
        // no EXMENT_MANAGE_ROUTE_PREFIX: "/" is not touched (the login or the dashboard
        // without a prefix, the page of routes/web.php with one)
        foreach (['', 'admin'] as $app) {
            $this->prefixes(null, $app, null, null);
            $this->assertFalse(RoutePrefixes::layersChosen(), $app);
        }
        // the public prefix and the app prefix the same (both none) and the public site off:
        // "/" is the route of the screens, as before
        if (trim(strval($this->configBefore['admin.route.prefix']), '/') === '') {
            $route = Route::getRoutes()->match(Request::create('/', 'GET'));
            $this->assertStringContainsString('DashboardController@home', $route->getActionName());
        }
    }

    public function testTheTopOfANewSiteGoesToTheScreens(): void
    {
        $this->prefixes('', 'app', 'admin', '');
        $this->assertTrue(RoutePrefixes::layersChosen());
        $response = (new TopController())->home(Request::create('/', 'GET'));
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(admin_url('/'), $response->getTargetUrl());
        $this->assertStringEndsWith('/app', rtrim($response->getTargetUrl(), '/'));

        // the consent screen of OAuth asked at the API's place: to the screens, with the query
        $response = (new TopController())->oauthAuthorize(Request::create('/oauth/authorize?client_id=1&response_type=code', 'GET'));
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(admin_urls('oauth', 'authorize') . '?client_id=1&response_type=code', $response->getTargetUrl());
        $this->assertStringContainsString('/app/oauth/authorize', $response->getTargetUrl());
    }
}
