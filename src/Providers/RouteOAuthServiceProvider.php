<?php

namespace Exceedone\Exment\Providers;

use Illuminate\Support\Facades\Route;
use Exceedone\Exment\Providers\ExmentRouteServiceProvider as ServiceProvider;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Auth\ApiKeyGrant;
use Exceedone\Exment\Auth\PasswordGrant;
use Exceedone\Exment\Enums\SystemTableName;
use Laravel\Passport\Bridge;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use League\OAuth2\Server\AuthorizationServer;
use Laravel\Passport\Passport;

class RouteOAuthServiceProvider extends ServiceProvider
{
    /**
     * The middleware added to Passport's own token route: the same as Exment's token route
     * (admin/oauth/token): the IP and country filters of the API, the maintenance, the log.
     */
    public const PASSPORT_TOKEN_MIDDLEWARE = 'adminapi_anonymous';

    /**
     * The rate limiter of the token URLs: 60 a minute for an address (as Passport's own "throttle"),
     * counted apart from the other routes.
     */
    public const TOKEN_LIMITER = 'exment-oauth-token';

    /**
     * The middleware of the rate limit of the token URLs.
     */
    public const TOKEN_THROTTLE = \Illuminate\Routing\Middleware\ThrottleRequests::class . ':' . self::TOKEN_LIMITER;

    /**
     * Define the routes for the application.
     *
     * @return void
     */
    public function map()
    {
        if (canConnection() && hasTable(SystemTableName::SYSTEM) && System::api_available()) {
            $this->forAuthorization();
            $this->forAccessTokens();
            $this->forTransientTokens();
            $this->forClients();
            $this->forPersonalAccessTokens();
        }
    }

    /**
     * Register the routes needed for authorization.
     *
     * @return void
     */
    protected function forAuthorization()
    {
        Route::group($this->getOauthWebOptions(), function ($router) {
            $router->get('/authorize', [
                'uses' => 'AuthorizationController@authorize',
            ]);

            $router->post('/authorize', [
                'uses' => 'ApproveAuthorizationController@approve',
            ]);

            $router->delete('/authorize', [
                'uses' => 'DenyAuthorizationController@deny',
            ]);
        });
    }

    /**
     * Register the routes for retrieving and issuing access tokens.
     *
     * @return void
     */
    protected function forAccessTokens()
    {
        Route::group($this->getOauthAnonymousOptions(), function ($router) {
            $router->post('/token', [
                'uses' => 'AccessTokenController@issueToken',
            ]);
        });

        Route::group($this->getOauthDefaultOptions(), function ($router) {
            $router->get('/tokens', [
                'uses' => 'AuthorizedAccessTokenController@forUser',
            ]);

            $router->delete('/tokens/{token_id}', [
                'uses' => 'AuthorizedAccessTokenController@destroy',
            ]);
        });
    }

    /**
     * Register the routes needed for refreshing transient tokens.
     *
     * @return void
     */
    protected function forTransientTokens()
    {
        // refresh() reads the logged-in user and the session's CSRF token (Passport's own route
        // uses the web and auth middleware), so it needs the session and login of the web options.
        Route::group($this->getOauthWebOptions(), function ($router) {
            $router->get('/token/refresh', [
                'uses' => 'TransientTokenController@refresh',
            ]);
        });
    }

    /**
     * Register the routes needed for managing clients.
     *
     * @return void
     */
    protected function forClients()
    {
        Route::group($this->getOauthDefaultOptions(), function ($router) {
            $router->get('/clients', [
                'uses' => 'ClientController@forUser',
            ]);

            $router->post('/clients', [
                'uses' => 'ClientController@store',
            ]);

            $router->put('/clients/{client_id}', [
                'uses' => 'ClientController@update',
            ]);

            $router->delete('/clients/{client_id}', [
                'uses' => 'ClientController@destroy',
            ]);
        });
    }

