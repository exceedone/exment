<?php

namespace Exceedone\Exment\Services\Installer;

use Exceedone\Exment\Enums\InitializeStatus;
use Exceedone\Exment\Services\Site\RoutePrefixes;
use Exceedone\Exment\Services\Site\RoutePrefixMessages;

/**
 *
 */
class InstallingForm
{
    use EnvTrait;

    /**
     * The key of the site at the end of the install: the one made at the first screen
     * (AppKey::ensure) is kept. Made here only when it is still empty, or the one of a download
     * zip (.env was written by hand in between, say). True when it was made.
     */
    public static function makeKeyIfNeeded(): bool
    {
        if (!AppKey::needsNew()) {
            return false;
        }
        // --force: on a production site key:generate asks, and stops without a terminal
        \Artisan::call('key:generate', ['--force' => true]);
        return true;
    }

    // @phpstan-ignore-next-line
    public function index()
    {
        // the install is going on (or stopped with an error): its progress
        if (!is_null($state = InstallRunner::read())) {
            // another browser: only that an install is going on
            $token = request()->cookie(InstallRunner::COOKIE);
            if (!InstallRunner::isOwner(is_string($token) ? $token : null)) {
                return view('exment::install.in_progress');
            }
            return view('exment::install.progress', [
                'resetUrl' => admin_urls('install', 'reset'),
                'progress' => InstallRunner::toProgress($state),
                'stepUrl' => admin_urls('install', 'step'),
                'statusUrl' => admin_urls('install', 'status'),
                'initializeUrl' => admin_url('initialize'),
                'pollMs' => max(500, intval(config('exment.install_poll_ms', 1500))),
            ]);
        }
        return view('exment::install.installing', static::prefixViewData());
    }

    /**
     * The data of the three fields of the prefixes (ISS03105): the values of a new site, and the
     * rules for the check while typing (the server checks again with RoutePrefixes::validate()).
     *
     * @return array<string, mixed>
     */
    public static function prefixViewData(): array
    {
        $errors = [RoutePrefixes::ERROR_FORMAT, RoutePrefixes::ERROR_RESERVED, RoutePrefixes::ERROR_SAME, RoutePrefixes::ERROR_NESTED, RoutePrefixes::ERROR_USED];
        $messages = [];
        foreach ([RoutePrefixes::PUBLIC, RoutePrefixes::APP, RoutePrefixes::MANAGE] as $layer) {
            foreach ($errors as $error) {
                $messages[$layer][$error] = RoutePrefixMessages::message($layer, $error);
            }
        }
        return [
            'prefixDefaults' => [
                'EXMENT_PUBLIC_ROUTE_PREFIX' => '',
                'ADMIN_ROUTE_PREFIX' => 'app',
                'EXMENT_MANAGE_ROUTE_PREFIX' => 'admin',
            ],
            'prefixRules' => [
                'reserved' => RoutePrefixes::RESERVED,
                'used' => RoutePrefixes::appSegments(),
                'manageSegment' => RoutePrefixes::MANAGE_SEGMENT,
                'messages' => $messages,
            ],
        ];
    }

    /**
     * SESSION_PATH: the folder of the site when it is under one (https://example.com/exment),
     * so that its cookie is not sent to the other sites of the domain. Kept when .env has it.
     *
     * @return array<string, string>
     */
    public static function sessionPath(?string $basePath = null): array
    {
        // the install: the config is not cached yet, .env is read
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        if (!is_null(env('SESSION_PATH'))) {
            return [];
        }
        $basePath = rtrim($basePath ?? request()->getBasePath(), '/');
        return $basePath === '' ? [] : ['SESSION_PATH' => $basePath];
    }

    /**
     * The prefixes typed on the setup page (public, app, manage). A field not sent (an old form):
     * public none, manage computed from the app prefix.
     *
     * @return array<string, string|null>
     */
    public static function prefixesFromRequest(): array
    {
        $manage = request()->get('EXMENT_MANAGE_ROUTE_PREFIX');
        return [
            RoutePrefixes::PUBLIC => strval(request()->get('EXMENT_PUBLIC_ROUTE_PREFIX')),
            RoutePrefixes::APP => strval(request()->get('ADMIN_ROUTE_PREFIX')),
            RoutePrefixes::MANAGE => is_null($manage) ? null : strval($manage),
        ];
    }

