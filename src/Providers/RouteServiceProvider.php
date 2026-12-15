<?php

namespace Exceedone\Exment\Providers;

use Illuminate\Support\Facades\Route;
use Exceedone\Exment\Providers\ExmentRouteServiceProvider as ServiceProvider;
use Illuminate\Routing\Router;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\SystemTableName;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Exceedone\Exment\Services\ApiRateRaises;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * This namespace is applied to your controller routes.
     *
     * In addition, it is set as the URL generator's root namespace.
     *
     * @var string
     */
    protected $namespace = 'Exceedone\Exment\Controllers';

    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            $rate_limit = ApiRateRaises::base();
            // too many: the answer as before, and an MCP call is kept in the MCP log (ISS02915)
            $tooMany = function (?int $userId, string $kind = 'user') {
                return function (Request $request, array $headers) use ($userId, $kind) {
                    ApiRateRaises::countRefused($kind);
                    return \Exceedone\Exment\Services\LogManagement\McpLogs::throttled($request, $userId, $headers);
                };
            };
            // the whole site (ISS00441): all its users and keys together, never over the ceiling of a SaaS
            $siteLimit = ApiRateRaises::siteLimit();
            $site = isset($siteLimit) ? [Limit::perMinute($siteLimit)->by('site:' . \Exceedone\Exment\Services\UserApiKeys::siteHash())->response($tooMany(null, 'site'))] : [];
            // the writes of each user or key (ISS00441), besides all its calls
            $writeLimit = ApiRateRaises::isWrite($request->method()) ? ApiRateRaises::writeLimit() : null;
            $write = function (string $who, ?int $userId) use ($writeLimit, $tooMany) {
                return isset($writeLimit) ? [Limit::perMinute($writeLimit)->by('write:' . \Exceedone\Exment\Services\UserApiKeys::siteHash() . ':' . $who)->response($tooMany($userId, 'write'))] : [];
            };
            // an API key of a user: not through the OAuth guard (Passport empties the Authorization
            // header of a bearer that is not its token, and the key would never sign in after it)
            $bearer = $request->bearerToken();
            if (\Exceedone\Exment\Services\UserApiKeys::looksLikeKey($bearer)) {
                // a temporary raise of the user of the key (ISS00442)
                $per_minute = ApiRateRaises::perMinute($rate_limit, ApiRateRaises::userOfApiKey((string)$bearer));
                // by the IP (a new random key each time, or many keys, do not get more) and by the key
                // the writes first: a write refused by its limit is not counted by the others
                return array_merge($write('apikey:' . hash('sha256', (string)$bearer), null), [
                    Limit::perMinute($per_minute)->by('apikey-ip:' . \Exceedone\Exment\Services\UserApiKeys::siteHash() . ':' . \Exceedone\Exment\Services\IpAddress::limiterKey($request->ip()))->response($tooMany(null)),
                    Limit::perMinute($per_minute)->by(\Exceedone\Exment\Services\UserApiKeys::limiterKey((string)$bearer))->response($tooMany(null)),
                ], $site);
            }
            $login_user = \Exment::user()?? \Auth::guard(Define::AUTHENTICATE_KEY_API)->user();
            // a temporary raise of the user or of the API client of the token (ISS00442)
            $token = $login_user instanceof \Exceedone\Exment\Model\LoginUser ? $login_user->token() : null;
            $client_id = static::clientIdOfToken($token);
            $per_minute = ApiRateRaises::perMinute($rate_limit, $login_user?->base_user_id, $client_id);
            // by the site too: the same user id or IP on another tenant has its own count
            $user = Limit::perMinute($per_minute)->by(\Exceedone\Exment\Services\UserApiKeys::siteHash() . ':' . ($login_user?->base_user_id ?: \Exceedone\Exment\Services\IpAddress::limiterKey($request->ip())))
                ->response($tooMany(isset($login_user->base_user_id) ? intval($login_user->base_user_id) : null));
            $writes = $write(strval($login_user?->base_user_id ?: \Exceedone\Exment\Services\IpAddress::limiterKey($request->ip())), isset($login_user->base_user_id) ? intval($login_user->base_user_id) : null);
            return count($site) + count($writes) > 0 ? array_merge($writes, [$user], $site) : $user;
        });
    }
    /**
     * The API client of the access token of a request. Passport 13 gives an AccessToken (the
     * claims of the bearer token: oauth_client_id), Passport 12 and before the Token model
     * (client_id); a TransientToken (the cookie of the screens) and an API key of a user have none.
     * Read from the claims: AccessToken::__get() would read the token row for a key it lacks.
     *
     * @param mixed $token
     * @return string|null
     */
    public static function clientIdOfToken($token): ?string
    {
        if ($token instanceof \Laravel\Passport\AccessToken) {
            $client_id = $token->toArray()['oauth_client_id'] ?? null;
        } elseif ($token instanceof \Laravel\Passport\Token) {
            $client_id = $token->client_id;
        } else {
            return null;
        }
        return is_nullorempty($client_id) ? null : strval($client_id);
    }

    /**
     * Define the routes for the application.
     *
     * @return void
     */
    public function map()
    {
        $this->mapExmentBackupRunStateRoute();
        $this->mapExmentWebRotes();
        $this->mapExmentAnonymousWebRotes();
        $this->mapExmentFileServerDavRoute();
        $this->mapExmentLineWebhookRoute();
        $this->mapExmentLineLinkRoute();
        $this->mapExmentSafetyCheckRoute();
        $this->mapExmentSafetyAnswerRoute();
        $this->mapExmentInstallWebRotes();
        $this->mapExmentApiRotes();
        $this->mapExmentAnonymousApiRotes();
        $this->mapLegacyAdminRedirect();
    }

    /**
     * A site without the admin prefix: the old "/admin/..." links go to the
     * same page without "/admin" (GET only). Registered last, so every route
     * of the site comes first.
     *
     * @return void
     */
    public function mapLegacyAdminRedirect()
    {
        if (!\Exceedone\Exment\Services\LegacyAdminRedirect::enabled()) {
            return;
        }
        Route::get(\Exceedone\Exment\Services\LegacyAdminRedirect::SEGMENT . '/{legacy_admin_path?}', \Exceedone\Exment\Controllers\LegacyAdminRedirectController::class)
            ->where('legacy_admin_path', '.*')
            ->middleware('web')
            ->name('exment.legacy_admin_redirect');
    }

    /**
     * The state of a restore while the site is in maintenance (ISS02943): no session, no login,
     * no database (the restore replaces it); the token of the run instead.
     *
     * @return void
     */
    protected function mapExmentBackupRunStateRoute()
    {
        Route::get(url_join(config('admin.route.prefix'), 'backup/runs/{uuid}/state'), [\Exceedone\Exment\Controllers\BackupRunStateController::class, 'show'])
            ->where('uuid', '[0-9a-f\-]{36}')
            ->name('exment.backup_run_state');
    }

    /**
     * @return void
     */
    /**
     * The file server in WebDAV (ISS02981): every method of WebDAV to one action, which signs in
     * by Basic authentication (an app password) and gives the request to Sabre. No session, no CSRF
     * token (a WebDAV client has none); the filter of the addresses of the API and the maintenance.
     *
     * @return void
     */
    protected function mapExmentFileServerDavRoute()
    {
        Route::group([
            'prefix' => config('admin.route.prefix'),
            'namespace' => $this->namespace,
            'middleware' => ['admin.api-ipfilter', 'exment.maintenance:api'],
        ], function (Router $router) {
            $methods = ['GET', 'HEAD', 'OPTIONS', 'PROPFIND', 'PROPPATCH', 'PUT', 'DELETE', 'MKCOL', 'COPY', 'MOVE', 'LOCK', 'UNLOCK'];
            $router->match($methods, 'dav/{path?}', 'FileServerDavController@handle')->where('path', '.*')->name('exment.file_server_dav');
        });
    }

    /**
     * @return void
     */
    protected function mapExmentLineWebhookRoute()
    {
        Route::group([
            'prefix'    => config('admin.route.prefix'),
            'namespace' => $this->namespace,
            // maintenance mode: from outside, as the public forms
            'middleware' => ['exment.maintenance:public'],
        ], function (Router $router) {
            $router->post('line/webhook', 'LineWebhookController@handle')->name('exment.line_webhook');
        });
    }

    /**
     * @return void
     */
    protected function mapExmentLineLinkRoute()
    {
        Route::group([
            'prefix'     => config('admin.route.prefix'),
            'namespace'  => $this->namespace,
            'middleware' => ['adminweb', 'admin'],
        ], function (Router $router) {
            $router->get('line/link', 'LineLinkController@index')->name('exment.line_link');
            $router->post('line/link/generate', 'LineLinkController@generate')->name('exment.line_link_generate');
            $router->post('line/link/unlink', 'LineLinkController@unlink')->name('exment.line_link_unlink');
        });
    }

    /**
     * @return void
     */
    protected function mapExmentSafetyCheckRoute()
    {
        Route::group([
            'prefix'     => config('admin.route.prefix'),
            'namespace'  => $this->namespace,
            'middleware' => ['adminweb', 'admin'],
        ], function (Router $router) {
            $router->get('safety_check', 'SafetyCheckController@index')->name('exment.safety_check');
            $router->post('safety_check/send', 'SafetyCheckController@send')->name('exment.safety_check_send');
            $router->post('safety_check/{id}/resend', 'SafetyCheckController@resend')->name('exment.safety_check_resend');
            $router->post('safety_check/{id}/close', 'SafetyCheckController@close')->name('exment.safety_check_close');
        });
    }

    /**
     * @return void
     */
    protected function mapExmentSafetyAnswerRoute()
    {
        Route::group([
            'prefix'     => config('admin.route.prefix'),
            'namespace'  => $this->namespace,
            'middleware' => [
                'adminweb',
                // maintenance mode: from outside (a link in a mail), as the public forms
                'exment.maintenance:public',
                'admin.browser',
                'admin.initialize',
                'admin.login',
                'admin.morph',
                'admin.bootstrap2',
                'admin.pjax',
                'admin.log',
                'admin.bootstrap',
                'admin.session',
            ],
        ], function (Router $router) {
            $router->get('safety/answer', 'SafetyCheckAnswerController@form')->name('exment.safety_answer');
            $router->post('safety/answer', 'SafetyCheckAnswerController@submit')->name('exment.safety_answer_submit');
        });
    }

    /**
     * Web web routes
     * @return void
     */
    protected function mapExmentWebRotes()
    {
        Route::group([
            'prefix'        => config('admin.route.prefix'),
            'namespace'     => $this->namespace,
            'middleware'    => ['adminweb', 'admin'],
        ], function (Router $router) {
            $router->get('/', 'DashboardController@home');

            // When prefix is empty the admin lives at "/", which conflicts with
            // routes/web.php's default welcome route. That file is loaded via
            // Application::booting() — before service providers boot — so its
            // Route::get('/') is registered first. We re-register this route
            // inside app()->booted() (after ALL providers boot) so it is the
            // last write to the route collection's associative-array slot for
            // GET "/", guaranteeing the admin dashboard wins the match.
            if (empty(config('admin.route.prefix'))) {
                $namespace = $this->namespace;
                app()->booted(function () use ($namespace) {
                    Route::middleware(['adminweb', 'admin'])
                        ->namespace($namespace)
                        ->get('/', 'Exceedone\Exment\Controllers\DashboardController@home');
                });
            } elseif (\Exceedone\Exment\Services\Site\RoutePrefixes::layersChosen()) {
                // the three layers (ISS03105): a site whose screens have a prefix and that took the
                // layers (a new install, "/app") sends "/" on to them, after the welcome route of
                // routes/web.php as above. A site of today (no EXMENT_MANAGE_ROUTE_PREFIX) keeps its "/".
                app()->booted(function () {
                    Route::get('/', [\Exceedone\Exment\Controllers\TopController::class, 'home']);
                });
            }
            $router->get('dashboardbox/html/{suuid}', 'DashboardBoxController@getHtml');
            $router->post('dashboardbox/chart_state/{suuid}', 'DashboardBoxController@chartState');
            $router->post('dashboardbox/chart_color/{suuid}', 'DashboardBoxController@chartColor');
            $router->delete('dashboardbox/delete/{suuid}', 'DashboardBoxController@delete');
            // linkage endpoints sit above the resource routes so `{id}` (show) cannot swallow them
            $router->get('dashboard/filter_bar_columns', 'DashboardController@filterBarColumns');
            $router->get('dashboard/filter_bar_values', 'DashboardController@filterBarValues');
            $router->resource('dashboard', 'DashboardController');
            $router->get("dashboardbox/table_views/{dashboard_type}", 'DashboardBoxController@tableViews');
            $router->get("dashboardbox/chart_axis/{axis_type}", 'DashboardBoxController@chartAxis');
            $router->get("dashboardbox/chart_filter_columns", 'DashboardBoxController@chartFilterColumns');
            $router->get("dashboard/{id}/shareClick", 'DashboardController@shareClick');
            $router->post("dashboard/{id}/sendShares", 'DashboardController@sendShares');
            $router->resource('dashboardbox', 'DashboardBoxController');

            $router->resource('auth/logs', 'LogController', ['except' => ['create', 'edit']]);
            $router->post('auth/logs/setting', 'LogController@postSetting');
            // a path of its own: exment-admin-core registers "auth/menu/{menu}" first, which would take "arrange" for an id
            $router->get('auth/menu_arrange', 'MenuController@arrange');
            $router->post('auth/menu_arrange', 'MenuController@arrangeRun');
            $router->post('auth/menu_arrange/restore', 'MenuController@arrangeRestore');
            $router->resource('auth/menu', 'MenuController', ['except' => ['create']]);
            $router->put('auth/setting/filedelete', 'AuthController@filedelete');
            $router->get('auth/setting', 'AuthController@getSetting');
            $router->put('auth/setting', 'AuthController@putSetting');
            // the browsers remembered for the 2-step verification: cleared by the user
            $router->post('auth/setting/2factor-devices/clear', 'AuthController@clear2factorDevices');
            // the language from the user menu (ISS02835)
            $router->post('auth/setting/locale', 'AuthController@postLocale');
            // the API keys of the users (ISS00437): of the login user, and of the site
            $router->get('auth/api_keys', 'UserApiKeyController@index');
            // "My insights": the user's own numbers (ISS02964)
            $router->get('auth/insights', 'MyInsightsController@index');
            $router->post('auth/api_keys', 'UserApiKeyController@store');
            $router->post('auth/api_keys/{id}/revoke', 'UserApiKeyController@revoke')->where('id', '[0-9]+');
            $router->get('api_keys', 'UserApiKeyController@adminIndex');
            $router->post('api_keys/{id}/revoke', 'UserApiKeyController@adminRevoke')->where('id', '[0-9]+');
            $router->post('api_keys/user/{userId}/revoke', 'UserApiKeyController@adminRevokeUser')->where('userId', '[0-9]+');

            $router->get('system', 'SystemController@index');
            $router->post('system', 'SystemController@post');
            $router->put('system/filedelete', 'SystemController@filedelete');
            $router->post('system/send_testmail', 'SystemController@sendTestMail');
            // the update waiting after the files were replaced, from the button of the dashboard
            $router->post('system/run_update', 'SystemController@runUpdate');

            // the settings once on the detail page of the system settings (#2157)
            $router->get('safety_check_setting', 'SafetyCheckSettingController@index');
            $router->post('safety_check_setting', 'SafetyCheckSettingController@post');
            $router->get('meili_setting', 'MeiliSettingController@index');
            $router->post('meili_setting', 'MeiliSettingController@post');
            // the state of the search: test the connection, build the index (ISS02836)
            $router->post('meili_setting/test', 'MeiliSettingController@test');
            $router->post('meili_setting/reindex', 'MeiliSettingController@reindex');
            $router->post('meili_setting/file-text-backfill', 'MeiliSettingController@fileTextBackfill');
            // mail with OAuth 2.0 (ISS02913)
            $router->get('mail_oauth_setting', 'MailOAuthSettingController@index');
            $router->post('mail_oauth_setting', 'MailOAuthSettingController@post');
            $router->get('mail_oauth_setting/google', 'MailOAuthSettingController@connectGoogle');
            $router->get('mail_oauth_setting/google/callback', 'MailOAuthSettingController@googleCallback');
            // the postal code, the company search and the invoice number check (Services\Lookup)
            $router->get('lookup_setting', 'LookupSettingController@index');
            $router->post('lookup_setting', 'LookupSettingController@post');
            $router->post('lookup_setting/import', 'LookupSettingController@import');
            // the issuer printed on the documents (forms without templates)
            $router->get('document_issuer', 'DocumentIssuerController@index');
            $router->post('document_issuer', 'DocumentIssuerController@post');
            // the layouts of the documents: the list, from a preset, the JSON, active or a draft
            $router->get('document_layout', 'DocumentLayoutController@index');
            $router->get('document_layout/create', 'DocumentLayoutController@create');
            $router->post('document_layout/create', 'DocumentLayoutController@store');
            $router->post('document_layout/sales_pack', 'DocumentLayoutController@salesPack');
            $router->get('document_layout/{id}/edit', 'DocumentLayoutController@edit')->where('id', '[0-9]+');
            $router->get('document_layout/{id}/preview', 'DocumentLayoutController@preview')->where('id', '[0-9]+');
            $router->post('document_layout/{id}', 'DocumentLayoutController@update')->where('id', '[0-9]+');
            $router->post('document_layout/{id}/activate', 'DocumentLayoutController@activate')->where('id', '[0-9]+');
            $router->post('document_layout/{id}/deactivate', 'DocumentLayoutController@deactivate')->where('id', '[0-9]+');
            $router->post('document_layout/{id}/delete', 'DocumentLayoutController@destroy')->where('id', '[0-9]+');

            // Tuning: what would make the site faster (ISS00414)
            $router->get('tuning', 'TuningController@index');
            $router->get('tuning/advice', 'TuningController@advice');
            $router->post('tuning/action', 'TuningController@action');
            // the security check (ISS02833)
            $router->get('security_check', 'SecurityCheckController@index');
            $router->post('security_check/fix', 'SecurityCheckController@fix');
            $router->get('security_check/item/{key}', 'SecurityCheckController@item')->where('key', '[a-z0-9_]+');
            // ISS02935: a small body with an URL, an IP address and a path, sent through what is in front
            $router->post('security_check/firewall', 'SecurityCheckController@firewall');
            // the scheduled jobs (ISS02832)
            $router->get('scheduled_jobs', 'ScheduledJobController@index');
            // the insights from the logs (ISS02964)
            $router->get('insights', 'InsightsController@index');
            $router->get('insights/export.csv', 'InsightsController@csv');
            $router->get('insights/security/{card}', 'InsightsController@securityCard')->where('card', '[a-z]+');
            // the log management (ISS02839)
            $router->get('log_management', 'LogManagementController@index');
            // the alerts of the logs (ISS00150)
            $router->get('log_alerts', 'LogAlertController@index');
            $router->post('log_alerts/settings', 'LogAlertController@settings');
            // the chain of the logs (ISS00150, stage 2)
            $router->get('log_integrity', 'LogIntegrityController@index');
            $router->post('log_integrity/verify', 'LogIntegrityController@verify');
            // the access by country (ISS00103)
            $router->get('country_filter', 'CountryFilterController@index');
            $router->post('country_filter', 'CountryFilterController@save');
            $router->post('country_filter/update', 'CountryFilterController@update');
            $router->post('log_management/setting', 'LogManagementController@postSetting');
            $router->get('log_management/logins.csv', 'LogManagementController@loginsCsv');
            $router->get('log_management/browser', 'BrowserLogController@index');
            $router->post('log_management/browser/setting', 'BrowserLogController@postSetting');
            // the log of the MCP calls (ISS02915)
            $router->get('log_management/mcp', 'McpLogController@index');
            // the reads and writes of the data, as sentences (ISS00150, stage 3)
            $router->get('log_management/data_access', 'DataAccessLogController@index');
            $router->get('log_management/data_access.csv', 'DataAccessLogController@csv');
            $router->post('log_management/mcp/setting', 'McpLogController@postSetting');
            $router->get('log_management/files/{name}', 'LogManagementController@file')->where('name', '[A-Za-z0-9._-]+');
            $router->get('log_management/archives/{kind}/{name}', 'LogManagementController@archive')->where(['kind' => '[a-z0-9_]+', 'name' => '[A-Za-z0-9._-]+']);
            // the IT audit report (ISS02840)
            $router->get('log_management/audit', 'AuditReportController@index');
            $router->get('log_management/audit.pdf', 'AuditReportController@pdf');
            $router->get('log_management/audit/{section}.csv', 'AuditReportController@csv')->where('section', '[a-z_]+');
            $router->get('log_management/audit/files/{id}', 'AuditReportController@file')->where('id', '[0-9]+');
            $router->get('log_management/audit/record', 'AuditReportController@record');
            $router->post('log_management/audit/verify', 'AuditReportController@verify');
            $router->post('log_management/audit/setting', 'AuditReportController@postSetting');
            $router->post('scheduled_jobs/run', 'ScheduledJobController@run');
            // the data archive (ISS02970)
            $router->get('data_archive', 'DataArchiveController@index');
            $router->post('data_archive/run', 'DataArchiveController@run');
            $router->post('data_archive/policies', 'DataArchiveController@policies');
            $router->post('data_archive/table_policy', 'DataArchiveController@tablePolicy');
            $router->post('data_archive/table_archive', 'DataArchiveController@tableArchive');
            $router->post('data_archive/{id}/restore', 'DataArchiveController@restore')->where('id', '[0-9]+');
            $router->post('data_archive/{id}/action', 'DataArchiveController@action')->where('id', '[0-9]+');
            // failed mails and queue
            $router->get('mail_queue', 'MailQueueController@index');
            $router->post('mail_queue/resend', 'MailQueueController@resend');
            $router->post('mail_queue/failed_jobs/retry', 'MailQueueController@retryJob');
            $router->post('mail_queue/failed_jobs/forget', 'MailQueueController@forgetJob');
            // the automations (ISS00165)
            $router->get('automations', 'AutomationController@index');
            $router->get('automations/create', 'AutomationController@create');
            $router->post('automations/destinations', 'AutomationController@putDestination');
            $router->post('automations/destinations/delete', 'AutomationController@removeDestination');
            $router->post('automations', 'AutomationController@store');
            $router->get('automations/{id}/edit', 'AutomationController@edit')->where('id', '[0-9]+');
            $router->post('automations/{id}/toggle', 'AutomationController@toggle')->where('id', '[0-9]+');
            $router->post('automations/{id}/delete', 'AutomationController@delete')->where('id', '[0-9]+');
            $router->post('automations/{id}/test', 'AutomationController@test')->where('id', '[0-9]+');
            $router->get('automations/{id}/runs', 'AutomationController@runs')->where('id', '[0-9]+');
            // temporary raises of the API rate limit (ISS00442)
            $router->get('api_rate_raises', 'ApiRateRaiseController@index');
            $router->post('api_rate_raises', 'ApiRateRaiseController@store');
            $router->post('api_rate_raises/{id}/delete', 'ApiRateRaiseController@delete');
            $router->post('api_rate_raises/fixed', 'ApiRateRaiseController@storeFixed');
            $router->post('api_rate_raises/fixed/{type}/{id}/delete', 'ApiRateRaiseController@deleteFixed')->where(['type' => 'user|client', 'id' => '[A-Za-z0-9-]+']);
            // the data sync (ISS00113)
            $router->get('guests', 'GuestController@index');
            // the periodic review of the permissions (ISS00151, stage 2)
            $router->get('access_reviews', 'AccessReviewController@index');
            // the approval of the changes of the settings (ISS03149): on the pages only (no route of the API)
            $router->get('change_sets', 'ChangeSetController@index');
            $router->post('change_sets/bulk', 'ChangeSetController@bulk');
            $router->post('change_sets/settings', 'ChangeSetController@settings');
            $router->get('change_sets/{id}', 'ChangeSetController@detail')->where('id', '[0-9]+');
            $router->post('change_sets/{id}/approve', 'ChangeSetController@approve')->where('id', '[0-9]+');
            $router->post('change_sets/{id}/reject', 'ChangeSetController@reject')->where('id', '[0-9]+');
            $router->post('change_sets/{id}/withdraw', 'ChangeSetController@withdraw')->where('id', '[0-9]+');
            $router->post('change_sets/{id}/undo', 'ChangeSetController@undo')->where('id', '[0-9]+');
            // the page of the contracts (ContractApp)
            $router->get('contracts', 'ContractAppController@index');
            // the page of the sales outlook (SalesApp)
            $router->get('sales_board', 'SalesAppController@index');
            // the page of the assets (AssetApp)
            $router->get('asset_board', 'AssetAppController@index');
            // the page of the people (HrApp)
            $router->get('hr_board', 'HrAppController@index');
            // the page of the expenses (ExpenseApp)
            $router->get('expense_board', 'ExpenseAppController@index');
            // the page of general affairs (GeneralApp)
            $router->get('general_board', 'GeneralAppController@index');
            $router->post('access_reviews/start', 'AccessReviewController@start');
            $router->post('access_reviews/settings', 'AccessReviewController@settings');
            $router->get('access_reviews/{id}', 'AccessReviewController@review');
            $router->get('access_reviews/{id}/export', 'AccessReviewController@export');
            $router->post('access_reviews/{id}/decide', 'AccessReviewController@decide');
            $router->post('access_reviews/{id}/close', 'AccessReviewController@close');
            $router->post('access_reviews/{id}/items/{item}/suspend', 'AccessReviewController@suspend');
            // the accounts not used and stopped (ISS00151)
            $router->get('account_inactivity', 'AccountInactivityController@index');
            $router->post('account_inactivity/settings', 'AccountInactivityController@settings');
            $router->post('account_inactivity/suspend', 'AccountInactivityController@suspend');
            $router->post('account_inactivity/{id}/restore', 'AccountInactivityController@restore');
            // the storage usage (ISS03075)
            $router->get('storage_usage', 'StorageUsageController@index');
            $router->post('storage_usage/clean', 'StorageUsageController@clean');
            // the thinning of the older versions of the attachments (ISS02982)
            $router->get('version_thinning', 'VersionThinningController@index');
            $router->post('version_thinning/settings', 'VersionThinningController@settings');
            $router->post('version_thinning/policies', 'VersionThinningController@policies');
            $router->post('version_thinning/stats', 'VersionThinningController@stats');
            $router->post('version_thinning/run', 'VersionThinningController@run');
            $router->post('version_thinning/restore', 'VersionThinningController@restore');
            $router->post('guests/invite', 'GuestController@invite');
            $router->post('guests/rules', 'GuestController@rules');
            $router->post('guests/invitations/{id}/revoke', 'GuestController@revoke');
            $router->post('guests/{id}/end', 'GuestController@end');
            $router->post('guests/{id}/extend', 'GuestController@extend');
            $router->post('guests/{id}/password-link', 'GuestController@passwordLink');
            $router->get('guests/switch/to-guest', 'GuestSwitchController@toGuestForm');
            $router->post('guests/switch/to-guest', 'GuestSwitchController@toGuest');
            $router->get('guests/{id}/switch/to-user', 'GuestSwitchController@toUserForm');
            $router->post('guests/{id}/switch/to-user', 'GuestSwitchController@toUser');
            $router->get('sync', 'SyncController@index');
            $router->get('sync/connections/create', 'SyncController@connection');
            $router->post('sync/connections', 'SyncController@saveConnection');
            $router->get('sync/connections/{id}/edit', 'SyncController@connection');
            $router->post('sync/connections/{id}', 'SyncController@saveConnection');
            $router->post('sync/connections/{id}/test', 'SyncController@testConnection');
            // OAuth 2.0 for the connectors that use it (SyncOAuth): one way for all of them
            $router->post('sync/connections/{id}/oauth', 'SyncController@oauthStart');
            $router->get('sync/oauth/callback/{connector}', 'SyncController@oauthCallback');
            $router->get('sync/mappings/create', 'SyncController@mapping');
            $router->post('sync/mappings', 'SyncController@saveMapping');
            $router->get('sync/mappings/{id}/edit', 'SyncController@mapping');
            $router->post('sync/mappings/{id}', 'SyncController@saveMapping');
            $router->post('sync/mappings/{id}/run', 'SyncController@run');
            $router->post('sync/mappings/{id}/reviews', 'SyncController@saveReviews');
            $router->get('sync/mappings/{id}/export/{record}', 'SyncController@export');
            $router->post('sync/mappings/{id}/export/{record}', 'SyncController@export');
            $router->get('sync/mappings/{id}/links', 'SyncController@links');
            $router->get('sync/runs/{id}', 'SyncController@showRun');
            // the trash: the deleted rows of all the tables (ISS00334)
            $router->get('trash', 'TrashController@index');
            $router->post('trash/restore', 'TrashController@restore');
            $router->post('trash/delete', 'TrashController@delete');
            // the site design (ISS03011): Appearance
            $router->get('appearance', 'AppearanceController@index');
            $router->post('appearance/theme', 'AppearanceController@theme');
            $router->post('appearance/design', 'AppearanceController@design');
            $router->post('appearance/settings', 'AppearanceController@settings');
            $router->get('appearance/child/{name}', 'AppearanceController@child')->where('name', '[A-Za-z0-9_-]+');
            $router->get('maintenance', 'MaintenanceController@index');
            $router->post('maintenance', 'MaintenanceController@store');
            $router->post('maintenance/start', 'MaintenanceController@start');
            $router->post('maintenance/end', 'MaintenanceController@end');

            // The preset library: what the pickers on the column and view
            // screens offer, managed as one list.
            $this->setResouce($router, 'cell_style_preset', 'CellStylePresetSettingController');

            // Studio: the screens of the site on one page (ISS00231 phase 1)
            $router->get('feature', 'FeatureController@index');
            $router->post('feature', 'FeatureController@store');
            $router->post('feature/notices_known', 'FeatureController@noticesKnown');
            // the design document of the site (SiteSpec)
            $router->get('site_spec', 'SiteSpecController@index');
            $router->post('site_spec/download', 'SiteSpecController@download');
            // the AI workers (BYO AI); the stop of all of them, or of one (AiGuard)
            $router->post('ai_agents/stop_all', 'AiAgentController@stopAll');
            $router->post('ai_agents/resume_all', 'AiAgentController@resumeAll');
            $router->post('ai_agents/{id}/stop', 'AiAgentController@stop')->where('id', '[0-9]+');
            $router->post('ai_agents/{id}/resume', 'AiAgentController@resume')->where('id', '[0-9]+');
            $this->setResouce($router, 'ai_agents', 'AiAgentController');
            // the works of the AI workers (BYO AI): the system administrators and Audit
            $router->get('ai_agent_runs', 'AiAgentRunController@index');
            $router->get('ai_agent_runs/{id}', 'AiAgentRunController@show')->where('id', '[0-9]+');
            // the guard of BYO AI: the AI apps and models allowed (AiGuard)
            $router->get('ai_guard', 'AiGuardController@index');
            $router->get('ai_usage/export.csv', 'AiUsageController@export');
            $router->get('ai_usage', 'AiUsageController@index');
            // the records of the calls of BYO AI (who, when, which feature, the model, the tokens, the cost; never the data)
            $router->get('ai_usage/records.csv', 'ByoAiRecordController@export');
            $router->get('ai_usage/records', 'ByoAiRecordController@index');
            $router->post('ai_guard', 'AiGuardController@post');
            // the masking of the texts given to an AI (BYO AI)
            $router->get('ai_masking', 'AiMaskingController@index');
            $router->post('ai_masking', 'AiMaskingController@post');
            // a pack: bring it up to date, or undo its last update
            $router->post('feature/pack/{key}/update', 'FeatureController@packUpdate');
            $router->post('feature/pack/{key}/undo', 'FeatureController@packUndo');
            $router->post('feature/mcp/undo', 'FeatureController@mcpUndo');
            $router->post('feature/bundled/{uuid}/{action}', 'FeatureController@bundled')->where('action', 'install|rollback');
            $router->post('feature/bundled_upload', 'FeatureController@bundledUpload');
            $router->get('studio', 'StudioController@index');
            $router->get('studio/create', 'StudioController@create');
            $router->post('studio', 'StudioController@store');
            $router->post('studio/sheet', 'StudioController@readSheet');
            $router->get('studio/screens/{id}/edit', 'StudioController@edit');
            $router->post('studio/screens/{id}', 'StudioController@update');
            // the phone app of the Studio (PWA)
            $router->get('app', 'StudioAppController@index');
            $router->get('app/manifest.webmanifest', 'StudioAppController@manifest');
            $router->get('app/sw.js', 'StudioAppController@serviceWorker');
            $router->get('app/code', 'StudioAppController@code');
            // File server: workspaces, folders and files (ISS00293)
            $router->get('file_server', 'FileServerController@index');
            $router->get('file_server/create', 'FileServerController@create');
            $router->post('file_server', 'FileServerController@store');
            $router->get('file_server/search', 'FileServerMetaController@search');
            $router->get('file_server/data_lookup', 'FileServerMetaController@dataLookup');
            $router->get('file_server/picker', 'FileServerController@picker')->middleware('throttle:120,1');
            $router->group(['prefix' => 'file_server/{workspace}', 'where' => ['workspace' => '[0-9]+']], function (Router $router) {
                $router->get('/', 'FileServerController@folder');
                $router->get('folder/{node}', 'FileServerController@folder')->where('node', '[0-9]+');
                $router->get('settings', 'FileServerController@settings');
                $router->post('settings', 'FileServerController@updateSettings');
                $router->delete('/', 'FileServerController@destroyWorkspace');
                $router->get('trash', 'FileServerController@trash');
                $router->post('folders', 'FileServerController@createFolder');
                $router->post('text_files', 'FileServerController@createTextFile');
                $router->post('upload', 'FileServerController@upload');
                $router->post('upload/init', 'FileServerController@uploadInit');
                $router->get('upload/{session}', 'FileServerController@uploadStatus');
                $router->post('upload/{session}/chunk', 'FileServerController@uploadChunk');
                $router->post('upload/{session}/complete', 'FileServerController@uploadComplete');
                $router->delete('upload/{session}', 'FileServerController@uploadCancel');
                $router->post('download', 'FileServerController@downloadZip');
                $router->get('folders.json', 'FileServerController@folderTree');
                $router->post('metadata_fields', 'FileServerMetaController@saveFields');
                $router->get('audit', 'FileServerGovernanceController@audit');
                $router->get('approvals', 'FileServerGovernanceController@approvals');
                $router->post('follow', 'FileServerGovernanceController@follow');
                $router->group(['prefix' => 'nodes/{node}', 'where' => ['node' => '[0-9]+']], function (Router $router) {
                    $router->get('/', 'FileServerController@showNode');
                    $router->get('info', 'FileServerController@info');
                    $router->get('download', 'FileServerController@download');
                    $router->get('content', 'FileServerController@content');
                    $router->get('thumbnail', 'FileServerController@thumbnail');
                    $router->post('rendition', 'FileServerController@previewNow');
                    $router->post('rename', 'FileServerController@rename');
                    $router->post('move', 'FileServerController@move');
                    $router->post('copy', 'FileServerController@copy');
                    $router->post('trash', 'FileServerController@trashNode');
                    $router->post('restore', 'FileServerController@restore');
                    $router->post('purge', 'FileServerController@purge');
                    $router->post('favorite', 'FileServerController@favorite');
                    $router->post('version', 'FileServerController@uploadVersion');
                    $router->get('edit', 'FileServerController@editText');
                    $router->post('text', 'FileServerController@saveText');
                    // the preview is asked while typing: limited for each user
                    $router->post('markdown', 'FileServerController@markdownPreview')->middleware(\Illuminate\Routing\Middleware\ThrottleRequests::class . ':120,1');
                    $router->post('versions/{version}/restore', 'FileServerController@restoreVersion')->where('version', '[0-9]+');
                    $router->post('versions/{version}/keep', 'FileServerController@keepVersion')->where('version', '[0-9]+');
                    $router->post('preview', 'FileServerController@makePreview');
                    $router->post('checkout', 'FileServerController@checkout');
                    $router->post('checkin', 'FileServerController@checkin');
                    $router->post('discard_checkout', 'FileServerController@discardCheckout');
                    $router->post('permissions', 'FileServerController@updatePermissions');
                    $router->post('links', 'FileServerController@createLink');
                    $router->post('links/{link}/revoke', 'FileServerController@revokeLink')->where('link', '[0-9]+');
                    $router->post('metadata', 'FileServerMetaController@saveValues');
                    $router->post('data_links', 'FileServerMetaController@addDataLink');
                    $router->post('data_links/{link}/remove', 'FileServerMetaController@removeDataLink')->where('link', '[0-9]+');
                    $router->post('approve', 'FileServerGovernanceController@approve');
                    $router->post('reject', 'FileServerGovernanceController@reject');
                    $router->post('rules', 'FileServerGovernanceController@rules');
                    $router->post('follow', 'FileServerGovernanceController@follow');
                    $router->post('comments', 'FileServerGovernanceController@addComment');
                    $router->post('comments/{comment}/delete', 'FileServerGovernanceController@deleteComment')->where('comment', '[0-9]+');
                });
            });
            // the pages of the folders and files at their paths (ISS02815): after all the others
            $router->get('file_server/{path}', 'FileServerController@path')->where('path', '.+');

            $router->get('template', 'TemplateController@index');
            $router->post('template/import', 'TemplateController@import');
            $router->post('template/export', 'TemplateController@export');
            $router->post('template/plugins', 'TemplateController@plugins');
            $router->get('template/import', 'TemplateController@redirectIndex');
            $router->get('template/export', 'TemplateController@redirectIndex');

            $router->get("workflow/beginning", 'WorkflowController@beginningForm');
            $router->post("workflow/beginning", 'WorkflowController@beginningPost');
            $router->get('workflow/{workflow_id}/notify/notify_action_target', 'WorkflowNotifyController@notify_action_target');
            $this->setResouce($router, 'workflow/{workflow_id}/notify', 'WorkflowNotifyController');

            $router->post('notify/notifytrigger_template', 'NotifyController@getNotifyTriggerTemplate');
            $router->get('notify/{tableKey}/notify_action_target', 'CustomNotifyController@notify_action_target');
            $router->get('notify', 'NotifyController@index');

            // the chatbot (ISS03119): its page, a question, and its answer
            $router->get('byo_ai_chat', 'ByoAiChatController@index');
            $router->post('byo_ai_chat', 'ByoAiChatController@ask');
            $router->get('byo_ai_chat/{requestId}', 'ByoAiChatController@status')->where('requestId', '[A-Za-z0-9\-]{1,100}');

            $router->post("notify_navbar/batchAll/{type}", 'NotifyNavbarController@batchAll');
            $router->resource('notify_navbar', 'NotifyNavbarController', ['except' => ['edit']]);
            $router->get("notify_navbar/rowdetail/{id}", 'NotifyNavbarController@redirectTargetData');
            $router->post("notify_navbar/rowcheck/{id}", 'NotifyNavbarController@rowCheck');

            // Feature 1 (part A): user's un-actioned workflow tasks across all tables
            $router->get("workflow_task", 'WorkflowTaskController@index');
            $router->get("workflow_task/read", 'WorkflowTaskController@read');
            $router->post("workflow_task/readAll", 'WorkflowTaskController@readAll');
            $router->post("workflow_task/unreadAll", 'WorkflowTaskController@unreadAll');
            $router->post("workflow_task/rowCheck", 'WorkflowTaskController@rowCheck');
            // takes tasks off the user's own list; the records themselves are never deleted
            $router->post("workflow_task/rowDelete", 'WorkflowTaskController@rowDelete');
            // and puts them back (the 削除済み filter of the list)
            $router->post("workflow_task/rowRestore", 'WorkflowTaskController@rowRestore');

            $router->post('login_setting/{id}/activate', 'LoginSettingController@activate')->name('exment.login_activate');
            $router->post('login_setting/{id}/deactivate', 'LoginSettingController@deactivate')->name('exment.login_deactivate');
            $router->get('login_setting/{id}/testModal', 'LoginSettingController@loginTestModal')->name('exment.logintest_modal');
            $router->post('login_setting/{id}/testForm', 'LoginSettingController@loginTestForm')->name('exment.logintest_form');
            $router->get('login_setting/{id}/testSso', 'LoginSettingController@loginTestSso')->name('exment.logintest_sso');
            $router->get('login_setting/{id}/testcallback', 'LoginSettingController@loginTestCallback')->name('exment.logintest_callback');
            $router->post('login_setting/{id}/testcallback', 'LoginSettingController@loginTestCallback')->name('exment.logintest_acs');
            $router->post('login_setting/2factor-verify', 'LoginSettingController@auth_2factor_verify')->name('exment.2factor_verify');
            $router->post('login_setting/2factor', 'LoginSettingController@post2factor')->name('exment.post2factor');
            $router->post('login_setting/postglobal', 'LoginSettingController@postGlobal')->name('exment.postglobal');
            $router->get("login_setting/loginOptionHtml", 'LoginSettingController@loginOptionHtml');

            $router->get('plugin/edit_code/{id}/getTree', 'PluginCodeController@getTreeData');
            $router->get('plugin/edit_code/{id}/selectFile', 'PluginCodeController@getFileEditForm');
            $router->post('plugin/edit_code/{id}/fileupload', 'PluginCodeController@fileupload');
            $router->get('plugin/edit_code/{id}', 'PluginCodeController@edit');
            $router->post('plugin/edit_code/{id}', 'PluginCodeController@store');
            $router->delete('plugin/edit_code/{id}', 'PluginCodeController@delete');
            $router->get('plugin/{id}/executeBatch', 'PluginController@executeBatch');

            $router->get('table/menuModal/{id}', 'CustomTableController@menuModal');
            $router->get('table/{id}/copyModal', 'CustomTableController@copyModal');
            $router->post('table/{id}/copy', 'CustomTableController@copyTable');
            $router->post('table/{id}/qrcode_activate', 'CustomTableController@qrcodeActivate')->name('exment.qrcode_activate');
            $router->post('table/{id}/qrcode_deactivate', 'CustomTableController@qrcodeDeactivate')->name('exment.qrcode_deactivate');
            $router->post('table/{id}/jancode_activate', 'CustomTableController@jancodeActivate')->name('exment.jancode_activate');
            $router->post('table/{id}/jancode_deactivate', 'CustomTableController@jancodeDeactivate')->name('exment.jancode_deactivate');

            $this->setResouce($router, 'login_setting', 'LoginSettingController');
            $this->setResouce($router, 'api_setting', 'ApiSettingController');
            $this->setResouce($router, 'plugin', 'PluginController');
            $this->setResouce($router, 'table', 'CustomTableController');
            $this->setResouce($router, 'workflow', 'WorkflowController');


            // フロー図で直接編集する画面（ステップ1・2と同じテーブルを更新する）
            // 新規作成は id が無いので、先に固定パスの方を登録する
            $router->get('workflow/design/create', 'WorkflowController@designCreate');
            $router->post('workflow/design/create', 'WorkflowController@designCreatePost');
            $router->get('workflow/{id}/design', 'WorkflowController@design');
            $router->post('workflow/{id}/design', 'WorkflowController@designPost');

            $router->post('workflow/{id}/modal/target', 'WorkflowController@targetModal');
            $router->post('workflow/{id}/modal/condition', 'WorkflowController@conditionModal');
            $router->post('workflow/{id}/activate', 'WorkflowController@activate');
            $router->get('workflow/{id}/activateModal', 'WorkflowController@activateModal');
            $router->post('workflow/{id}/deactivate', 'WorkflowController@deactivate');
            $router->get('workflow/{id}/deactivateModal', 'WorkflowController@deactivateModal');

            $router->get("loginuser/importModal", 'LoginUserController@importModal');
            $router->post("loginuser/import", 'LoginUserController@import');
            // the browsers remembered for the 2-step verification: cleared by an administrator
            $router->post("loginuser/{id}/2factor-devices/clear", 'LoginUserController@clear2factorDevices')->where('id', '[0-9]+');
            $router->resource('loginuser', 'LoginUserController', ['except'=> ['create']]);

            $router->get("role_group/importModal", 'RoleGroupController@importModal');
            $router->post("role_group/import", 'RoleGroupController@import');
            $this->setResouce($router, 'role_group', 'RoleGroupController');

            $router->get('role', 'RoleGroupController@redirectRole');

            $router->get('qr-code/{tableName}/{id}', 'QrCodeController@scanRedirect');
            $router->get('jan-code/{id}', 'JanCodeController@scanRedirect');
            $router->get('jan-code/table/{id}', 'JanCodeController@listTable');
            $router->get('assign-jan-code', 'JanCodeController@assignJancode');

            $router->get('search', 'SearchController@index');
            $router->get('search/lists', 'SearchController@getLists');
            $router->get('search/list', 'SearchController@getList');
            $router->get('search/header', 'SearchController@header');
            $router->get('search/relation', 'SearchController@getRelationList');
            // Export search results per table (CSV/XLSX).
            $router->get('search/export', 'SearchController@export');

            // Saved Search for global search.
            $router->post('search/saved', 'MeiliSavedSearchController@store');
            $router->get('search/saved/{id}/apply', 'MeiliSavedSearchController@apply');
            $router->delete('search/saved/{id}', 'MeiliSavedSearchController@destroy');

            // filter column config screen (facets).
            $router->get('meili-filter/columns', 'MeiliFilterController@columnOptions');
            $this->setResouce($router, 'meili-filter', 'MeiliFilterController');

            // Relevance dictionary (synonyms / stop words).
            $this->setResouce($router, 'meili-dictionary', 'MeiliDictionaryController');

            // hybrid storage management (System Administrator; actions refused while conversion is unavailable)
            $router->get('storage_conversion', 'StorageConversionController@index');
            $router->get('storage_conversion/{id}', 'StorageConversionController@show')->where('id', '[0-9]+');
            foreach (['provision', 'dualwrite', 'backfill', 'verify', 'awaitConfirmation' => 'await_confirmation', 'cutover', 'cancel', 'rollback', 'cleanup', 'deprovision', 'autoIndex' => 'auto_index', 'initialize', 'cancelInitialize' => 'cancel_initialize', 'reconcile', 'retry', 'requeue'] as $action => $path) {
                $action = is_int($action) ? $path : $action;
                $router->post("storage_conversion/{id}/$path", "StorageConversionController@$action")->where('id', '[0-9]+');
            }

            $router->get('backup', 'BackupController@index');
            $router->delete('backup/delete', 'BackupController@delete');
            $router->post('backup/restore', 'BackupController@restore');
            $router->post('backup/save', 'BackupController@save');
            $router->post('backup/setting', 'BackupController@postSetting');
            $router->post('backup/import', 'BackupController@import');
            $router->post('backup/editname', 'BackupController@editname');
            $router->get('backup/importModal', 'BackupController@importModal');
            $router->get('backup/importModal/{file_key}', 'BackupController@importModal');
            $router->get('backup/download/{ymdhms}', 'BackupController@download');
            // the runs of the backup and the restore (ISS02943)
            $router->get('backup/runs/current', 'BackupController@runCurrent');
            $router->get('backup/runs/{uuid}/status', 'BackupController@runStatus')->where('uuid', '[0-9a-fA-F\-]{36}');
            $router->get('backup/runs/{uuid}/log', 'BackupController@runLog')->where('uuid', '[0-9a-fA-F\-]{36}');
            $router->get('backup/runs/{uuid}', 'BackupController@runShow')->where('uuid', '[0-9a-fA-F\-]{36}');

            $router->get("data/{tableKey}/importModal", 'CustomValueController@importModal');
            $router->post("data/{tableKey}/import", 'CustomValueController@import');
            $router->post("data/{tableKey}/pluginClick", 'CustomValueController@pluginClick');
            $router->post("data/{tableKey}/operationClick", 'CustomValueController@operationClick');
            $router->get("data/{tableKey}/workflowBulkModal", 'CustomValueController@workflowBulkModal');
            $router->post("data/{tableKey}/workflowBulkClick", 'CustomValueController@workflowBulkClick');
            $router->get("data/{tableKey}/{id}/compare", 'CustomValueController@compare');
            $router->get("data/{tableKey}/{id}/compareitem", 'CustomValueController@compareitem');
            $router->post("data/{tableKey}/{id}/compare", 'CustomValueController@restoreRevision');
            $router->post("data/{tableKey}/{id}/pluginClick", 'CustomValueController@pluginClick');
            // the plain value of an encrypted column, shown on purpose and logged (ISS00148)
            $router->post("data/{tableKey}/{id}/reveal/{column}", 'EncryptedValueController@reveal');
            // the documents of a layout: the preview, and the PDF kept as an attachment (forms without templates)
            $router->post("data/{tableKey}/document_preview/{layoutUuid}", 'DocumentLayoutDataController@unsaved');
            $router->get("data/{tableKey}/{id}/document/{layoutUuid}", 'DocumentLayoutDataController@preview');
            $router->post("data/{tableKey}/{id}/document/{layoutUuid}/issue", 'DocumentLayoutDataController@issue');
            // sending the issued documents by mail (ISS02990, S5)
            $router->get("data/{tableKey}/{id}/document_delivery", 'DocumentDeliveryController@list');
            $router->post("data/{tableKey}/{id}/document_delivery/{issueId}", 'DocumentDeliveryController@send')->where('issueId', '[0-9]+')->middleware('throttle:30,1');
            $router->post("data/{tableKey}/{id}/document_delivery/{issueId}/{deliveryId}/revoke", 'DocumentDeliveryController@revoke')->where(['issueId' => '[0-9]+', 'deliveryId' => '[0-9]+']);
            $router->post("data/{tableKey}/{id}/operationClick", 'CustomValueController@operationClick');
            // the works of the AI workers on a data (BYO AI): undo what the AI wrote, stop a work
            $router->post("data/{tableKey}/{id}/ai_runs/{runId}/undo", 'AiAgentRunController@undo')->where('runId', '[0-9]+');
            $router->post("data/{tableKey}/{id}/ai_runs/{runId}/cancel", 'AiAgentRunController@cancel')->where('runId', '[0-9]+');
            // the button of an automation (ISS00165)
            $router->post("data/{tableKey}/{id}/automation/{flowId}", 'AutomationButtonController@press')->where('flowId', '[0-9]+');
            $router->get("data/{tableKey}/{id}/actionModal", 'CustomValueController@actionModal');
            $router->post("data/{tableKey}/{id}/actionClick", 'CustomValueController@actionClick');
            $router->get("data/{tableKey}/{id}/notifyClick", 'CustomValueController@notifyClick');
            $router->get("data/{tableKey}/{id}/shareClick", 'CustomValueController@shareClick');
            $router->get("data/{tableKey}/{id}/workflowHistoryModal", 'CustomValueController@workflowHistoryModal');
            $router->get("data/{tableKey}/kanbanCards", 'CustomValueController@kanbanCards');
            $router->post("data/{tableKey}/kanbanSaveView", 'CustomValueController@kanbanSaveView');
            $router->get("data/{tableKey}/{id}/kanbanHistory", 'CustomValueController@kanbanHistory');
            $router->post("data/{tableKey}/{id}/sendMail", 'CustomValueController@sendMail');
            $router->post("data/{tableKey}/{id}/sendTargetUsers", 'CustomValueController@sendTargetUsers');
            $router->post("data/{tableKey}/{id}/sendShares", 'CustomValueController@sendShares');
            $router->get("data/{tableKey}/{id}/copyModal", 'CustomValueController@copyModal');
            $router->get("data/{tableKey}/{id}/operationModal", 'CustomValueController@operationModal');
            $router->get("data/{tableKey}/operationModal", 'CustomValueController@operationModal');
            $router->post("data/{tableKey}/{id}/copyClick", 'CustomValueController@copyClick');
            $router->get("data/{tableKey}/{id}/restoreClick", 'CustomValueController@restoreClick');
            $router->post("data/{tableKey}/rowRestore", 'CustomValueController@rowRestore');
            $router->put("data/{tableKey}/{id}/filedelete", 'CustomValueController@filedelete');
            $router->post("data/{tableKey}/{id}/fileupload", 'CustomValueController@fileupload');
            $router->post("data/{tableKey}/{id}/documents/{documentId}/replace", 'CustomValueController@documentReplace');
            $router->get("data/{tableKey}/{id}/documents/{documentId}/versions", 'CustomValueController@documentVersions');
            $router->post("data/{tableKey}/{id}/documents/{documentId}/versions/{versionId}/keep", 'CustomValueController@documentVersionKeep')->where('versionId', '[0-9]+');
            $router->post("data/{tableKey}/{id}/addcomment", 'CustomValueController@addComment');
            $router->post("data/{tableKey}/{id}/previewcomment", 'CustomValueController@previewComment');
            $router->post("data/{tableKey}/{id}/commentimage", 'CustomValueController@uploadCommentImage');
            $router->delete("data/{tableKey}/{id}/deletecomment/{suuid}", 'CustomValueController@deleteComment');
            $router->post("data/{tableKey}/qrcode_download", 'CustomValueController@qrcodeDownload')->name('exment.qrcode_download');
            $router->get("data/{tableKey}/form_create_qrcode", 'CustomValueController@formCreateQrcode')->name('exment.form_create_qrcode');
            $router->post("data/{tableKey}/create_qrcode", 'CustomValueController@createQrcode')->name('exment.create_qrcode');

            $router->get("view/{tableKey}/filter-condition", 'CustomViewController@getFilterCondition');
            $router->post('view/{tableKey}/preview', 'CustomViewController@preview');
            $router->put('view/{tableKey}/preview', 'CustomViewController@preview');
            $router->post('view/{tableKey}/{id}/preview', 'CustomViewController@preview');
            $router->put('view/{tableKey}/{id}/preview', 'CustomViewController@preview');
            $router->get('view/{tableKey}/preview', 'CustomViewController@previewError');
            $router->get("view/{tableKey}/summary-condition", 'CustomViewController@getSummaryCondition');
            $router->get("view/{tableKey}/group-condition", 'CustomViewController@getGroupCondition');
            $router->get("view/{tableKey}/{id}/shareClick", 'CustomViewController@shareClick');
            $router->post("view/{tableKey}/{id}/sendShares", 'CustomViewController@sendShares');

            $router->post("column/{tableKey}/calcModal", 'CustomColumnController@calcModal');
            $router->post("column/{tableKey}/{id}/calcModal", 'CustomColumnController@calcModal');
            $router->get("column/{tableKey}/columnTypeHtml", 'CustomColumnController@columnTypeHtml');
            $router->get("column/{tableKey}/{id}/columnTypeHtml", 'CustomColumnController@columnTypeHtml');
            $router->get("copy/{tableKey}/newModal", 'CustomCopyController@newModal');

            // data maintenance of a table (#1829, Features::DATA_MAINTENANCE)
            $router->get("data_maintenance/{tableKey}", 'DataMaintenanceController@index');
            $router->post("data_maintenance/{tableKey}/attachments", 'DataMaintenanceController@deleteAttachments');

            $router->get("operation/{tableKey}/filter-value", 'CustomOperationController@getFilterValue');
            $router->post('form/{tableKey}/settingModal', 'CustomFormController@settingModal');
            $router->get('form/{tableKey}/preview/{suuid}', 'CustomFormController@previewBySuuid');
            $router->post('form/{tableKey}/preview', 'CustomFormController@preview');
            $router->put('form/{tableKey}/preview', 'CustomFormController@preview');
            $router->get('form/{tableKey}/preview', 'CustomFormController@previewError');
            $router->get('formpublic/{tableKey}/notify_action_target', 'CustomFormPublicController@notify_action_target');
            // the easy setup and the tags (ISS02942)
            $router->get('formpublic/{tableKey}/easy', 'CustomFormPublicController@easy');
            $router->post('formpublic/{tableKey}/easy', 'CustomFormPublicController@easyStore');
            $router->get('formpublic/{tableKey}/{id}/embed', 'CustomFormPublicController@embed');
            $router->post('formpublic/{tableKey}/preview', 'CustomFormPublicController@preview');
            $router->put('formpublic/{tableKey}/preview', 'CustomFormPublicController@preview');
            $router->post('formpublic/{tableKey}/{id}/preview', 'CustomFormPublicController@preview');
            $router->put('formpublic/{tableKey}/{id}/preview', 'CustomFormPublicController@preview');
            $router->get("formpublic/{tableKey}/{id}/activeModal", 'CustomFormPublicController@activeModal');
            $router->post('formpublic/{tableKey}/{id}/activate', 'CustomFormPublicController@activate');
            $router->post('formpublic/{tableKey}/{id}/deactivate', 'CustomFormPublicController@deactivate');
            $router->put('formpublic/{tableKey}/filedelete', 'CustomFormPublicController@filedelete');
            $router->put('formpublic/{tableKey}/{id}/filedelete', 'CustomFormPublicController@filedelete');
            $router->get('formpublic/{tableKey}/{id}/export', 'CustomFormPublicController@export');

            $router->get('files/{uuid}', 'FileController@download');
            $router->get('files/{tableKey}/{uuid}', 'FileController@downloadTable');

            $router->delete('files/{uuid}', 'FileController@delete');
            $router->delete('files/{tableKey}/{uuid}', 'FileController@deleteTable');

            $router->post('tmpfiles', 'FileController@uploadTempFile');
            $router->post('tmpimages', 'FileController@uploadTempImage');
            $router->get('tmpfiles/{uuid}', 'FileController@downloadTempFile');

            // Preview of an unsaved record. Registered before the resource because
            // "preview" would otherwise be read as a record id by data/{tableKey}/{id}.
            $router->post('data/{tableKey}/preview', 'CustomValueController@preview')->name('exment.data.preview');
            $router->post('data/{tableKey}/{id}/preview', 'CustomValueController@preview');
            // AI-OCR on the form of a new row (ISS03119)
            $router->post('data/{tableKey}/byo_ai_ocr', 'ByoAiOcrController@submit')->name('exment.data.byo_ai_ocr');
            $router->get('data/{tableKey}/byo_ai_ocr/{requestId}', 'ByoAiOcrController@status')->where('requestId', '[A-Za-z0-9\-]{1,100}');

            $router->get('data/{tableKey}/{id}/lazy-relation/{blockId}', 'CustomValueController@lazyRelation')->name('exment.data.lazy-relation');
            $this->setTableResouce($router, 'data', 'CustomValueController', true);
            $this->setTableResouce($router, 'column', 'CustomColumnController');
            $this->setTableResouce($router, 'form', 'CustomFormController');
            $this->setTableResouce($router, 'formpriority', 'CustomFormPriorityController');
            $this->setTableResouce($router, 'formpublic', 'CustomFormPublicController');
            $this->setTableResouce($router, 'view', 'CustomViewController');
            $this->setTableResouce($router, 'relation', 'CustomRelationController');
            $this->setTableResouce($router, 'copy', 'CustomCopyController');
            $this->setTableResouce($router, 'operation', 'CustomOperationController');
            $this->setTableResouce($router, 'notify', 'CustomNotifyController');

            // only webapi api function
            $router->get('webapi/menu/menutype', 'MenuController@menutype');
            $router->post('webapi/menu/menutargetvalue', 'MenuController@menutargetvalue');
            $router->get('webapi/menu/menutargetview', 'MenuController@menutargetview');

            $router->get('webapi/mention/users', 'MentionController@users');
            // the star of an item of the left menu (ISS00357)
            $router->post('webapi/menu_favorites/toggle', 'MenuFavoriteController@toggle')->middleware('throttle:60,1');
            // the log of the browsers (ISS02904): at most a sending a second a user
            $router->post('webapi/browser_log', 'BrowserLogController@store')->middleware('throttle:60,1');
            // the postal code and the company search of the forms (Services\Lookup): a few a minute a user
            $lookupThrottle = 'throttle:' . max(1, intval(config('exment.lookup.per_minute', 30))) . ',1';
            $router->get('webapi/postal_lookup/code', 'LookupController@postalCode')->middleware($lookupThrottle);
            $router->get('webapi/postal_lookup/address', 'LookupController@postalAddress')->middleware($lookupThrottle);
            $router->get('webapi/corporate_lookup/search', 'LookupController@corporate')->middleware($lookupThrottle);

            $router->get("webapi/{tableKey}/cellstylepreset", 'CellStylePresetController@presets');
            $router->get("webapi/{tableKey}/cellstylepreset/modal", 'CellStylePresetController@modal');
            $router->post("webapi/{tableKey}/cellstylepreset", 'CellStylePresetController@store');
            $router->put("webapi/{tableKey}/cellstylepreset/{suuid}", 'CellStylePresetController@update');
            $router->delete("webapi/{tableKey}/cellstylepreset/{suuid}", 'CellStylePresetController@destroy');

            $router->post("webapi/{tableKey}/quickadd", 'ApiTableController@quickAdd');
            $router->get("webapi/{tableKey}/filter-condition", 'ApiTableController@getFilterCondition');
            $router->get("webapi/{tableKey}/filter-value", 'ApiTableController@getFilterValue');
            $router->get("webapi/{tableKey}/operation-update-type", 'ApiTableController@getOperationUpdateType');
            $router->get("webapi/{tableKey}/operation-filter-value", 'ApiTableController@getOperationFilterValue');

            // a page of a plugin that is not there (no such plugin, or no such page of it): Exment's
            // error page with 404, as for a table that is not there. A fallback route, matched after
            // all the others, so the routes of the plugins come first. The files of a plugin
            // (".../public/...") are not pages: they stay a plain 404.
            $router->any('plugins/{pluginPath}', 'ErrorController@notFound')
                ->where('pluginPath', '(?!(?:[^/]+/)*public/).+')
                // not the check of the plugin's permission: there is no plugin page to allow
                ->withoutMiddleware('admin.permission')
                ->fallback();
        });
    }


    /**
     * @return void
     */
    protected function mapExmentAnonymousWebRotes()
    {
        Route::group([
            'prefix'        => config('admin.route.prefix'),
            'namespace'     => $this->namespace,
            'middleware'    => ['adminweb', 'admin_anonymous'],
        ], function (Router $router) {
            $router->get('initialize', 'InitializeController@index');
            $router->post('initialize', 'InitializeController@post');
            $router->get('auth/login', 'AuthController@getLoginExment')->name('exment.login');
            $router->get('auth/logout', 'AuthController@getLogout')->name('exment.logout');
            $router->post('auth/login', 'AuthController@postLogin');
            // the language of the login page (ISS02835)
            $router->post('auth/login_locale', 'AuthController@postLoginLocale');
            $router->get('auth/forget', 'ForgetPasswordController@showLinkRequestForm');
            $router->post('auth/forget', 'ForgetPasswordController@sendResetLinkEmail')->name('password.email');
            $router->get('auth/reset/{token}', 'ResetPasswordController@showResetForm');
            $router->post('auth/reset/{token}', 'ResetPasswordController@reset')->name('password.request');
            $router->get('auth/change', 'ChangePasswordController@showChangeForm');
            $router->post('auth/change', 'ChangePasswordController@change');
            // the link of an invitation of a guest (ISS02980)
            $router->get('auth/guest/{token}', 'GuestInviteController@show')->middleware('throttle:30,1');
            $router->post('auth/guest/{token}', 'GuestInviteController@accept')->middleware('throttle:10,1');

            // get config about login provider
            if (canConnection() && hasTable(SystemTableName::LOGIN_SETTINGS)) {
                if (LoginSetting::getOAuthSettings()->count() > 0) {
                    $router->get('auth/login/{provider}', 'AuthOAuthController@getLoginProvider');
                    $router->get('auth/login/{provider}/callback', 'AuthOAuthController@callback');
                }
                // get config about login provider
                if (LoginSetting::getSamlSettings()->count() > 0) {
                    // the IdP comes back with the HTTP-Redirect binding (GET) or the HTTP-POST binding
                    $router->match(['get', 'post'], 'saml/logout', 'AuthSamlController@sls')->name('exment.saml_sls');
                    $router->get('saml/login/{provider}', 'AuthSamlController@login')->name('exment.saml_login');
                    $router->get('saml/login/{provider}/metadata', 'AuthSamlController@metadata');
                    $router->post('saml/login/{provider}/acs', 'AuthSamlController@acs')->name('exment.saml_acs');
                }
            }
        });


        Route::group([
            'prefix'        => config('admin.route.prefix'),
            'namespace'     => $this->namespace,
            'middleware'    => ['adminweb', 'admin_anonymous_simple'],
        ], function (Router $router) {
            $router->get('favicon', 'FileController@downloadFavicon');
            // the files of the theme of the site (ISS03011): the login page uses them too
            $router->get('theme-assets/{theme}/{path}', 'ThemeAssetController@show')->where(['theme' => '[A-Za-z0-9_-]+', 'path' => '[A-Za-z0-9_./-]+']);
            $router->get('auth/file/background', 'FileController@downloadLoginBackground');
            $router->get('auth/file/header', 'FileController@downloadLoginHeader');
        });
    }

    /**
     * @return void
     */
    protected function mapExmentInstallWebRotes()
    {
        Route::group([
            'prefix'        => config('admin.route.prefix'),
            'namespace'     => $this->namespace,
            'middleware'    => ['adminweb', 'admin_install'],
        ], function (Router $router) {
            $router->get('install/reset', 'InstallController@reset');
            // the reset of an install that failed (InstallRunner): by the form only
            $router->post('install/reset', 'InstallController@reset');
            $router->get('install', 'InstallController@index');
            $router->post('install', 'InstallController@post');
            // the install in steps, and its progress (InstallRunner)
            $router->post('install/step', 'InstallController@step');
            $router->get('install/status', 'InstallController@status');
        });
    }

    /**
     * @return void
     */
    protected function mapExmentApiRotes()
    {
        // define adminapi(for webapi), api(for web)
        $routes = [
            [
                'type' => 'webapi',
                'prefix' => url_join(config('admin.route.prefix'), 'webapi'),
                'middleware' => ['adminweb', 'adminwebapi'],
                'addScope' => false,
                'private' => true,
                'className' => 'ApiDataController',
            ],
        ];

        if (canConnection() && hasTable(SystemTableName::SYSTEM)) {
            if (System::api_available()) {
                $routes[] = [
                    'type' => 'api',
                    'prefix' => url_join(\Exceedone\Exment\Services\Site\RoutePrefixes::apiPrefix(), 'api'),
                    // the Content-Type checked strictly when it is set (ISS02915 #5)
                    'middleware' => ['api', 'adminapi', 'exment.api-content-type'],
                    'addScope' => true,
                    'private' => true,
                    'className' => 'ApiDataController',
                ];
            }
            if (System::publicform_available()) {
                $routes[] = [
                    'type' => 'publicformapi',
                    'prefix' => url_join(config('exment.publicformapi_route_prefix', 'publicformapi'), '{form_key}'),
                    'middleware' => ['api', 'publicformapi'],
                    'addScope' => false,
                    'private' => false,
                    'className' => 'PublicFormApiDataController',
                ];
            }
        }

        foreach ($routes as $route) {
            Route::group([
                'prefix' => array_get($route, 'prefix'),
                'namespace'     => $this->namespace,
                'middleware'    => array_get($route, 'middleware'),
            ], function (Router $router) use ($route) {
                $className = $route['className'];

                // only private
                if ($route['private']) {
                    // value --------------------------------------------------
                    $router->get("data/{tableKey}", "ApiDataController@dataList")->middleware(ApiScope::getScopeString($route["addScope"], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                    $router->get("data/{tableKey}/query-column", "ApiDataController@dataQueryColumn")->middleware(ApiScope::getScopeString($route["addScope"], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                    $router->get("data/{tableKey}/query", "ApiDataController@dataQuery")->middleware(ApiScope::getScopeString($route["addScope"], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                    $router->get("data/{tableKey}/calendar", "ApiDataController@calendarList")->middleware(ApiScope::getScopeString($route["addScope"], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                    // Grid inline editor uses this to fetch back the exact HTML the grid
                    // would render for one cell after a PUT succeeds - the badge, bar
                    // and colour choices live in the column setting, so re-rendering on
                    // the server is the only way to keep the cell honest. Registered
                    // before the shorter data/{tableKey}/{id} entry below because Laravel
                    // matches the first route that fits, and kept out of the shared block
                    // because a public form has no grid and its controller has no such
                    // method - the route would only exist to answer with a 500.
                    $router->get("data/{tableKey}/cell/{id}/{column_name}", "ApiDataController@dataCellHtml")->middleware(ApiScope::getScopeString($route["addScope"], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                    // the plain value of an encrypted column, on purpose and logged (ISS00148)
                    $router->get("data/{tableKey}/{id}/reveal/{column}", "ApiDataController@dataReveal")->middleware(ApiScope::getScopeString($route["addScope"], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                }

                // Change class name if public form api for segment
                $router->get("data/{tableKey}/relatedLinkage", "$className@relatedLinkage")->middleware(ApiScope::getScopeString($route["addScope"], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                $router->get("data/{tableKey}/select", "$className@dataSelect")->middleware(ApiScope::getScopeString($route["addScope"], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                $router->get("data/{tableKey}/column/{column_name}", "$className@columnData")->middleware(ApiScope::getScopeString($route["addScope"], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                $router->get("data/{tableKey}/{id}", "$className@dataFind")->middleware(ApiScope::getScopeString($route["addScope"], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));

                // only private
                if ($route['private']) {
                    // value --------------------------------------------------
                    $router->post("data/{tableKey}/{id}", 'ApiDataController@dataFind')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                    $router->post("data/{tableKey}", 'ApiDataController@dataCreate')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_WRITE));
                    $router->put("data/{tableKey}/{id}", 'ApiDataController@dataUpdate')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_WRITE));
                    $router->delete("data/{tableKey}/{id}", 'ApiDataController@dataDelete')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_WRITE));

                    // comment -------------------------------------------------
                    // The same shape and scopes as document/{tableKey}/{id}. A public form has
                    // no comments, so these are private only. Registered after
                    // data/{tableKey}/column/{column_name}, which a column named "comments" has to reach.
                    $router->get("data/{tableKey}/{id}/comments", 'ApiDataController@getComments')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                    $router->post("data/{tableKey}/{id}/comments", 'ApiDataController@createComment')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_WRITE));
                    $router->delete("data/{tableKey}/{id}/comments/{suuid}", 'ApiDataController@deleteComment')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_WRITE));

                    // studio: the screens as JSON for the phone app (ISS00231) ------
                    $router->get("studio/screens", 'ApiStudioController@screens')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                    $router->get("studio/screens/{id}", 'ApiStudioController@screen')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));

                    // viewdata ----------------------------------------------------
                    $router->get("viewdata/{tableKey}/{viewid}", 'ApiDataController@viewDataList')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                    $router->get("viewdata/{tableKey}/{viewid}/{id}", 'ApiDataController@viewDataFind')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));


                    // file, document --------------------------------------------------
                    $router->get('files/{uuid}', 'FileController@downloadApi')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                    $router->get('files/{tableKey}/{uuid}', 'FileController@downloadTableApi')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                    $router->delete('files/{uuid}', 'FileController@deleteApi')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_WRITE));
                    $router->delete('files/{tableKey}/{uuid}', 'FileController@deleteTableApi')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_WRITE));

                    $router->get("document/{tableKey}/{id}", 'ApiDataController@getDocuments')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));
                    $router->post("document/{tableKey}/{id}", 'ApiDataController@createDocument')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_WRITE));


                    // table --------------------------------------------------
                    $router->get("table", 'ApiController@tablelist')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::TABLE_READ));
                    $router->get("table/columns", 'ApiController@columns')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::TABLE_READ));
                    $router->get("table/indexcolumns", 'ApiController@indexcolumns')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::TABLE_READ));
                    $router->get("table/filterviews", 'ApiController@filterviews')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::TABLE_READ));
                    $router->get("table/{tableKey}", 'ApiController@table')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::TABLE_READ));

                    // column,view --------------------------------------------------
                    $router->get("table/{tableKey}/columns", 'ApiTableController@tableColumns')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::TABLE_READ));
                    $router->get("table/{tableKey}/column/{columnKey}", 'ApiTableController@tableColumn')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::TABLE_READ));
                    $router->get("table/{tableKey}/views", 'ApiTableController@views')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VIEW_READ));
                    $router->get("column/{id}", 'ApiController@column')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::TABLE_READ));
                    $router->get("view/{id}", 'ApiController@view')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VIEW_READ));
                    $router->get("target_table/columns/{id}", 'ApiController@targetBelongsColumns')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::TABLE_READ));

                    // System --------------------------------------------------
                    $router->get("version", 'ApiController@version');

                    // MCP (ISS00439): the tools check their scopes, the API only (not webapi)
                    if ($route['type'] === 'api') {
                        $router->post('mcp', 'McpController@handle');
                        $router->get('mcp', 'McpController@notAllowed');
                        $router->delete('mcp', 'McpController@notAllowed');
                    }

                    // the navbar polls (ISS02824): an ETag, so that an unchanged answer is a bodiless 304
                    // (one middleware() call: with no scope, middleware(null) is a getter)
                    $navbarCache = \Illuminate\Http\Middleware\SetCacheHeaders::class . ':private;no_cache;etag';
                    $router->get("notifyPage", 'ApiController@notifyPage')
                        ->middleware(array_values(array_filter([ApiScope::getScopeString($route['addScope'], ApiScope::NOTIFY_READ), $navbarCache])));
                    // workflow data - tables, record labels, statuses - so the scopes of the wf/ read endpoints
                    $router->get("workflowTaskPage", 'ApiController@workflowTaskPage')
                        ->middleware(array_values(array_filter([ApiScope::getScopeString($route['addScope'], ApiScope::WORKFLOW_READ, ApiScope::WORKFLOW_EXECUTE), $navbarCache])));
                    $router->get("notify", 'ApiController@notifyList')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::NOTIFY_READ, ApiScope::NOTIFY_WRITE));
                    $router->post("notify", 'ApiController@notifyCreate')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::NOTIFY_WRITE));

                    $router->get("log", 'ApiController@authLogs')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::LOG));
                    $router->get("log/{id}", 'ApiController@authLog')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::LOG));

                    // User, LoginUser --------------------------------------------------
                    $router->get("me", 'ApiController@me')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::ME));
                    $router->get("avatar", 'ApiController@avatar')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::ME));

                    // User, Organization --------------------------------------------------
                    $router->get("user_organization/select", 'ApiController@userOrganizationSelect')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::VALUE_READ, ApiScope::VALUE_WRITE));

                    // the users of an organization, the role groups and their members (ISS00335)
                    $router->get("organization/{id}/users", 'ApiMemberController@organizationUsers')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::USER_ORG_READ, ApiScope::USER_ORG_WRITE));
                    $router->post("organization/{id}/users", 'ApiMemberController@addOrganizationUsers')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::USER_ORG_WRITE));
                    $router->delete("organization/{id}/users", 'ApiMemberController@removeOrganizationUsers')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::USER_ORG_WRITE));
                    $router->get("user/{id}/organizations", 'ApiMemberController@userOrganizations')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::USER_ORG_READ, ApiScope::USER_ORG_WRITE));
                    $router->get("role_group", 'ApiMemberController@roleGroups')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::ROLE_GROUP_READ, ApiScope::ROLE_GROUP_WRITE));
                    $router->get("role_group/{id}", 'ApiMemberController@roleGroup')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::ROLE_GROUP_READ, ApiScope::ROLE_GROUP_WRITE));
                    $router->post("role_group/{id}/members", 'ApiMemberController@addRoleGroupMembers')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::ROLE_GROUP_WRITE));
                    $router->delete("role_group/{id}/members", 'ApiMemberController@removeRoleGroupMembers')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::ROLE_GROUP_WRITE));

                    // Workflow --------------------------------------------------
                    $router->get("wf/workflow", 'ApiWorkflowController@getList')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::WORKFLOW_READ, ApiScope::WORKFLOW_EXECUTE));
                    $router->get("wf/workflow/{id}", 'ApiWorkflowController@get')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::WORKFLOW_READ, ApiScope::WORKFLOW_EXECUTE));
                    $router->get("wf/workflow/{id}/statuses", 'ApiWorkflowController@workflowStatus')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::WORKFLOW_READ, ApiScope::WORKFLOW_EXECUTE));
                    $router->get("wf/workflow/{id}/actions", 'ApiWorkflowController@workflowAction')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::WORKFLOW_READ, ApiScope::WORKFLOW_EXECUTE));
                    $router->get("wf/status/{id}", 'ApiWorkflowController@status')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::WORKFLOW_READ, ApiScope::WORKFLOW_EXECUTE));
                    $router->get("wf/action/{id}", 'ApiWorkflowController@action')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::WORKFLOW_READ, ApiScope::WORKFLOW_EXECUTE));
                    $router->get("wf/data/{tableKey}/{id}/value", 'ApiWorkflowController@getValue')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::WORKFLOW_READ, ApiScope::WORKFLOW_EXECUTE));
                    $router->get("wf/data/{tableKey}/{id}/work_users", 'ApiWorkflowController@getWorkUsers')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::WORKFLOW_READ, ApiScope::WORKFLOW_EXECUTE));
                    $router->get("wf/data/{tableKey}/{id}/actions", 'ApiWorkflowController@getActions')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::WORKFLOW_READ, ApiScope::WORKFLOW_EXECUTE));
                    $router->get("wf/data/{tableKey}/{id}/histories", 'ApiWorkflowController@getHistories')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::WORKFLOW_READ, ApiScope::WORKFLOW_EXECUTE));
                    $router->post("wf/data/{tableKey}/{id}/value", 'ApiWorkflowController@execute')->middleware(ApiScope::getScopeString($route['addScope'], ApiScope::WORKFLOW_EXECUTE));
                }
            });
        }
    }

    /**
     * define api and anonynous routes
     * @return void
     */
    protected function mapExmentAnonymousApiRotes()
    {
        // define adminapi(for webapi), api(for web)
        $routes = [
            ['prefix' => url_join(config('admin.route.prefix'), 'webapi'), 'middleware' => ['adminweb', 'adminapi_anonymous']],
            ['prefix' => url_join(\Exceedone\Exment\Services\Site\RoutePrefixes::apiPrefix(), 'api'), 'middleware' => ['api', 'adminapi_anonymous']],
        ];

        foreach ($routes as $route) {
            Route::group([
                'prefix' => array_get($route, 'prefix'),
                'namespace'     => $this->namespace,
                'middleware'    => array_get($route, 'middleware'),
            ], function (Router $router) {
                // the names of the templates (lang/<locale>/lang.json) and the messages in the language of the
                // user: these groups have no exment.user-locale (else the language of the site, ja)
                $router->post('template/search', 'TemplateController@searchTemplate')->middleware('exment.user-locale');
                $router->delete('template/delete', 'TemplateController@delete')->middleware('exment.user-locale');
            });
        }
    }

    /**
     * set table resource.
     * (We cannot create endpoint using resouce function if contains {tableKey}).
     * @param \Illuminate\Routing\Router $router
     * @param string $endpointName
     * @param string $controllerName
     * @param bool $isShow
     * @return void
     */
    protected function setTableResouce($router, $endpointName, $controllerName, $isShow = false)
    {
        $router->get("{$endpointName}/{tableKey}", "$controllerName@index")->name("exment.$endpointName.index");
        $router->get("{$endpointName}/{tableKey}/create", "$controllerName@create")->name("exment.$endpointName.create");
        $router->post("{$endpointName}/{tableKey}", "$controllerName@store")->name("exment.$endpointName.store");
        $router->get("{$endpointName}/{tableKey}/{id}/edit", "$controllerName@edit")->name("exment.$endpointName.edit");
        $router->put("{$endpointName}/{tableKey}/{id}", "$controllerName@update")->name("exment.$endpointName.update");
        $router->patch("{$endpointName}/{tableKey}/{id}", "$controllerName@update");
        $router->delete("{$endpointName}/{tableKey}/{id}", "$controllerName@destroy")->name("exment.$endpointName.destroy");
        $router->get("{$endpointName}/{tableKey}/{id}", "$controllerName@show")->name("exment.$endpointName.show");
    }

    /**
     * set resource.
     * @param \Illuminate\Routing\Router $router
     * @param string $endpointName
     * @param string $controllerName
     * @param bool $isShow
     * @return void
     */
    protected function setResouce($router, $endpointName, $controllerName, $isShow = false)
    {
        // $names = [
        //     'index' => "exment.$endpointName.index",
        //     'create' => "exment.$endpointName.create",
        //     'store' => "exment.$endpointName.store",
        //     'edit' => "exment.$endpointName.edit",
        //     'update' => "exment.$endpointName.update",
        //     'delete' => "exment.$endpointName.delete",
        //     'show' => "exment.$endpointName.show",
        // ];
        // $router->resource($endpointName, $controllerName)->names($names);

        $router->get("{$endpointName}", "$controllerName@index")->name("exment.$endpointName.index");
        $router->get("{$endpointName}/create", "$controllerName@create")->name("exment.$endpointName.create");
        $router->post("{$endpointName}", "$controllerName@store")->name("exment.$endpointName.store");
        $router->get("{$endpointName}/{id}/edit", "$controllerName@edit")->name("exment.$endpointName.edit");
        $router->put("{$endpointName}/{id}", "$controllerName@update")->name("exment.$endpointName.update");
        $router->patch("{$endpointName}/{id}", "$controllerName@update");
        $router->delete("{$endpointName}/{id}", "$controllerName@destroy")->name("exment.$endpointName.delete");
        $router->get("{$endpointName}/{id}", "$controllerName@show")->name("exment.$endpointName.show");
    }
}