    /**
     * Register the routes needed for managing personal access tokens.
     *
     * @return void
     */
    protected function forPersonalAccessTokens()
    {
        Route::group($this->getOauthDefaultOptions(), function ($router) {
            $router->get('/scopes', [
                'uses' => 'ScopeController@all',
            ]);

            $router->get('/personal-access-tokens', [
                'uses' => 'PersonalAccessTokenController@forUser',
            ]);

            $router->post('/personal-access-tokens', [
                'uses' => 'PersonalAccessTokenController@store',
            ]);

            $router->delete('/personal-access-tokens/{token_id}', [
                'uses' => 'PersonalAccessTokenController@destroy',
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOauthDefaultOptions()
    {
        return [
            'prefix' => url_join(config('admin.route.prefix'), 'oauth'),
            'namespace' => '\Laravel\Passport\Http\Controllers',
            'middleware' => 'adminapi'
        ];
    }
    /**
     * @return array<string, mixed>
     */
    protected function getOauthAnonymousOptions()
    {
        return [
            'prefix' => url_join(config('admin.route.prefix'), 'oauth'),
            'namespace' => '\Laravel\Passport\Http\Controllers',
            // the rate limit of Passport's own token route ("throttle"), on this token URL too
            'middleware' => ['adminapi_anonymous', static::TOKEN_THROTTLE],
        ];
    }
    /**
     * @return array<string, mixed>
     */
    protected function getOauthWebOptions()
    {
        return [
            'prefix' => url_join(config('admin.route.prefix'), 'oauth'),
            'namespace' => '\Laravel\Passport\Http\Controllers',
            'middleware' => ['adminweb', 'adminapioauth'],
        ];
    }

    public function boot()
    {
        parent::boot();

        // the token URLs: a count of their own for a site and an address (an IPv6 address as its /64).
        // The site is the host of its URL (APP_URL): sites that share a cache are counted apart.
        \Illuminate\Support\Facades\RateLimiter::for(static::TOKEN_LIMITER, function (\Illuminate\Http\Request $request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by(static::tokenLimiterKey($request));
        });

        // The grants of Exment are added when the authorization server is made (a request for a
        // token), not here. Making it here read the keys of OAuth and needed APP_KEY on every
        // request and every artisan command: with Passport 13, a site with the API on and a key
        // missing (moved to another server, storage made again) could not run any command,
        // passport:keys and key:generate among them.
        $this->app->afterResolving(AuthorizationServer::class, function (AuthorizationServer $server) {
            $this->enableExmentGrants($server);
        });
        if ($this->app->resolved(AuthorizationServer::class)) {
            $this->enableExmentGrants($this->app->make(AuthorizationServer::class));
        }

        // Passport's own token route (POST oauth/token): the middleware of Exment's token route too
        $this->app->booted(function () {
            static::addMiddlewareToPassportTokenRoute();
        });
    }

    /**
     * The path of Passport's own token route ("oauth/token").
     */
    public static function passportTokenPath(): string
    {
        return trim(strval(config('passport.path', 'oauth')), '/') . '/token';
    }

    /**
     * Add the middleware of Exment's token route to Passport's own one (registered by Passport
     * with "throttle" only). Nothing else of the route changes. Not when the routes are cached
     * (they were cached with it) or when Exment's route is at the same URL (no prefix).
     *
     * @return \Illuminate\Routing\Route|null the route of Passport, when it is there
     */
    public static function addMiddlewareToPassportTokenRoute()
    {
        $routes = app('router')->getRoutes();
        if (!$routes instanceof \Illuminate\Routing\RouteCollection) {
            return null;
        }
        $path = static::passportTokenPath();
        foreach ($routes->getRoutes() as $route) {
            if (trim($route->uri(), '/') !== $path || !in_array('POST', $route->methods(), true)) {
                continue;
            }
            if (ltrim($route->getActionName(), '\\') !== \Laravel\Passport\Http\Controllers\AccessTokenController::class . '@issueToken') {
                continue;
            }
            if (!in_array(static::PASSPORT_TOKEN_MIDDLEWARE, $route->middleware(), true)) {
                $route->middleware(static::PASSPORT_TOKEN_MIDDLEWARE);
            }
            return $route;
        }
        return null;
    }

    /**
     * The key of the rate limit of the token URLs: the site (the host of APP_URL, not of the
     * request) and the address.
     */
    public static function tokenLimiterKey(\Illuminate\Http\Request $request): string
    {
        return static::tokenLimiterSite() . '|' . \Exceedone\Exment\Services\IpAddress::limiterKey($request->ip());
    }

    /**
     * The site in the key of the rate limit of the token URLs: the host of APP_URL in lower case,
     * "site" when it has none.
     */
    public static function tokenLimiterSite(): string
    {
        $host = parse_url(strval(config('app.url')), PHP_URL_HOST);
        return is_string($host) && $host !== '' ? strtolower($host) : 'site';
    }

    /**
     * The grants of Exment (the API key, the password with Exment's login) on the server.
     */
    protected function enableExmentGrants(AuthorizationServer $server): void
    {
        if (!canConnection() || !hasTable(SystemTableName::SYSTEM) || !System::api_available()) {
            return;
        }
        $server->enableGrantType(
            $this->makeApiKeyGrant(),
            // @phpstan-ignore-next-line
            Passport::tokensExpireIn()
        );
        $server->enableGrantType(
            $this->makePasswordGrant(),
            // @phpstan-ignore-next-line
            Passport::tokensExpireIn()
        );
    }

    /**
     * @return ApiKeyGrant
     */
    protected function makeApiKeyGrant()
    {
        $grant = new ApiKeyGrant(
            $this->app->make(RefreshTokenRepository::class)
        );

        // @phpstan-ignore-next-line
        $grant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());

        return $grant;
    }

    /**
     * @return PasswordGrant
     */
    protected function makePasswordGrant()
    {
        $grant = new PasswordGrant(
            $this->app->make(Bridge\UserRepository::class),
            $this->app->make(Bridge\RefreshTokenRepository::class)
        );

        // @phpstan-ignore-next-line
        $grant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());

        return $grant;
    }
}