    /**
     * What a new site writes to .env (the prefixes checked by validate()): the three of the
     * page, the manage prefix computed when it was left empty, and the API apart from the
     * screens (EXMENT_API_ROUTE_PREFIX empty: /api, /oauth; not shown on the page).
     *
     * @param array<string, string|null> $prefixes
     * @return array<string, string>
     */
    public static function prefixEnv(array $prefixes): array
    {
        $app = strval(RoutePrefixes::normalize($prefixes[RoutePrefixes::APP] ?? '', 1));
        $manage = RoutePrefixes::normalize($prefixes[RoutePrefixes::MANAGE] ?? '', 2);
        return [
            'EXMENT_PUBLIC_ROUTE_PREFIX' => strval(RoutePrefixes::normalize($prefixes[RoutePrefixes::PUBLIC] ?? '', 1)),
            'ADMIN_ROUTE_PREFIX' => $app,
            'EXMENT_MANAGE_ROUTE_PREFIX' => is_null($manage) || $manage === '' ? RoutePrefixes::computedManagePrefix($app) : $manage,
            'EXMENT_API_ROUTE_PREFIX' => '',
        ];
    }

    // @phpstan-ignore-next-line
    public function post()
    {
        // the installer does not run again on an installed site
        InstalledState::refuseIfInstalled();

        // the install is started already (a second click, a reload of the POST): its progress
        if (!is_null(InstallRunner::read())) {
            return redirect(admin_url('install'));
        }

        // Merge session DB inputs with the APP_DEBUG flag from this form,
        // then write everything to .env in one shot (EnvService deduplicates).
        // the prefixes of the three layers (ISS03105), checked as everywhere (RoutePrefixes::validate)
        $prefixes = static::prefixesFromRequest();
        $errors = RoutePrefixMessages::errorsForFields($prefixes);
        if (count($errors) > 0) {
            return back()->withInput()->withErrors($errors);
        }
        $env = static::prefixEnv($prefixes);
        $prefix = $env['ADMIN_ROUTE_PREFIX'];

        try {
            $merged = array_merge(InstallService::getInputParams(), [
                'APP_DEBUG' => boolval(request()->get('APP_DEBUG')) ? 'true' : 'false',
            ], $env, static::sessionPath());
            $this->setEnv($merged);
            // with a config cache (php artisan config:cache), .env is not read: the
            // database and the URL prefix just written would not apply
            if (app()->configurationIsCached()) {
                \Artisan::call('config:clear');
            }
            InstallService::setSettingTmp();
            InstallService::forgetInputParams();
        } catch (\Exception $ex) {
            \Log::error('Exment install: cannot write .env: ' . $ex->getMessage());
            return back()->withInput()->withErrors([
                'install_error' => exmtrans('install.error.cannot_write_env'),
            ]);
        }

        if (!\ExmentDB::canConnection()) {
            return back()->withInput()->withErrors([
                'install_error' => exmtrans('install.error.database_canconnection'),
            ]);
        }

        try {
            static::makeKeyIfNeeded();
            \Artisan::call('passport:keys');
            // the rest (the files, the migrations, the first data) in steps: the screen of the
            // progress calls install/step until it is done (InstallRunner). One long request
            // would be stopped by a proxy with a short timeout (504 of nginx after 60 seconds).
            // the token of this browser: only it runs the install (a cookie, see InstallRunner)
            $token = InstallRunner::start();
        } catch (\Exception $ex) {
            \Log::error('Exment install commands failed: ' . $ex->getMessage());
            return back()->withInput()->withErrors([
                'install_error' => $ex->getMessage(),
            ]);
        }

        InstallService::setInitializeStatus(InitializeStatus::INSTALLING);

        // .env is read again from the next request: the progress, at the URL with the prefix just written
        $response = redirect()->to(url($prefix === '' ? 'install' : $prefix . '/install'));
        if (!is_null($token)) {
            $response->headers->setCookie(InstallRunner::cookie($token));
        }
        return $response;
    }
}
