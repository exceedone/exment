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
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;

/**
 * POST /oauth/token (Passport's own token route) has the middleware of admin/oauth/token too:
 * the IP and country filters of the API, the maintenance and the operation log. The controller,
 * the throttle and the other routes of Passport stay as they are.
 */
class OAuthTokenRouteMiddlewareTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected const TOKEN = '/oauth/token';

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
            'exment.features_locked' => config('exment.features_locked'),
            'exment.maintenance_operator_file' => config('exment.maintenance_operator_file'),
        ];
        // the API of the site where the tests run (its routes were registered at the boot)
        $this->apiMeUrl = admin_url('api/me');
        $bootPrefix = trim(strval(config('admin.route.prefix')), '/');

        // a site with the prefix "admin", whatever the prefix of the site of the tests is: the
        // prefix, the API on, and the routes of OAuth of Exment for them
        config(['admin.route.prefix' => 'admin']);
        if (!System::api_available()) {
            System::api_available(true);
            System::clearCache();
        }
        (new RouteOAuthServiceProvider(app()))->map();
        if ($bootPrefix === '') {
            // Exment's token route took "oauth/token" at the boot: Passport's own routes again,
            // and the middleware added to its token route as at the boot
            $file = dirname(strval((new \ReflectionClass(\Laravel\Passport\PassportServiceProvider::class))->getFileName())) . '/../routes/web.php';
            Route::group([
                'as' => 'passport.',
                'prefix' => config('passport.path', 'oauth'),
                'namespace' => 'Laravel\Passport\Http\Controllers',
            ], function () use ($file) {
                require $file;
            });
            RouteOAuthServiceProvider::addMiddlewareToPassportTokenRoute();
        }
        $routes = Route::getRoutes();
        if ($routes instanceof RouteCollection) {
            $routes->refreshNameLookups();
            $routes->refreshActionLookups();
        }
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

    public function testTheRouteHasTheMiddlewareOfTheTokenRouteOfExment(): void
    {
        $route = $this->routeOf('POST', self::TOKEN);
        $this->assertSame('oauth/token', trim($route->uri(), '/'));
        $this->assertSame('passport.token', $route->getName());
        $this->assertSame(['throttle', RouteOAuthServiceProvider::PASSPORT_TOKEN_MIDDLEWARE], $route->middleware());

        $prefixed = $this->routeOf('POST', admin_base_path('oauth/token'));
        $this->assertSame(ltrim($prefixed->getActionName(), '\\'), ltrim($route->getActionName(), '\\'));
        // the same rate limit (60 a minute) on admin/oauth/token, once
        $this->assertSame([RouteOAuthServiceProvider::PASSPORT_TOKEN_MIDDLEWARE, RouteOAuthServiceProvider::TOKEN_THROTTLE], $prefixed->middleware());

        // once, also when it is called again
        RouteOAuthServiceProvider::addMiddlewareToPassportTokenRoute();
        $this->assertSame(['throttle', RouteOAuthServiceProvider::PASSPORT_TOKEN_MIDDLEWARE], $this->routeOf('POST', self::TOKEN)->middleware());
    }

    public function testSixtyRequestsAMinute(): void
    {
        // ApiTestBase turns the rate limit off for the other tests
        $this->withMiddleware(ThrottleRequests::class);
        foreach ([self::TOKEN, admin_url('oauth/token')] as $i => $url) {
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
        $tokens = $this->passwordToken(admin_url('oauth/token'), $server)->assertOk()->json();
        for ($n = 1; $n < 60; $n++) {
            $this->withServerVariables($server)->post(admin_url('oauth/token'), ['grant_type' => 'client_credentials', 'client_id' => 'none', 'client_secret' => 'none']);
        }
        $this->withServerVariables($server)->post(admin_url('oauth/token'), ['grant_type' => 'client_credentials', 'client_id' => 'none', 'client_secret' => 'none'])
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
            $this->withServerVariables($server)->post('http://host-' . $suffix . '-' . $n . '.example.test' . admin_base_path('oauth/token'), $input)->assertStatus(401);
        }
        $this->withServerVariables($server)->post('http://host-' . $suffix . '-last.example.test' . admin_base_path('oauth/token'), $input)->assertStatus(429);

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
                $this->withServerVariables($server)->post(admin_base_path('oauth/token'), $input)->assertStatus(401);
            }
            $this->withServerVariables($server)->post(admin_base_path('oauth/token'), $input)->assertStatus(429);

            // site B, the same address: a count of its own
            config(['app.url' => 'https://site-b-' . $suffix . '.example.test']);
            $this->withServerVariables($server)->post(admin_base_path('oauth/token'), $input)->assertStatus(401);

            // no URL: one fixed site
            config(['app.url' => '']);
            $this->assertSame('site', RouteOAuthServiceProvider::tokenLimiterSite());
        } finally {
            config(['app.url' => $before]);
        }
    }

    public function testTheRateLimitWithoutAPrefix(): void
    {
        // no prefix: Exment's token route is at "oauth/token", with the rate limit once
        $before = config('admin.route.prefix');
        config(['admin.route.prefix' => '']);
        $original = Route::getFacadeRoot();
        $router = new Router(app('events'), app());
        Route::swap($router);
        try {
            (new RouteOAuthServiceProvider(app()))->map();
        } finally {
            Route::swap($original);
            config(['admin.route.prefix' => $before]);
        }
        $tokens = array_values(array_filter($router->getRoutes()->getRoutes(), function (\Illuminate\Routing\Route $route) {
            return trim($route->uri(), '/') === 'oauth/token' && in_array('POST', $route->methods(), true);
        }));
        $this->assertCount(1, $tokens);
        $this->assertSame(1, count(array_keys($tokens[0]->middleware(), RouteOAuthServiceProvider::TOKEN_THROTTLE, true)));
        $this->assertNotContains('throttle', $tokens[0]->middleware());
        $this->assertContains(RouteOAuthServiceProvider::PASSPORT_TOKEN_MIDDLEWARE, $tokens[0]->middleware());
    }

    public function testTheOtherRoutesOfPassportAreAsBefore(): void
    {
        // only the token route gets the middleware of Exment's token route and its rate limit
        foreach ([['GET', '/oauth/authorize'], ['GET', '/oauth/clients'], ['GET', '/oauth/scopes'], ['GET', '/oauth/personal-access-tokens']] as [$method, $path]) {
            $route = $this->routeOf($method, $path);
            $this->assertNotContains(RouteOAuthServiceProvider::PASSPORT_TOKEN_MIDDLEWARE, $route->middleware(), $path);
            $this->assertNotContains(RouteOAuthServiceProvider::TOKEN_THROTTLE, $route->middleware(), $path);
        }
    }

    public function testTokensAreIssued(): void
    {
        $tokens = $this->passwordToken(self::TOKEN)->assertOk()->json();
        $this->assertNotEmpty($tokens['access_token']);
        $this->assertNotEmpty($tokens['refresh_token']);
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokens['access_token']])
            ->get($this->apiMeUrl)
            ->assertOk();

        [$client_id, $client_secret] = $this->getClientIdAndSecret();
        $refreshed = $this->post(self::TOKEN, [
            'grant_type' => 'refresh_token',
            'client_id' => $client_id,
            'client_secret' => $client_secret,
            'refresh_token' => $tokens['refresh_token'],
        ])->assertOk()->json();
        $this->assertNotSame($tokens['access_token'], $refreshed['access_token']);
    }

    public function testTheIpFilterOfTheApi(): void
    {
        System::api_ip_filters('192.0.2.0/24');
        System::clearCache();

        $statuses = [];
        foreach ([self::TOKEN, admin_url('oauth/token')] as $url) {
            System::clearRequestSession();
            $statuses[] = $this->passwordToken($url, ['REMOTE_ADDR' => '198.51.100.7'])->assertStatus(400)->getStatusCode();
            System::clearRequestSession();
            $this->passwordToken($url, ['REMOTE_ADDR' => '192.0.2.5'])->assertOk();
        }
        $this->assertSame($statuses[1], $statuses[0], 'the same answer as admin/oauth/token');
    }

    public function testTheMaintenance(): void
    {
        config(['exment.features_locked' => '']);
        config(['exment.maintenance_operator_file' => storage_path('framework/exment-maintenance-token-route-' . getmypid() . '.json')]);
        $settings = Features::settings();
        $settings[MaintenanceMode::FEATURE] = ['enabled' => true, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::maintenance([]);
        System::clearRequestSession();
        Features::reset();
        MaintenanceMode::reset();

        MaintenanceMode::start();
        MaintenanceMode::save(['api' => MaintenanceMode::API_STOP]);
        MaintenanceMode::reset();
        foreach ([self::TOKEN, admin_url('oauth/token')] as $url) {
            System::clearRequestSession();
            $this->passwordToken($url)->assertStatus(503);
        }

        System::maintenance([]);
        MaintenanceMode::reset();
    }

    public function testTheOperationLogHidesTheCredentials(): void
    {
        foreach (['client_secret', 'client_id', 'api_key', 'password', 'refresh_token'] as $key) {
            $this->assertContains($key, LogOperation::getHideColumnsByPath('oauth/token'), $key);
        }

        LogPrivacy::$storeInput = true;
        [$client_id, $client_secret] = $this->getClientIdAndSecret();
        $tokens = $this->passwordToken(self::TOKEN)->assertOk()->json();
        $this->post(self::TOKEN, [
            'grant_type' => 'refresh_token',
            'client_id' => $client_id,
            'client_secret' => $client_secret,
            'refresh_token' => $tokens['refresh_token'],
        ]);
        LogWriter::flush();

        $rows = OperationLog::query()->where('path', 'oauth/token')->get();
        $this->assertGreaterThanOrEqual(2, $rows->count(), 'the requests are in the log');
        foreach ([strval($client_secret), 'adminadmin', strval($tokens['refresh_token'])] as $value) {
            $this->assertSame(0, OperationLog::query()->where('input', 'like', '%' . $value . '%')->count());
        }
        /** @var OperationLog|null $first */
        $first = $rows->first();
        $this->assertNotNull($first);
        $input = json_decode(strval($first->input), true);
        $this->assertIsArray($input);
        $this->assertSame('password', $input['grant_type'] ?? null, 'the input is kept');
    }
}
