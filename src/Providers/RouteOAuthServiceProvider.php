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
use Exceedone\Exment\Services\Site\RoutePrefixes;

class RouteOAuthServiceProvider extends ServiceProvider
{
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
        // Passport 13 no longer registers its "passport" view namespace nor renders the consent
        // screen by itself: register Exment's view (the published copy wins) and tell Passport to use it.
        \Illuminate\Support\Facades\View::addNamespace('passport', [
            resource_path('views/vendor/passport'),
            __DIR__ . '/../../resources/views/vendor/passport',
        ]);
        Passport::authorizationView('passport::authorize');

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

        // the API elsewhere (EXMENT_API_ROUTE_PREFIX): "<api>/oauth/authorize" (beside
        // "<api>/oauth/token") goes to the consent screen under the app prefix, with its query
        if (RoutePrefixes::apiSeparated()) {
            Route::get(url_join(RoutePrefixes::apiPrefix(), 'oauth', 'authorize'), [\Exceedone\Exment\Controllers\TopController::class, 'oauthAuthorize']);
        }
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

        // v7 (Passport 12) also answered "/oauth/token" without the prefix (Passport's own route,
        // with its "throttle"); 8.0 stops Passport's own routes (ExmentServiceProvider), and the
        // API clients of a site with a prefix that called that URL got a 404 after the update.
        // Only this one comes back, with the same middleware as "<api>/oauth/token" (the IP
        // filter, the maintenance, the log, the rate limit). The other routes of Passport under
        // "/oauth" (authorize, tokens, clients, ...) did not work with the login of Exment in v7
        // and are not registered.
        if (RoutePrefixes::hasLegacyOAuthTokenPath()) {
            $options = $this->getOauthAnonymousOptions();
            $options['prefix'] = 'oauth';
            Route::group($options, function ($router) {
                $router->post('/token', [
                    'uses' => 'AccessTokenController@issueToken',
                ]);
            });
        }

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
            // the API's own prefix (EXMENT_API_ROUTE_PREFIX, ISS03105): the app prefix when not set
            'prefix' => url_join(RoutePrefixes::apiPrefix(), 'oauth'),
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
            'prefix' => url_join(RoutePrefixes::apiPrefix(), 'oauth'),
            'namespace' => '\Laravel\Passport\Http\Controllers',
            // the rate limit of v7's "/oauth/token" (Passport's "throttle"), on every token URL
            'middleware' => ['adminapi_anonymous', static::TOKEN_THROTTLE],
        ];
    }
    /**
     * @return array<string, mixed>
     */
    protected function getOauthWebOptions()
    {
        return [
            // with the login of the screens: the cookie of the session has the path of the app
            // prefix (exment-admin-core Session), so these stay under it even when the API is
            // elsewhere (EXMENT_API_ROUTE_PREFIX); forAuthorization() sends the API's place here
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
            Passport::tokensExpireIn()
        );
        $server->enableGrantType(
            $this->makePasswordGrant(),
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

        $grant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());

        return $grant;
    }
}
