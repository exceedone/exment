<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Middleware\LogOperation;
use Exceedone\Exment\Model\OperationLog;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Providers\RouteOAuthServiceProvider;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\LogManagement\LogPrivacy;
use Exceedone\Exment\Services\LogManagement\LogWriter;
use Exceedone\Exment\Services\MaintenanceMode;
use Exceedone\Exment\Services\Site\RoutePrefixes;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * v7 (Passport 12) answered "/oauth/token" without the prefix too (Passport's own route); 8.0 stops
 * Passport's own routes, and the API clients of a site with a prefix ("admin") that called that URL
 * got a 404 after the update. Only POST "/oauth/token" comes back, with the middleware of
 * "<api>/oauth/token" (the IP filter, the maintenance, the log) and v7's throttle; nothing else
 * of Passport under "/oauth".
 */
class OAuthLegacyTokenUrlTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected const LEGACY = '/oauth/token';

    /** @var array<string, mixed> */
    protected array $configBefore = [];

    /** The URL of api/me of the site of the tests. */
    protected string $apiMeUrl = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->configBefore = [
            'admin.route.prefix' => config('admin.route.prefix'),
            'exment.api_route_prefix' => config('exment.api_route_prefix'),
            'exment.features_locked' => config('exment.features_locked'),
            'exment.maintenance_operator_file' => config('exment.maintenance_operator_file'),
        ];
        // the API of the site where the tests run (its routes were registered at the boot)
        $this->apiMeUrl = exment_api_urls('api', 'me');

        // a site with the prefix "admin" (as one of v7), whatever the prefixes of the site of the
        // tests are: the prefixes, the API on, and the routes of OAuth for them
        config(['admin.route.prefix' => 'admin', 'exment.api_route_prefix' => 'admin']);
        if (!System::api_available()) {
            System::api_available(true);
            System::clearCache();
        }
        (new RouteOAuthServiceProvider(app()))->map();
        $routes = Route::getRoutes();
        if ($routes instanceof RouteCollection) {
            $routes->refreshNameLookups();
            $routes->refreshActionLookups();
        }
        $this->assertTrue(RoutePrefixes::hasLegacyOAuthTokenPath());
    }

    protected function tearDown(): void
    {
        config($this->configBefore);
        LogPrivacy::$storeInput = null;
        System::api_ip_filters('');
        System::clearCache();
        System::clearRequestSession();
        MaintenanceMode::reset();
        Features::reset();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $server
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function passwordToken(string $url, array $server = [])
    {
        [$client_id, $client_secret] = $this->getClientIdAndSecret();
        return $this->withServerVariables($server)->post($url, [
            'grant_type' => 'password',
            'client_id' => $client_id,
            'client_secret' => $client_secret,
            'username' => 'admin',
            'password' => 'adminadmin',
            'scope' => implode(' ', ApiScope::arrays()),
        ]);
    }

    protected function routeOf(string $method, string $path): \Illuminate\Routing\Route
    {
        return Route::getRoutes()->match(Request::create($path, $method));
    }

    /**
     * The routes RouteOAuthServiceProvider::map() registers, in a router of its own.
     *
     * @return string[] "METHOD uri"
     */
    protected function mappedRoutes(): array
    {
        $routes = [];
        foreach ($this->mappedRouteObjects() as $route) {
            foreach ($route->methods() as $method) {
                $routes[] = $method . ' ' . trim($route->uri(), '/');
            }
        }
        return $routes;
    }

    /**
     * @return \Illuminate\Routing\Route[]
     */
    protected function mappedRouteObjects(): array
    {
        $original = Route::getFacadeRoot();
        $router = new Router(app('events'), app());
        Route::swap($router);
        try {
            (new RouteOAuthServiceProvider(app()))->map();
        } finally {
            Route::swap($original);
        }
        return $router->getRoutes()->getRoutes();
    }

    public function testTheTokenIsIssuedAtTheUrlOfV7(): void
    {
        $tokens = $this->passwordToken(self::LEGACY)->assertOk()->json();
        $this->assertSame('Bearer', $tokens['token_type']);
        $this->assertNotEmpty($tokens['access_token']);
        $this->assertNotEmpty($tokens['refresh_token']);

        // the token calls the API (under the prefix, as in v7)
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokens['access_token']])
            ->get($this->apiMeUrl)
            ->assertOk();

        // the refresh token at the same URL
        [$client_id, $client_secret] = $this->getClientIdAndSecret();
        $refreshed = $this->post(self::LEGACY, [
            'grant_type' => 'refresh_token',
            'client_id' => $client_id,
            'client_secret' => $client_secret,
            'refresh_token' => $tokens['refresh_token'],
        ])->assertOk()->json();
        $this->assertNotSame($tokens['access_token'], $refreshed['access_token']);

        // the API key of the client too
        [$client_id, $client_secret, $api_key] = $this->getClientIdAndSecretAndKey();
        $this->post(self::LEGACY, [
            'grant_type' => 'api_key',
            'client_id' => $client_id,
            'client_secret' => $client_secret,
            'api_key' => $api_key,
            'scope' => implode(' ', ApiScope::arrays()),
        ])->assertOk();

        // the URL with the prefix answers as before
        $this->passwordToken(exment_api_urls('oauth', 'token'))->assertOk();
    }

    public function testTheSameMiddlewareAsWithThePrefixAndTheThrottleOfV7(): void
    {
        $legacy = $this->routeOf('POST', self::LEGACY);
        $prefixed = $this->routeOf('POST', RoutePrefixes::apiBasePath('oauth/token'));
        $this->assertNotSame(trim($legacy->uri(), '/'), trim($prefixed->uri(), '/'));
        $this->assertSame('oauth/token', trim($legacy->uri(), '/'));
        $this->assertSame($prefixed->getActionName(), $legacy->getActionName());
        $this->assertContains('adminapi_anonymous', $prefixed->middleware());
        $this->assertSame($prefixed->middleware(), $legacy->middleware());
        // the rate limit (60 a minute) once on both token URLs
        foreach ([$legacy, $prefixed] as $route) {
            $this->assertSame(['adminapi_anonymous', RouteOAuthServiceProvider::TOKEN_THROTTLE], $route->middleware(), $route->uri());
        }
    }

    public function testSixtyRequestsAMinute(): void
    {
        // ApiTestBase turns the rate limit off for the other tests
        $this->withMiddleware(ThrottleRequests::class);
        foreach ([self::LEGACY, exment_api_urls('oauth', 'token')] as $i => $url) {
            // an address of its own: a counter of its own
            $server = ['REMOTE_ADDR' => '203.0.113.' . (10 + $i) . random_int(0, 9)];
            for ($n = 0; $n < 60; $n++) {
                $this->withServerVariables($server)->post($url, ['grant_type' => 'client_credentials', 'client_id' => 'none', 'client_secret' => 'none'])
                    ->assertStatus(401);
            }
            $this->withServerVariables($server)->post($url, ['grant_type' => 'client_credentials', 'client_id' => 'none', 'client_secret' => 'none'])
                ->assertStatus(429);
        }

        // a count of their own: the data API from the same address is not limited by the token URLs
        $server = ['REMOTE_ADDR' => '203.0.113.' . (30 + random_int(0, 9))];
        $tokens = $this->passwordToken(self::LEGACY, $server)->assertOk()->json();
        for ($n = 1; $n < 60; $n++) {
            $this->withServerVariables($server)->post(self::LEGACY, ['grant_type' => 'client_credentials', 'client_id' => 'none', 'client_secret' => 'none']);
        }
        $this->withServerVariables($server)->post(self::LEGACY, ['grant_type' => 'client_credentials', 'client_id' => 'none', 'client_secret' => 'none'])
            ->assertStatus(429);
        $this->withServerVariables($server)->withHeaders(['Authorization' => 'Bearer ' . $tokens['access_token']])
            ->get($this->apiMeUrl)
            ->assertOk();
        $this->assertNotNull(\Illuminate\Support\Facades\RateLimiter::limiter(RouteOAuthServiceProvider::TOKEN_LIMITER));
    }

    public function testTheHostOfTheRequestIsNotTheSiteOfTheRateLimit(): void
    {
        $this->withMiddleware(ThrottleRequests::class);
        $server = ['REMOTE_ADDR' => '203.0.113.' . (50 + random_int(0, 9))];
        $suffix = random_int(1000, 9999);
        $input = ['grant_type' => 'client_credentials', 'client_id' => 'none', 'client_secret' => 'none'];
        // another Host on every request: still one count
        for ($n = 0; $n < 60; $n++) {
            $this->withServerVariables($server)->post('http://host-' . $suffix . '-' . $n . '.example.test' . '/oauth/token', $input)->assertStatus(401);
        }
        $this->withServerVariables($server)->post('http://host-' . $suffix . '-last.example.test' . '/oauth/token', $input)->assertStatus(429);

        $this->assertSame(
            RouteOAuthServiceProvider::tokenLimiterKey(Request::create('http://a.example.test/x', 'POST', [], [], [], $server)),
            RouteOAuthServiceProvider::tokenLimiterKey(Request::create('http://b.example.test/x', 'POST', [], [], [], $server))
        );
    }

    public function testTheRateLimitIsCountedForEachSite(): void
    {
        $this->withMiddleware(ThrottleRequests::class);
        $before = config('app.url');
        $server = ['REMOTE_ADDR' => '203.0.113.' . (60 + random_int(0, 9))];
        $suffix = random_int(1000, 9999);
        $input = ['grant_type' => 'client_credentials', 'client_id' => 'none', 'client_secret' => 'none'];
        try {
            // site A (its APP_URL): 60, then 429
            config(['app.url' => 'https://Site-A-' . $suffix . '.example.test/exment']);
            $this->assertSame('site-a-' . $suffix . '.example.test', RouteOAuthServiceProvider::tokenLimiterSite());
            for ($n = 0; $n < 60; $n++) {
                $this->withServerVariables($server)->post('/oauth/token', $input)->assertStatus(401);
            }
            $this->withServerVariables($server)->post('/oauth/token', $input)->assertStatus(429);

            // site B, the same address: a count of its own
            config(['app.url' => 'https://site-b-' . $suffix . '.example.test']);
            $this->withServerVariables($server)->post('/oauth/token', $input)->assertStatus(401);

            // no URL: one fixed site
            config(['app.url' => '']);
            $this->assertSame('site', RouteOAuthServiceProvider::tokenLimiterSite());
        } finally {
            config(['app.url' => $before]);
        }
    }

    public function testTheRateLimitWithoutAPrefix(): void
    {
        // no prefix of the API: "oauth/token" is the route of the API itself, with the rate limit once
        config(['exment.api_route_prefix' => '']);
        $routes = $this->mappedRouteObjects();
        config(['exment.api_route_prefix' => 'admin']);
        $tokens = array_values(array_filter($routes, function (\Illuminate\Routing\Route $route) {
            return trim($route->uri(), '/') === 'oauth/token' && in_array('POST', $route->methods(), true);
        }));
        $this->assertCount(1, $tokens);
        $this->assertSame(1, count(array_keys($tokens[0]->middleware(), RouteOAuthServiceProvider::TOKEN_THROTTLE, true)));
        $this->assertContains('adminapi_anonymous', $tokens[0]->middleware());
    }

    public function testNothingElseOfPassportIsUnderOauth(): void
    {
        $refused = [
            ['GET', '/oauth/authorize'],
            ['POST', '/oauth/authorize'],
            ['DELETE', '/oauth/authorize'],
            ['POST', '/oauth/token/refresh'],
            ['GET', '/oauth/token/refresh'],
            ['GET', '/oauth/tokens'],
            ['DELETE', '/oauth/tokens/abc'],
            ['GET', '/oauth/clients'],
            ['POST', '/oauth/clients'],
            ['PUT', '/oauth/clients/abc'],
            ['DELETE', '/oauth/clients/abc'],
            ['GET', '/oauth/scopes'],
            ['GET', '/oauth/personal-access-tokens'],
            ['POST', '/oauth/personal-access-tokens'],
            ['DELETE', '/oauth/personal-access-tokens/abc'],
        ];
        foreach ($refused as [$method, $path]) {
            try {
                $route = $this->routeOf($method, $path);
                $this->fail($method . ' ' . $path . ' is a route: ' . $route->uri());
            } catch (NotFoundHttpException $e) {
                $this->addToAssertionCount(1);
            }
        }
        // GET of the token URL is not a route (only POST), as in v7
        try {
            $this->routeOf('GET', self::LEGACY);
            $this->fail('GET ' . self::LEGACY . ' is a route');
        } catch (MethodNotAllowedHttpException $e) {
            $this->addToAssertionCount(1);
        }
        $this->get('/oauth/authorize')->assertNotFound();
        $this->get('/oauth/clients')->assertNotFound();
        $this->assertNotSame(200, $this->get(self::LEGACY)->getStatusCode());
    }

    public function testTheRouteIsOnlyThereWithAPrefixAndTheApi(): void
    {
        // with the prefix of the API: POST oauth/token, and nothing else outside the prefix
        $routes = $this->mappedRoutes();
        $this->assertContains('POST oauth/token', $routes);
        $outside = array_filter($routes, function ($route) {
            return str_contains($route, ' oauth/');
        });
        $this->assertSame(['POST oauth/token'], array_values($outside));
        $this->assertContains('POST ' . trim(RoutePrefixes::apiBasePath('oauth/token'), '/'), $routes);

        // no prefix of the API: "oauth/token" is the route of the API itself, once
        config(['exment.api_route_prefix' => '']);
        $this->assertFalse(RoutePrefixes::hasLegacyOAuthTokenPath());
        $routes = $this->mappedRoutes();
        $this->assertSame(1, count(array_keys($routes, 'POST oauth/token', true)));
        $this->assertNotContains('GET oauth/token', $routes);
        config(['exment.api_route_prefix' => 'admin']);

        // the API not used: no route of OAuth at all
        System::api_available(false);
        System::clearCache();
        $this->assertSame([], $this->mappedRoutes());
        System::api_available(true);
        System::clearCache();
    }

    public function testTheIpFilterOfTheApi(): void
    {
        System::api_ip_filters('192.0.2.0/24');
        System::clearCache();

        foreach ([self::LEGACY, exment_api_urls('oauth', 'token')] as $url) {
            System::clearRequestSession();
            $this->passwordToken($url, ['REMOTE_ADDR' => '198.51.100.7'])->assertStatus(400);
            System::clearRequestSession();
            $this->passwordToken($url, ['REMOTE_ADDR' => '192.0.2.5'])->assertOk();
        }
    }

    public function testTheMaintenance(): void
    {
        config(['exment.features_locked' => '']);
        config(['exment.maintenance_operator_file' => storage_path('framework/exment-maintenance-legacy-token-' . getmypid() . '.json')]);
        $settings = Features::settings();
        $settings[MaintenanceMode::FEATURE] = ['enabled' => true, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::maintenance([]);
        System::clearRequestSession();
        Features::reset();
        MaintenanceMode::reset();

        // getting a token is stopped too
        MaintenanceMode::start();
        MaintenanceMode::save(['api' => MaintenanceMode::API_STOP]);
        MaintenanceMode::reset();
        foreach ([self::LEGACY, exment_api_urls('oauth', 'token')] as $url) {
            System::clearRequestSession();
            $this->assertNull($this->passwordToken($url)->json('access_token'), $url);
            $this->passwordToken($url)->assertStatus(503);
        }

        System::maintenance([]);
        MaintenanceMode::reset();
    }

    public function testTheSecretsAreNotInTheOperationLog(): void
    {
        // the masks of "oauth/*" at the URL without the prefix too
        foreach (['client_secret', 'client_id', 'api_key', 'password', 'refresh_token'] as $key) {
            $this->assertContains($key, LogOperation::getHideColumnsByPath('oauth/token'), $key);
        }

        // with "keep the input in the logs" on (the values are kept, the secrets masked)
        LogPrivacy::$storeInput = true;
        [$client_id, $client_secret, $api_key] = $this->getClientIdAndSecretAndKey();
        $tokens = $this->passwordToken(self::LEGACY)->assertOk()->json();
        $this->post(self::LEGACY, [
            'grant_type' => 'refresh_token',
            'client_id' => $client_id,
            'client_secret' => $client_secret,
            'refresh_token' => $tokens['refresh_token'],
        ]);
        $this->post(self::LEGACY, [
            'grant_type' => 'api_key',
            'client_id' => $client_id,
            'client_secret' => $client_secret,
            'api_key' => $api_key,
        ]);
        LogWriter::flush();

        $rows = OperationLog::query()->where('path', 'oauth/token')->get();
        $this->assertGreaterThanOrEqual(3, $rows->count(), 'the requests are in the log');
        foreach ([$client_secret, 'adminadmin', $api_key, $tokens['refresh_token']] as $secret) {
            $this->assertSame(0, OperationLog::query()->where('input', 'like', '%' . $secret . '%')->count());
        }
        /** @var OperationLog|null $first */
        $first = $rows->first();
        $this->assertNotNull($first);
        $input = json_decode(strval($first->input), true);
        $this->assertIsArray($input);
        $this->assertSame('password', $input['grant_type'] ?? null, 'the input is kept');
        $this->assertNotSame($client_secret, $input['client_secret'] ?? null);
        $this->assertNotSame('adminadmin', $input['password'] ?? null);
    }
}
