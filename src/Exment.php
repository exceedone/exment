<?php

namespace Exceedone\Exment;

use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet\PhpSpreadSheet;
use Exceedone\Exment\Validator as ExmentValidator;
use Exceedone\Exment\Enums\UrlTagType;
use Exceedone\Exment\Enums\FilterSearchType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\SystemVersion;
use Exceedone\Exment\Enums\ExportImportLibrary;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Services\DataImportExport\Formats\FormatBase;
use Exceedone\Exment\Services\ClassLoader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Collection;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Contracts\Support\Htmlable;
use ExmentAdminCore\Admin\Admin;
use ExmentAdminCore\Admin\Form\Field\UploadField;
use Carbon\Carbon;
use Exceedone\Exment\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Finder\Finder;
use League\Flysystem\PathPrefixer;

/**
 * Class Admin.
 */
class Exment
{
    /**
     * Class loader for plugin class.Dynamic require_once
     *
     * @var ClassLoader
     */
    protected $classLoader;

    /**
     * guard name.
     *
     * @var string
     */
    protected $guard;


    public function __construct()
    {
        $this->classLoader = new ClassLoader();
        $this->classLoader->register();
    }


    /**
     * Get class loader.
     *
     * @return ClassLoader
     */
    public function classLoader()
    {
        return $this->classLoader;
    }

    /**
     * Left sider-bar menu.
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    public function menu()
    {
        // the menus the login user sees (Services\MenuVisibility)
        $user = \Admin::user();
        if (!isset($user)) {
            return (new Menu())->toTree();
        }
        return \Exceedone\Exment\Services\MenuVisibility::forUser($user)->tree();
    }

    /**
     * Render the left sidebar menu to HTML, cached per user.
     *
     * The rendered markup is identical for any request by the same user until the menu or the
     * user's permissions change, so it is cached instead of re-rendering the recursive blade +
     * per-node visible() permission check on every page load.
     *
     * Cache key is fail-safe (not flush-dependent): it embeds a hash of the menu tree (changes when
     * any menu/table/plugin/view that feeds it changes — allNodes is rebuilt), the user id, the
     * permission/organization/api availability flags, the locale, and the request host (admin_url is
     * absolute). A coarse 30-minute time bucket bounds staleness if a rare role/membership change
     * misses the model-save cache flush — page-level authority is enforced independently, so a stale
     * menu can at worst show a link that then 403s, never grant access.
     *
     * @return string
     */
    public function sidebarMenuHtml()
    {
        $user = $this->user();
        if (is_null($user)) {
            return '';
        }

        $tree = $this->menu();

        // the site design (ISS03011): the menu of the settings or of the screens of every day
        $area = null;
        if (\Exceedone\Exment\Services\Site\SiteMenu::enabled()) {
            $area = \Exceedone\Exment\Services\Site\SiteMenu::currentArea();
            $whole = $tree;
            $tree = \Exceedone\Exment\Services\Site\SiteMenu::filter($tree, $area);
            // the folders of the settings on the site: the link to the rest of them in the admin screens
            if ($area === \Exceedone\Exment\Services\Site\AreaMap::SITE) {
                $tree = \Exceedone\Exment\Services\Site\SiteMenu::withLinksToTheSettings($tree, $whole);
            }
        }
        // a group with one menu the user sees: that menu in its place (only the drawing)
        $tree = \Exceedone\Exment\Services\MenuVisibility::withoutGroupsOfOne($tree);

        $key = 'exment_sidebar_menu_html_' . md5(strval(json_encode([
            $tree,
            $area,
            $user instanceof \Exceedone\Exment\Model\LoginUser ? $user->getUserId() : array_get($user, 'id'),
            System::permission_available(),
            System::organization_available(),
            System::api_available(),
            app()->getLocale(),
            request()->getSchemeAndHttpHost(),
            floor(time() / 1800),
        ])));

        return System::cache($key, function () use ($tree) {
            $html = '';
            foreach ($tree as $item) {
                $html .= view('admin::partials.menu', ['item' => $item])->render();
            }
            return $html;
        });
    }


    /**
     * Error handling.
     * Now we created \Exceedone\Exment\Exceptions\Handler,
     * so we want to write logic on that class,
     * But we wrote manual calling this function..
     *
     * @param \Illuminate\Http\Request $request
     * @param \Exception $exception
     * @param \Illuminate\Http\Response $callback
     * @return mixed
     */
    public function error($request, $exception, $callback)
    {
        // the answer of a feature not used, or not allowed (Services\Features::deny()), thrown: as it is
        if ($exception instanceof \Illuminate\Http\Exceptions\HttpResponseException
            && $exception->getResponse()->headers->has(\Exceedone\Exment\Services\Features::DENIED_HEADER)) {
            return $exception->getResponse();
        }
        // a table being prepared (created as physical a few seconds ago): "try again", on every screen and the API
        if ($exception instanceof \Exceedone\Exment\Exceptions\TableInitializingException) {
            return $this->tableInitializing($request, $exception);
        }
        // hybrid storage (02 §16): a refused change of a screen (e.g. a column change a physical table cannot take)
        // is told to the user on the screen they came from, not shown as a server error. A refused READ of a page
        // and the API keep their own answers (the API's is in storageRefusal() too, for the exception handler).
        if (!$this->isApiEndpoint() && !is_null($refusal = $this->storageRefusal($request, $exception))) {
            return $refusal;
        }
        // the form of a record that exists, cut (max_input_vars): the field that says it is an update is
        // dropped too, so no route takes it. Or a form larger than post_max_size: nothing of it arrived
        $message = null;
        $isEndMissing = false;
        $isTooLarge = $exception instanceof \Illuminate\Http\Exceptions\PostTooLargeException;
        if ($isTooLarge) {
            $message = function () use ($request) {
                return \Exceedone\Exment\Services\InputCut::messageTooLarge($request);
            };
        } elseif ($exception instanceof \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException && !is_null($cause = \Exceedone\Exment\Services\InputCut::cause($request))) {
            $isEndMissing = $cause === \Exceedone\Exment\Services\InputCut::FIELDS;
            $message = function () use ($request, $cause) {
                return \Exceedone\Exment\Services\InputCut::message($request, $cause);
            };
        }
        if (!is_null($message)) {
            $answer = function ($request) use ($message, $isEndMissing, $isTooLarge) {
                if ($isTooLarge && !is_null($response = $this->inputTooLargeResponse($request, $message))) {
                    return $response;
                }
                return $this->inputCutResponse($request, $message, $isEndMissing);
            };
            if ($this->isApiEndpoint()) {
                return $answer($request);
            }
            // through the session, so that the message gets to the page
            return (new \Illuminate\Pipeline\Pipeline(app()))->send($request)
                ->through(app('router')->resolveMiddleware(['adminweb'], [\Exceedone\Exment\Middleware\RefuseCutInput::class, \Exceedone\Exment\Middleware\VerifyCsrfToken::class, \Illuminate\Routing\Middleware\SubstituteBindings::class]))
                ->then($answer);
        }
        try {
            // Api is default callback
            if ($this->isApiEndpoint()) {
                // @phpstan-ignore-next-line
                return $callback($request, $exception);
            }

            /** @phpstan-ignore-next-line not implement MaintenanceModeException in laravel 10 */
            if ($exception instanceof \Illuminate\Foundation\Http\Exceptions\MaintenanceModeException) {
                $errorController = app(\Exceedone\Exment\Controllers\ErrorController::class);
                return $errorController->maintenance();
            }

            // the form token is expired or missing: the request was not run. A script gets 419; a
            // page (also through pjax) goes back with the message, never an error page with 200.
            if ($exception instanceof \Illuminate\Session\TokenMismatchException) {
                // the token is checked before the middleware that sets the language of the user
                // (exment.user-locale) runs: set it here, so the message is in that language
                $this->applyUserLocale($request);
                if (!$request->pjax() && ($request->ajax() || $request->expectsJson())) {
                    return response()->json(['message' => exmtrans('common.message.csrf_error')], 419);
                }
                admin_error(exmtrans('common.error'), exmtrans('error.expired_error_reinput'));
                // what was typed comes back with the page (no password, token or file)
                $input = static::inputToKeep($request->all());
                if ($this->isPublicFormEndpoint()) {
                    $public_form = PublicForm::getPublicFormByRequest();
                    return ($public_form ? redirect($public_form->getUrl()) : back())->withInput($input);
                }
                return back()->withInput($input);
            }

            if ($this->isPublicFormEndpoint()) {
                // @phpstan-ignore-next-line
                return $callback($request, $exception);
            }

            // the place of the files cannot be reached: said in plain words (the exception itself is in the log)
            $unreachable = $this->isFileStorageUnreachable($exception) ? exmtrans('error.file_storage_unreachable') : null;

            if (!$request->pjax() && $request->ajax()) {
                if (!is_null($unreachable)) {
                    return getAjaxResponse(['result' => false, 'toastr' => $unreachable, 'errors' => []]);
                }
                // if memory error, throw ajax response
                if (strpos($exception->getMessage(), 'Allowed memory size of') === 0) {
                    $manualUrl = getManualUrl('quickstart_more');
                    return getAjaxResponse([
                        'result'  => false,
                        'errors' => ['import_error_message' => ['type' => 'input', 'message' => exmtrans('error.memory_leak', ['url' => $manualUrl]) ]],
                    ]);
                }
                if ($exception->getCode() == ErrorCode::ERROR_CODE_VALIDATION_FAILED) {
                    return getAjaxResponse([
                        'result' => false,
                        'toastr' => $exception->getMessage(),
                        'errors' => [
                            'import_error_message' => [
                                'type' => 'input',
                                'message' => $exception->getMessage(),
                            ],
                        ],
                    ]);
                }

                // @phpstan-ignore-next-line
                return $callback($request, $exception);
            }

            // an xlsx export too large, not started: the list of the table (the URL of the export without its
            // parameters, the view kept) with the message, also when the URL was opened directly (no referer)
            if ($exception instanceof \Exceedone\Exment\Exceptions\ExportTooLargeException) {
                admin_toastr($exception->getMessage(), 'error', ['timeOut' => 20000]);
                return redirect($this->urlWithoutExport($request));
            }

            // the memory ran out while an xlsx export was made: the list with the message too. PHP is ending, so the
            // session is saved here
            if (!is_null($message = \Exceedone\Exment\Services\DataImportExport\ExportMemory::message($exception))) {
                admin_toastr($message, 'error', ['timeOut' => 20000]);
                session()->save();
                return redirect($this->urlWithoutExport($request));
            }

            // a refusal for the user (ErrorCode::ERROR_CODE_VALIDATION_FAILED): its message, back
            if ($exception->getCode() == ErrorCode::ERROR_CODE_VALIDATION_FAILED) {
                admin_toastr($exception->getMessage(), 'error');
                return redirect($request->header('referer', '/'))->withInput();
            }

            // whether has User
            $user = \Exment::user();
            if (!$user) {
                // @phpstan-ignore-next-line
                return $callback($request, $exception);
            }

            // what asked for a file (a picture of a page, "save as") must not get a page instead of it, with 200:
            // the number of an error and nothing else, as for a file that is not there. The exception is in the log.
            // (A form sent, the selected files as a zip: the page with the message, with the number)
            if ($request->isMethodSafe() && \Exceedone\Exment\Controllers\ErrorController::isOfAFile($request, $exception)) {
                return response('', 500);
            }

            $errorController = app(\Exceedone\Exment\Controllers\ErrorController::class);
            return $errorController->error($request, $exception, $unreachable);
        } catch (\Exception $ex) {
            // @phpstan-ignore-next-line
            return $callback($request, $exception);
        } catch (\Throwable $e) {
            // @phpstan-ignore-next-line
            return $callback($request, $exception);
        }
    }

    /**
     * Whether an exception comes from a place of the files (SFTP, FTP, S3, Azure) that cannot be reached: no connection, or
     * the login of Exment to it was refused.
     */
    public function isFileStorageUnreachable(\Throwable $exception): bool
    {
        $ofFiles = false;
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            $ofFiles = $ofFiles || $cause instanceof \League\Flysystem\FilesystemException;
            if ($cause instanceof \League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost
                || $cause instanceof \League\Flysystem\PhpseclibV3\UnableToAuthenticate
                || $cause instanceof \League\Flysystem\PhpseclibV3\UnableToEstablishAuthenticityOfHost
                || $cause instanceof \League\Flysystem\PhpseclibV3\UnableToLoadPrivateKey
                || $cause instanceof \League\Flysystem\Ftp\FtpConnectionException
                || ($ofFiles && $cause instanceof \GuzzleHttp\Exception\ConnectException)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The list an export was started from: its URL without the parameters of the export.
     *
     * @param \Illuminate\Http\Request $request
     */
    protected function urlWithoutExport($request): string
    {
        $query = array_diff_key($request->query(), array_flip(['_export_', 'action', 'format', 'temp', 'add_comment', 'timezone', 'plugin_uuid', '_pjax']));
        return $request->url() . (count($query) > 0 ? '?' . http_build_query($query) : '');
    }

    /**
     // Laravel facade Auth not recognized
     * get user. Use "Auth::shouldUse", so get only logined user.
     */
    // @phpstan-ignore-next-line
    public function user($guards = null)
    {
        return \Auth::guard($this->guard)->user();
    }


    /**
     * The answer to a form that arrived cut (Services\InputCut): nothing was saved. A script gets 413; a
     * page (also through pjax) goes back with the message and what arrived.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure(): string $message made when the language of the user is set
     * @param bool $isEndMissing whether fields are missing in what arrived
     * @return \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse
     */
    public function inputCutResponse($request, \Closure $message, bool $isEndMissing = false)
    {
        $isApi = $this->isApiEndpoint();
        if (!$isApi) {
            $this->applyUserLocale($request);
        }
        $message = $message();
        if ($isApi || (!$request->pjax() && ($request->ajax() || $request->expectsJson()))) {
            return response()->json(['result' => false, 'message' => $message, 'toastr' => $message, 'errors' => []], 413);
        }
        $input = static::inputToKeep(\Exceedone\Exment\Services\InputCut::inputToKeep($request->all()));
        if ($this->isPublicFormEndpoint()) {
            $public_form = PublicForm::getPublicFormByRequest();
            $response = ($public_form ? redirect($public_form->getUrl()) : back())->withInput($input);
        } else {
            // another form (permissions, settings) is shown as it is saved: with a part of what was sent, the
            // next save would take away the rest
            $form = \Exceedone\Exment\Services\InputCut::formUrl($request);
            // the login is checked after this: what somebody else sends is not kept
            $response = $form && $this->isLoggedIn() ? redirect($form)->withInput($input) : null;
        }
        if (isset($response) && $isEndMissing) {
            $space = in_array(app()->getLocale(), ['ja', 'zh_CN'], true) ? '' : ' ';
            $message .= $space . exmtrans('error.input_cut_kept');
        }
        admin_error(exmtrans('common.error'), $message);
        return $response ?? back();
    }

    /**
     * The answer to a form larger than post_max_size when what was typed can stay with the user (nothing of it arrived,
     * so it cannot be given back). With pjax: 413 with the message, the page stays (form_limit.js). A public form: a page
     * with the message and the way back in the browser, which has what was typed. Null: another form.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure(): string $message made when the language of the user is set
     * @return \Illuminate\Http\JsonResponse|\Illuminate\Http\Response|null
     */
    protected function inputTooLargeResponse($request, \Closure $message)
    {
        // PHP warned about the size into the page (display_errors): the status cannot be given any more, the way back can
        if (PHP_SAPI !== 'cli' && headers_sent()) {
            return null;
        }
        if ($request->pjax()) {
            $this->applyUserLocale($request);
            return response()->json(['result' => false, 'message' => $message()], 413);
        }
        if ($request->ajax() || $request->expectsJson() || !$this->isPublicFormEndpoint() || is_null($public_form = PublicForm::getPublicFormByRequest())) {
            return null;
        }
        $this->applyUserLocale($request);
        $content = new \Exceedone\Exment\Form\PublicContent();
        $public_form->setContentOption($content);
        $content->row(view('exment::public-form.too_large', ['message' => $message()]));
        return response($content->render(), 413);
    }

    /**
     * Whether somebody is logged in, also before the middleware of the login (admin.auth) runs.
     */
    protected function isLoggedIn(): bool
    {
        try {
            return !is_null($this->user());
        } catch (\Throwable $ex) {
            return false;
        }
    }

    /**
     * Use the language of the user of the request (as the middleware exment.user-locale does), for
     * a message made before that middleware runs. The language of the site when it cannot be known.
     *
     * @param \Illuminate\Http\Request $request
     */
    protected function applyUserLocale($request): void
    {
        try {
            $user = $this->user();
        } catch (\Throwable $ex) {
            $user = null;
        }
        try {
            \Exceedone\Exment\Services\UserLocale::apply(\Exceedone\Exment\Services\UserLocale::resolve($user, $request));
        } catch (\Throwable $ex) {
            // before the installation etc.: the language of the site
        }
    }

    /**
     * set gurad info.
     */
    // @phpstan-ignore-next-line
    public function setGuard(string $guard)
    {
        $this->guard = $guard;
        \Auth::shouldUse($guard);
    }

    /**
     * The guard user() reads, for code that has to reach the same guard instance.
     */
    // @phpstan-ignore-next-line
    public function getGuard()
    {
        return $this->guard;
    }

    /**
     * Get User Model's ID
     * This function name defines Custom value's user and login user. But this function always return Custom value's user
     * @return string|int|null
     */
    public function getUserId()
    {
        // whether has User
        $user = \Exment::user();
        if (empty($user)) {
            return null;
        }

        return $user->getUserId();
    }


    // @phpstan-ignore-next-line
    public function getRender($grid): ?string
    {
        if ($grid instanceof Renderable) {
            return $grid->render();
        }

        if ($grid instanceof Htmlable) {
            return $grid->toHtml();
        }

        return $grid;
    }


    /**
     * get exment version
     */
    // @phpstan-ignore-next-line
    public function version($getFromComposer = true)
    {
        list($latest, $current) = $this->getExmentVersion($getFromComposer);
        return $current;
    }


    /**
     * fn(): array{0: ?string, 1: ?string}|null — [latest, current], or null for Exment's own
     * reading (composer and packagist).
     *
     * @var callable|null
     */
    protected static $versionResolver;

    /** @var callable|null fn(): string — the page where the site is updated */
    protected static $versionUpdateUrlResolver;

    public static function resolveVersionUsing(?callable $resolver): void
    {
        static::$versionResolver = $resolver;
    }

    public static function versionUpdateUrlUsing(?callable $resolver): void
    {
        static::$versionUpdateUrlResolver = $resolver;
    }

    /**
     * The page where the site is updated (the system settings, or the application's).
     */
    public function versionUpdateUrl(): string
    {
        if (!is_null(static::$versionUpdateUrlResolver)) {
            return strval(call_user_func(static::$versionUpdateUrlResolver));
        }
        return admin_url('system');
    }

    /** The most days a new version may wait before it is told (update_notice_days). */
    public const UPDATE_NOTICE_DAYS_MAX = 90;

    /**
     * The days a new version waits after its release before it is told (ISS02936): the system
     * setting update_notice_days, 0 (at once) when it is not set.
     */
    public function updateNoticeDays(): int
    {
        try {
            return max(0, min(static::UPDATE_NOTICE_DAYS_MAX, intval(System::update_notice_days())));
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * getExmentVersion using session and composer
     *
     * @return array $latest: new version in package, $current: this version in server
     */
    // @phpstan-ignore-next-line
    public function getExmentVersion($getFromComposer = true)
    {
        // an application that knows its version itself (resolveVersionUsing())
        if (!is_null(static::$versionResolver)) {
            $resolved = call_user_func(static::$versionResolver);
            if (is_array($resolved)) {
                return $resolved;
            }
        }

        try {
            try {
                $version_json = Cache::get(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION);
            } catch (\Exception $e) {
            }

            $latest = null;
            $current = null;
            $waitDays = $this->updateNoticeDays();
            if (isset($version_json)) {
                $version = json_decode_ex($version_json, true);
                // the cache of another setting of the days: packagist is asked again (once)
                // @phpstan-ignore-next-line
                if (intval(array_get($version, 'wait_days', 0)) === $waitDays) {
                    // @phpstan-ignore-next-line
                    $latest = array_get($version, 'latest');
                    // @phpstan-ignore-next-line
                    $current = array_get($version, 'current');
                } else {
                    Cache::forget(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION);
                    Cache::forget(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION_EXECUTE);
                }
            }

            if ((empty($latest) || empty($current))) {
                // get current version from composer.lock
                $current = $this->getVersionFromComposerLock();
                if (is_null($current)) {
                    return [null, null];
                }

                // if outside api is not permitted, return only current
                if (!System::outside_api() || !$getFromComposer) {
                    return [null, $current];
                }

                // if already executed
                if (Cache::has(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION_EXECUTE)) {
                    return [null, $current];
                }

                //// get latest version
                $json = $this->fetchPackagistJson();

                \Exceedone\Exment\Services\PlainCache::put(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION_EXECUTE, true, Define::CACHE_CLEAR_MINUTE);

                if (!is_array($json) || empty($json)) {
                    return [null, null];
                }
                $packages = array_get($json, 'package.versions');
                if (!$packages) {
                    return [null, null];
                }

                // pick the latest STABLE version (semantic compare; skip dev / branch-alias / pre-release),
                // released at least update_notice_days ago
                $latest = $this->pickLatestStableVersion($packages, $waitDays);
                // and the latest of each line ("7.3" => "v7.3.11"): the line of exment:upgrade
                $lineLatests = $this->pickLatestStableVersionsByLine($packages, $waitDays);

                // what the latest version requires, and whether "composer update" can reach it
                // with the ranges of the site's composer.json
                $latestRequires = $this->pickUpdateRequires(is_null($latest) ? null : array_get($packages, $latest));
                $needsManual = $this->isUnreachableByComposerUpdate($latest, $latestRequires, $this->getRootComposerJson());

                try {
                    \Exceedone\Exment\Services\PlainCache::put(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION, json_encode([
                        'latest' => $latest,
                        'current' => $current,
                        'latest_requires' => $latestRequires,
                        'needs_manual' => $needsManual,
                        'line_latests' => $lineLatests,
                        'wait_days' => $waitDays,
                    ]), Define::CACHE_CLEAR_MINUTE);
                } catch (\Exception $e) {
                }
            }
        } catch (\Exception $e) {
            \Exceedone\Exment\Services\PlainCache::put(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION_EXECUTE, true, Define::CACHE_CLEAR_MINUTE);
        }

        return [$latest ?? null, $current ?? null];
    }

    /**
     * fn(): array|null — the decoded packagist JSON of exment, in place of the request (tests).
     *
     * @var callable|null
     */
    protected static $packagistJsonResolver;

    /**
     * fn(): array|null — the decoded root composer.json, in place of base_path('composer.json') (tests).
     *
     * @var callable|null
     */
    protected static $rootComposerJsonResolver;

    public static function packagistJsonUsing(?callable $resolver): void
    {
        static::$packagistJsonResolver = $resolver;
    }

    public static function rootComposerJsonUsing(?callable $resolver): void
    {
        static::$rootComposerJsonResolver = $resolver;
    }

    /**
     * The packagist JSON of exment, decoded, in the form of the package page JSON:
     * ["package" => ["versions" => ["v7.3.12" => [...], ...]]].
     *
     * Reads the Composer v2 metadata first (Define::COMPOSER_VERSION_CHECK_URL_P2: it shows a new
     * version within minutes of its tag, while the package page JSON may lag some hours), and the
     * package page JSON (Define::COMPOSER_VERSION_CHECK_URL) when the p2 metadata cannot be read.
     *
     * @return array<mixed>|null null when neither could be read
     */
    public function fetchPackagistJson(): ?array
    {
        if (!is_null(static::$packagistJsonResolver)) {
            $json = call_user_func(static::$packagistJsonResolver);
            return is_array($json) ? $json : null;
        }

        $versions = $this->versionsFromP2Json($this->requestPackagistJson(Define::COMPOSER_VERSION_CHECK_URL_P2));
        if (!empty($versions)) {
            return ['package' => ['versions' => $versions]];
        }

        // the p2 metadata could not be read: the package page JSON
        $json = $this->requestPackagistJson(Define::COMPOSER_VERSION_CHECK_URL);
        if (!is_array($json) || !is_array(array_get($json, 'package.versions'))) {
            return null;
        }
        return $json;
    }

    /**
     * GET a JSON of packagist, decoded (a short timeout: the screens wait for it).
     *
     * @return array<mixed>|null null on an error, a status other than 200, or a body that is not JSON
     */
    protected function requestPackagistJson(string $url): ?array
    {
        try {
            $response = \Illuminate\Support\Facades\Http::timeout(3) // Response timeout
                ->connectTimeout(3) // Connection timeout
                ->acceptJson()
                ->get($url);
            if ($response->status() != 200) {
                return null;
            }
            $json = json_decode_ex($response->body(), true);
            return is_array($json) ? $json : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The versions of exceedone/exment in a Composer v2 metadata JSON (repo.packagist.org/p2/...),
     * keyed by the version as the package page JSON is: ["v7.3.12" => [...], ...].
     *
     * @param array<mixed>|null $json the decoded p2 JSON
     * @return array<string, array<mixed>>|null null when the JSON has no version of exment
     */
    public function versionsFromP2Json(?array $json): ?array
    {
        if (!is_array($json)) {
            return null;
        }
        $list = $json['packages'][Define::COMPOSER_PACKAGE_NAME] ?? null;
        if (!is_array($list) || empty($list)) {
            return null;
        }
        if (($json['minified'] ?? null) === 'composer/2.0') {
            $list = static::expandComposerMinified($list);
        }

        $versions = [];
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $version = $entry['version'] ?? null;
            if (!is_string($version) || $version === '') {
                continue;
            }
            $versions[$version] = $entry;
        }
        return empty($versions) ? null : $versions;
    }

    /**
     * Expand the versions of a minified Composer v2 metadata ("minified": "composer/2.0"), as
     * Composer\MetadataMinifier\MetadataMinifier::expand() does: the first entry is whole; each
     * next entry holds only the keys that differ from the entry before it, and "__unset" removes a key.
     *
     * @param array<mixed> $versions the list of "packages.<name>"
     * @return array<int, array<mixed>>
     */
    public static function expandComposerMinified(array $versions): array
    {
        $expanded = [];
        $expandedVersion = null;
        foreach ($versions as $versionData) {
            if (!is_array($versionData)) {
                continue;
            }
            if (is_null($expandedVersion)) {
                $expandedVersion = $versionData;
                $expanded[] = $expandedVersion;
                continue;
            }

            foreach ($versionData as $key => $value) {
                if ($value === '__unset') {
                    unset($expandedVersion[$key]);
                } else {
                    $expandedVersion[$key] = $value;
                }
            }
            $expanded[] = $expandedVersion;
        }
        return $expanded;
    }

    /**
     * The root composer.json of the site (base_path('composer.json')), decoded.
     *
     * @return array<mixed>|null null when it is missing or cannot be read
     */
    public function getRootComposerJson(): ?array
    {
        if (!is_null(static::$rootComposerJsonResolver)) {
            $json = call_user_func(static::$rootComposerJsonResolver);
            return is_array($json) ? $json : null;
        }

        try {
            $path = base_path('composer.json');
            if (!is_file($path) || !is_readable($path)) {
                return null;
            }
            $contents = @file_get_contents($path);
            if (!is_string($contents) || $contents === '') {
                return null;
            }
            $json = json_decode($contents, true);
            return is_array($json) ? $json : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The requirements of a packagist version entry that decide whether "composer update"
     * can reach it: exceedone/exment-admin-core (and exceedone/exment, when a version names it).
     *
     * @param mixed $package one entry of packagist "package.versions"
     * @return array<string, string>
     */
    public function pickUpdateRequires($package): array
    {
        $require = is_array($package) ? array_get($package, 'require') : null;
        if (!is_array($require)) {
            return [];
        }

        $result = [];
        foreach ([Define::COMPOSER_PACKAGE_NAME_EXMENT_ADMIN, Define::COMPOSER_PACKAGE_NAME] as $name) {
            if (isset($require[$name]) && is_string($require[$name]) && $require[$name] !== '') {
                $result[$name] = $require[$name];
            }
        }
        return $result;
    }

    /**
     * Whether "composer update" cannot reach the version $latest with the ranges the root
     * composer.json gives exceedone/exment and exceedone/exment-admin-core.
     * False whenever it cannot be told (no version, no composer.json, a range that is not read).
     *
     * @param string|null $latest the version (packagist key, e.g. "v7.3.0")
     * @param array<string, string> $latestRequires what that version requires (pickUpdateRequires())
     * @param array<mixed>|null $rootComposer the decoded root composer.json
     */
    public function isUnreachableByComposerUpdate(?string $latest, array $latestRequires, ?array $rootComposer): bool
    {
        if (is_null($latest) || $latest === '' || !is_array($rootComposer)) {
            return false;
        }
        $rootRequire = array_get($rootComposer, 'require');
        if (!is_array($rootRequire)) {
            return false;
        }

        try {
            $parser = new \Composer\Semver\VersionParser();

            // the range of exment itself in the root
            $rootExment = array_get($rootRequire, Define::COMPOSER_PACKAGE_NAME);
            if (is_string($rootExment) && $rootExment !== '') {
                if (!\Composer\Semver\Semver::satisfies($latest, $rootExment)) {
                    return true;
                }
            }

            // a package the latest version requires, whose range in the root does not meet it
            foreach ($latestRequires as $name => $required) {
                $rootRange = array_get($rootRequire, $name);
                if (!is_string($rootRange) || $rootRange === '' || $required === '' || $required === 'self.version') {
                    continue;
                }
                if (!\Composer\Semver\Intervals::haveIntersections($parser->parseConstraints($rootRange), $parser->parseConstraints($required))) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            return false;
        }

        return false;
    }

    /**
     * Whether the latest version cannot be installed with "composer update" alone: the site's
     * composer.json has to be changed by the steps of the manual (getManualUpdatePath()).
     * Uses the version information of the cache (getExmentVersion()); false when it is not known.
     *
     * @param bool $getFromComposer whether packagist may be asked, when the cache has nothing
     */
    public function needsManualUpdate(bool $getFromComposer = true): bool
    {
        try {
            if (!is_null(static::$versionResolver)) {
                $resolved = call_user_func(static::$versionResolver);
                if (is_array($resolved)) {
                    return boolval($resolved[2] ?? false);
                }
            }

            list($latest, $current) = $this->getExmentVersion($getFromComposer);
            if (empty($latest)) {
                return false;
            }

            $version = json_decode_ex(Cache::get(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION) ?? '', true);
            if (!is_array($version) || array_get($version, 'latest') !== $latest) {
                return false;
            }

            $latestRequires = array_get($version, 'latest_requires');
            if (is_array($latestRequires)) {
                // read the composer.json again: it may have been changed since the cache
                return $this->isUnreachableByComposerUpdate($latest, $latestRequires, $this->getRootComposerJson());
            }
            return boolval(array_get($version, 'needs_manual', false));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The page of the manual with the steps of the update to $version: "update/v7_3_0" for 7.3.x.
     *
     * @param string|null $version
     */
    public function getManualUpdatePath(?string $version): string
    {
        if (preg_match('/^v?(\d+)\.(\d+)/i', trim((string) $version), $match) === 1) {
            return 'update/v' . intval($match[1]) . '_' . intval($match[2]) . '_0';
        }
        return 'update';
    }

    /**
     * The notice that $version cannot be installed with "composer update" alone (plain text).
     *
     * @param string|null $version
     */
    public function getManualUpdateNotice(?string $version): string
    {
        return strval(exmtrans('system.version_needs_manual', ['version' => ltrim((string) $version, 'vV')]));
    }

    /**
     * The lines that tell that the newest known version cannot be installed with "composer update"
     * alone (the notice, and the page of the manual), for the console (exment:update).
     * Empty when it can, when it is not known (no cache and outside_api off, no network), or on any error.
     *
     * @return array<int, string>
     */
    public function getManualUpdateNoticeLines(): array
    {
        try {
            // packagist is asked only when the site permits it; otherwise what the cache has
            $getFromComposer = false;
            try {
                $getFromComposer = boolval(System::outside_api());
            } catch (\Throwable $e) {
            }

            $latest = $this->getExmentVersion($getFromComposer)[0] ?? null;
            if (empty($latest)) {
                return [];
            }
            // the installed version, read again: this command runs after "composer update"
            $installed = $this->getVersionFromComposerLock();
            // nothing to tell when the installed one is the latest, newer (a pre-release), or a
            // development install (a branch: not updated with composer update to a release anyway)
            if (!is_null($installed) && in_array($this->classifyVersion($latest, $installed), [SystemVersion::LATEST, SystemVersion::PRE_RELEASE, SystemVersion::DEV], true)) {
                return [];
            }
            if (!$this->needsManualUpdate(false)) {
                return [];
            }

            return [
                $this->getManualUpdateNotice($latest),
                $this->getManualUrl($this->getManualUpdatePath($latest)),
            ];
        } catch (\Throwable $e) {
            return [];
        }
    }


    /**
     * The screen design fixed by the server (config exment.ui_design,
     * .env EXMENT_UI_DESIGN).
     *
     * @return string|null "modern" or "classic" when the server fixes it, null when it is not set (or not one of the two)
     */
    public function getUiDesignForced(): ?string
    {
        $config = config('exment.ui_design');
        if (!is_string($config)) {
            return null;
        }

        $config = strtolower(trim($config));
        return in_array($config, Define::SYSTEM_UI_DESIGN, true) ? $config : null;
    }

    /**
     * The screen design in effect: "modern" or "classic".
     * The value fixed by the server wins; without it, the system setting decides.
     *
     * @return string
     */
    public function getUiDesign(): string
    {
        $forced = $this->getUiDesignForced();
        if (!is_null($forced)) {
            return $forced;
        }

        $default = Define::SYSTEM_UI_DESIGN[0];
        try {
            $value = System::ui_design();
        } catch (\Exception $ex) {
            // The system table cannot be read (e.g. before the install).
            return $default;
        }

        return in_array($value, Define::SYSTEM_UI_DESIGN, true) ? $value : $default;
    }

    /**
     * Whether the "modern" stylesheet is loaded.
     * This is the one place that answers the question: the admin pages
     * (Middleware\Bootstrap) and the login layout both ask here.
     *
     * @return bool
     */
    public function isModernUi(): bool
    {
        return $this->getUiDesign() === 'modern';
    }

    /** @var array<string, string|null> composer.lock path + mtime => the version of Exment in it */
    protected static $composerLockVersions = [];

    /**
     * The version of Exment written in composer.lock.
     * Read once per process, and kept in the cache while composer.lock is unchanged: the file is
     * large, and a page asked for it several times on each request (ISS00413).
     *
     * @return string|null
     */
    public function getVersionFromComposerLock(): ?string
    {
        $composer_lock = base_path('composer.lock');
        if (!\File::exists($composer_lock)) {
            return null;
        }
        $key = $composer_lock . ':' . @filemtime($composer_lock);
        if (array_key_exists($key, static::$composerLockVersions)) {
            return static::$composerLockVersions[$key];
        }

        $cacheKey = 'exment_composer_lock_version_' . md5($key);
        try {
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                return static::$composerLockVersions[$key] = $cached;
            }
        } catch (\Exception $e) {
        }

        $version = null;
        $json = json_decode_ex(\File::get($composer_lock), true);
        if (is_array($json)) {
            // @phpstan-ignore-next-line
            $exment = collect(array_get($json, 'packages'))->first(function ($package) {
                return array_get($package, 'name') == Define::COMPOSER_PACKAGE_NAME;
            });
            $version = isset($exment) ? array_get($exment, 'version') : null;
        }

        if (is_string($version) && $version !== '') {
            try {
                \Exceedone\Exment\Services\PlainCache::put($cacheKey, $version);
            } catch (\Exception $e) {
            }
        }
        return static::$composerLockVersions[$key] = $version;
    }

    /**
     * getExmentCurrentVersion
     *
     * @return string|null this version in server
     */
    public function getExmentCurrentVersion()
    {
        // asked twice on each page (the scripts of the page): once for the application
        if (!$this->currentVersionRead) {
            $this->currentVersion = $this->getExmentVersion(false)[1];
            $this->currentVersionRead = true;
        }
        return $this->currentVersion;
    }

    /** @var string|null the version of Exment on this server (getExmentCurrentVersion()) */
    protected $currentVersion;

    /** @var bool whether $currentVersion was read */
    protected $currentVersionRead = false;


    /**
     * check exment's next version
     *
     * @return int $latest: new version in package, $current: this version in server
     */
    public function checkLatestVersion()
    {
        list($latest, $current) = $this->getExmentVersion();

        return $this->classifyVersion($latest, $current);
    }

    /**
     * Classify the installed version against the latest available version.
     * Pure logic (no I/O), extracted so it can be unit tested.
     *
     * @param string|null $latest  latest available version (tag), may be null
     * @param string|null $current installed version (tag), may be null
     * @return int SystemVersion::*
     */
    public function classifyVersion($latest, $current): int
    {
        // cast before trim, and strip only the LEADING "v" prefix.
        // ($latest / $current can be null when outside_api is off / offline / api error;
        //  trim(..., 'v') would also strip a trailing "v", corrupting "*-dev" branch versions.)
        $latest = ltrim((string)($latest ?? ''), 'vV');
        $current = ltrim((string)($current ?? ''), 'vV');

        if ($latest === '' || $current === '') {
            return SystemVersion::ERROR;
        }
        // development / branch-alias installs are not compared against released versions
        if ($this->isDevVersion($current)) {
            return SystemVersion::DEV;
        }
        // a pre-release (7.3.0-rc1) newer than the latest stable version (7.2.8): not "the latest",
        // and no update either
        if ($this->isPreReleaseVersion($current) && version_compare($latest, $current, '<')) {
            return SystemVersion::PRE_RELEASE;
        }
        // LATEST when the installed version is at least as new as the latest released one
        if (version_compare($latest, $current, '<=')) {
            return SystemVersion::LATEST;
        }
        return SystemVersion::HAS_NEXT;
    }

    /**
     * Whether the given version is a pre-release: alpha, beta or RC (7.3.0-rc1, 7.3.0-beta2).
     *
     * @param string|null $version
     * @return bool
     */
    public function isPreReleaseVersion($version): bool
    {
        $version = ltrim((string)($version ?? ''), 'vV');
        return preg_match('/\d[-.]?(alpha|beta|rc)\.?\d*$/i', $version) === 1;
    }

    /**
     * Whether the given version string represents a development / branch-alias build.
     * Covers: dev-main, dev-xxx, 6.x-dev, 6.2.x-dev, 9999999-dev, *-dev
     *
     * @param string|null $version
     * @return bool
     */
    public function isDevVersion($version): bool
    {
        // strip only the leading "v" prefix (a "*-dev" version ends in "v")
        $version = ltrim((string)($version ?? ''), 'vV');

        return strpos($version, 'dev-') === 0
            || strpos($version, '9999999') === 0
            || preg_match('/-dev$/i', $version) === 1;
    }

    /**
     * Whether a packagist version entry was released less than $days days ago (its "time").
     *
     * @param mixed $package
     */
    public static function releasedWithinDays($package, int $days): bool
    {
        $time = strval(array_get(is_array($package) ? $package : [], 'time', ''));
        if ($time === '') {
            return false;
        }
        try {
            return \Carbon\Carbon::parse($time)->gt(\Carbon\Carbon::now()->subDays($days));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Pick the latest STABLE version key from a packagist "package.versions" map.
     * Compares semantically (so "6.2.10" ranks above "6.2.9") and skips
     * dev / branch-alias / pre-release (alpha/beta/RC) entries.
     *
     * @param array<string,mixed>|null $packages
     * @param int $waitDays the versions released less than these days ago are skipped (update_notice_days)
     * @return string|null
     */
    public function pickLatestStableVersion($packages, int $waitDays = 0)
    {
        if (empty($packages)) {
            return null;
        }

        $sorted = collect($packages)->sort(function ($a, $b) {
            return version_compare(
                (string) array_get($b, 'version_normalized'),
                (string) array_get($a, 'version_normalized')
            );
        });

        foreach ($sorted as $key => $package) {
            $key = (string) $key;
            $normalized = (string) array_get($package, 'version_normalized', $key);
            // skip dev branches and pre-releases (dev / alpha / beta / RC).
            // NB: "-patch" / "-pl" are STABLE in composer, so only known unstable flags are excluded.
            if ($normalized === ''
                || strpos($key, 'dev-') === 0
                || preg_match('/-(dev|alpha|beta|rc)/i', $normalized) === 1) {
                continue;
            }
            // released less than $waitDays ago: not yet (a version without its time is not held back)
            if ($waitDays > 0 && static::releasedWithinDays($package, $waitDays)) {
                continue;
            }
            return $key;
        }

        return null;
    }

    /**
     * The latest STABLE version of each line (major.minor) in a packagist "package.versions"
     * map: ["7.2" => "v7.2.15", "7.3" => "v7.3.11"]. Skips what pickLatestStableVersion() skips.
     *
     * @param array<string,mixed>|null $packages
     * @param int $waitDays versions released less than this many days ago are left out
     * @return array<string, string>
     */
    public function pickLatestStableVersionsByLine($packages, int $waitDays = 0): array
    {
        $result = [];
        $normalizedOf = [];
        foreach ((array) $packages as $key => $package) {
            $key = (string) $key;
            $normalized = (string) array_get($package, 'version_normalized', $key);
            if ($normalized === ''
                || strpos($key, 'dev-') === 0
                || preg_match('/-(dev|alpha|beta|rc)/i', $normalized) === 1) {
                continue;
            }
            if ($waitDays > 0 && static::releasedWithinDays($package, $waitDays)) {
                continue;
            }
            if (preg_match('/^v?(\d+)\.(\d+)\./i', $normalized, $match) !== 1) {
                continue;
            }
            $line = intval($match[1]) . '.' . intval($match[2]);
            if (!isset($result[$line]) || version_compare($normalized, $normalizedOf[$line], '>')) {
                $result[$line] = $key;
                $normalizedOf[$line] = $normalized;
            }
        }
        return $result;
    }

    /**
     * The latest version of the line $line ("7.3") in the cached version information
     * (getExmentVersion()); null when it is not known.
     */
    public function getLatestVersionOfLine(string $line): ?string
    {
        try {
            $version = json_decode_ex(Cache::get(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION) ?? '', true);
            $lines = is_array($version) ? ($version['line_latests'] ?? null) : null;
            if (!is_array($lines) || !isset($lines[$line]) || !is_string($lines[$line]) || $lines[$line] === '') {
                return null;
            }
            return $lines[$line];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Whether a version newer than the installed one is known in the line $line ("7.3"): what
     * exment:upgrade brings. False when the latest of the line is not known.
     */
    public function hasNewerVersionInLine(string $line): bool
    {
        try {
            // first: it may drop a cache that is no longer valid
            list(, $current) = $this->getExmentVersion(false);
            $lineLatest = $this->getLatestVersionOfLine($line);
            if (is_null($lineLatest)) {
                return false;
            }
            return $this->classifyVersion($lineLatest, $current) === SystemVersion::HAS_NEXT;
        } catch (\Throwable $e) {
            return false;
        }
    }






    // Helper logic ----------------------------------------------------

    // @phpstan-ignore-next-line
    public function getUrlTag(?string $url, ?string $label, $urlTagType, array $attributes = [], array $options = [])
    {
        $options = array_merge(
            [
                'tooltipTitle' => null,
                'notEscape' => false,
            ],
            $options
        );

        if (!boolval($options['notEscape'])) {
            $label = esc_html($label);
        }

        // if disable url tag in request, return only url. (for use modal search)
        if (boolval(System::requestSession(Define::SYSTEM_KEY_SESSION_DISABLE_DATA_URL_TAG))) {
            return view('exment::widgets.url-nottag', [
                'label' => $label,
            ])->render();
        }

        $href = $url;
        if ($urlTagType == UrlTagType::MODAL) {
            $url .= '?modal=1';
            $href = 'javascript:void(0);';
            $options['tooltipTitle'] = exmtrans('custom_value.data_detail');

            $attributes['data-widgetmodal_url'] = $url;
        } elseif ($urlTagType == UrlTagType::BLANK) {
            $attributes['target'] = '_blank';
        } elseif ($urlTagType == UrlTagType::TOP) {
            $attributes['target'] = '_top';
        }

        if (isset($options['tooltipTitle'])) {
            $attributes['data-bs-toggle'] = 'tooltip';
            $attributes['title'] = esc_html($options['tooltipTitle']);
        }

        return view('exment::widgets.url-tag', [
            'href' => $href,
            'label' => $label,
            'attributes' => \Exment::formatAttributes($attributes),
        ])->render();
    }

    /**
     * get_password_rule(for validation)
     *
     * @param $required
     * @param LoginUser|null $login_user
     * @param array $options
     * @return array
     */
    // @phpstan-ignore-next-line
    public function get_password_rule($required = true, ?LoginUser $login_user = null, array $options = [])
    {
        $options = array_merge([
            'confirmed' => true,
        ], $options);

        $validates = [];
        if ($required) {
            $validates[] = 'required';
        } else {
            $validates[] = 'nullable';
        }

        if (boolval($options['confirmed'])) {
            $validates[] = 'confirmed';
        }

        $validates[] = 'max:'.(!is_null(config('exment.password_rule.max')) ? config('exment.password_rule.max') : '64');

        // check password policy
        $complex = false;
        $validates[] = new ExmentValidator\PasswordHistoryRule($login_user);

        if (!is_null($is_complex = System::complex_password()) && boolval($is_complex)) {
            $validates[] = new ExmentValidator\ComplexPasswordRule();
            $complex = true;
        }

        if (!$complex) {
            $validates[] = 'min:'.(!is_null(config('exment.password_rule.min')) ? config('exment.password_rule.min') : '8');
        }

        // set regex
        if (!$complex && !is_null(config('exment.password_rule.rule'))) {
            $validates[] = 'regex:/'.config('exment.password_rule.rule').'/';
        }

        return $validates;
    }

    /**
     * get_password_help
     * @return string
     */
    public function get_password_help()
    {
        $is_complex = System::complex_password() ?? false;
        if (boolval($is_complex)) {
            return exmtrans('validation.complex_password');
        }
        return exmtrans('user.help.password');
    }


    /**
     * get Data from excel sheet
     */
    // @phpstan-ignore-next-line
    public function getDataFromSheet($sheet, $keyvalue = false, $isGetMerge = false)
    {
        /** @var PhpSpreadSheet $format */
        $format = FormatBase::getFormatClass('xlsx', ExportImportLibrary::PHP_SPREAD_SHEET, false);
        return $format->getDataFromSheet($sheet, $keyvalue, $isGetMerge);
    }


    /**
     * get cell value
     */
    // @phpstan-ignore-next-line
    public function getCellValue($cell, $sheet, $isGetMerge = false)
    {
        /** @var PhpSpreadSheet $format */
        $format = FormatBase::getFormatClass('xlsx', ExportImportLibrary::PHP_SPREAD_SHEET, false);
        return $format->getCellValue($cell, $sheet, $isGetMerge);
    }


    /**
     * Get mark and value for search
     *
     * @param bool $isLike
     * @param string $q search string
     * @return array
     */
    // @phpstan-ignore-next-line
    public function getQueryMarkAndValue($isLike, $q)
    {
        // if all search
        $mark = ($isLike ? 'LIKE' : '=');
        if (System::filter_search_type() == FilterSearchType::ALL) {
            $value = ($isLike ? '%' : '') . $q . ($isLike ? '%' : '');
        } else {
            $value = $q . ($isLike ? '%' : '');
        }

        return [$mark, $value];
    }


    /**
     * search document
     */
    // @phpstan-ignore-next-line
    public function getSearchDocumentQuery(CustomTable $target_custom_table, ?string $q, $query = null)
    {
        if (empty($query)) {
            $query = $target_custom_table->getValueQuery();
        }
        return $query->whereExists(function ($query) use ($target_custom_table, $q) {
            $custom_table = CustomTable::getEloquent(SystemTableName::DOCUMENT);
            $column_document_name = CustomColumn::getEloquent('document_name', $custom_table);
            $documentDbName = getDBTableName($custom_table);
            $documentDbNameWrap = \Exment::wrapTable($documentDbName);
            $targetDbNameWrap = \Exment::wrapTable(getDBTableName($target_custom_table));

            // search document name
            list($mark, $q) = \Exment::getQueryMarkAndValue(true, $q);
            $query
                ->select(\DB::raw(1))
                ->from($documentDbName)
                ->where($documentDbName . '.' . $column_document_name->getQueryKey(), $mark, $q)
                ->where("$documentDbName.parent_type", $target_custom_table->table_name)
                ->whereRaw("$documentDbNameWrap.parent_id = $targetDbNameWrap.id");
            ;
        });
    }


    /**
     * Get select options html for select.
     *
     * @param string $font_awesome
     * @param string $text
     * @return string
     */
    public static function getSelectOptionHtml(?string $font_awesome, ?string $text)
    {
        // decode escapeMarkup, so call esc_html twice.
        return '<i class="text-center fa ' . esc_html(esc_html($font_awesome)) . '" aria-hidden="true" style="width:16px;"></i>&nbsp;&nbsp;<span>' . esc_html(esc_html($text)) . '</span>';
    }

    /**
     * Push collection. if $item is Collection, loop
     *
     * @param Collection $collect
     * @param $item
     * @return Collection
     */
    // @phpstan-ignore-next-line
    public function pushCollection(Collection $collect, $item): Collection
    {
        if ($item instanceof Collection) {
            foreach ($item as $i) {
                $collect->push($i);
            }
        } else {
            $collect->push($item);
        }

        return $collect;
    }



    /**
     * Get manual url
     *
     * @param string|null $uri
     * @return string
     */
    public function getManualUrl(?string $uri = null): string
    {
        $manual_url_base = config('exment.manual_url');
        // if ja, set
        if (config('app.locale') == 'ja') {
            $manual_url_base = url_join($manual_url_base, 'ja') . '/';
        }
        $manual_url_base = url_join($manual_url_base, $uri);
        return $manual_url_base;
    }


    /**
     * The text of a heading of the manual, for "?id=" of getManualUrl(): in the language of the
     * manual that getManualUrl() opens (the Japanese manual for ja, the English one for every
     * other language). With the text of the user's language (German, Korean ...) the English
     * page has no such heading, and the link opened the top of the page.
     *
     * @param string $key the key of the language file, as exmtrans()
     * @return string
     */
    public function getManualAnchor(string $key): string
    {
        $text = trans("exment::exment.$key", [], config('app.locale') == 'ja' ? 'ja' : 'en');
        return is_string($text) ? $text : '';
    }


    /**
     * Get "More" tag. contains link.
     *
     * @param string|null $uri
     * @param string|null $id_transkey
     * @return string
     */
    public function getMoreTag(?string $uri = null, ?string $id_transkey = null): string
    {
        $url = $this->getManualUrl($uri);

        if ($id_transkey) {
            $url .= '?id=' . $this->getManualAnchor($id_transkey);
        }

        return exmtrans('common.help.more_help_here', $url);
    }


    /**
     * get true mark. If $val is true, output mark
     */
    // @phpstan-ignore-next-line
    public function getTrueMark($val)
    {
        if (!boolval($val)) {
            return null;
        }

        return config('exment.true_mark', '<i class="fa fa-check"></i>');
    }


    /**
     * Get Yes No All array for option.
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    public function getYesNoAllOption(): array
    {
        return [
            '' => exmtrans('common.all'),
            '0' => 'NO',
            '1' => 'YES',
        ];
    }

    // @phpstan-ignore-next-line
    public function wrapValue($string)
    {
        return app('db')->getPdo()->quote($string);
    }

    // @phpstan-ignore-next-line
    public function wrapColumn($string)
    {
        return \DB::getQueryGrammar()->wrap($string);
    }

    // @phpstan-ignore-next-line
    public function wrapTable($string)
    {
        return \DB::getQueryGrammar()->wrapTable($string);
    }

    /**
     * Format the field attributes.
     *
     * @return string
     */
    // @phpstan-ignore-next-line
    public function formatAttributes($attributes)
    {
        $html = [];

        foreach ($attributes as $name => $value) {
            $html[] = $name.'="'.esc_html($value).'"';
        }

        return implode(' ', $html);
    }


    /**
     * The answer while a table is being prepared (TableInitializingException: created as physical, the typed columns
     * are being made for a few seconds). Not a server error: HTTP 503 with Retry-After. The API and the scripts get
     * JSON; a page gets a short notice that opens the page again by itself a few times (a countdown), then asks the
     * user to open it later. A pjax page gets 200, so that pjax shows it instead of loading the page twice.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Exceedone\Exment\Exceptions\TableInitializingException $exception
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function tableInitializing($request, $exception)
    {
        $retryAfter = \Exceedone\Exment\Exceptions\TableInitializingException::RETRY_AFTER;
        $message = strval(exmtrans('error.table_initializing'));
        $headers = ['Retry-After' => strval($retryAfter)];

        if ($this->isApiEndpoint() || $request->expectsJson() || (!$request->pjax() && $request->ajax())) {
            return response()->json([
                'result' => false,
                'code' => 'table_initializing',
                'message' => $message,
                'toastr' => $message,
                'retry_after' => $retryAfter,
            ], 503, $headers);
        }

        $html = $this->tableInitializingHtml($message, $retryAfter);
        $script = static::tableInitializingScript();
        $status = $request->pjax() ? 200 : 503;
        // without a login (a public form): the notice alone
        if (!$this->user()) {
            return response('<!DOCTYPE html><html><head><meta charset="utf-8"><title>'
                . esc_html(exmtrans('error.table_initializing_header')) . '</title></head><body>' . $html . '<script>' . $script . '</script></body></html>', 503, $headers);
        }
        try {
            \ExmentAdminCore\Admin\Facades\Admin::script($script);
            /** @phpstan-ignore-next-line response expects array|Illuminate\Contracts\View\View|string|null, Content given */
            return response(\ExmentAdminCore\Admin\Facades\Admin::content(function (\ExmentAdminCore\Admin\Layout\Content $content) use ($html) {
                $content->header(strval(exmtrans('error.table_initializing_header')));
                $content->row(new \ExmentAdminCore\Admin\Widgets\Box(strval(exmtrans('error.table_initializing_header')), $html));
            }), $status, $headers);
        } catch (\Throwable $ex) {
            return response($html . '<script>' . $script . '</script>', $status, $headers);
        }
    }

    /**
     * The notice of a table being prepared, with the countdown that opens the page again (at most
     * TABLE_INITIALIZING_RELOADS times in a row; the count is kept in the session storage of the browser for a minute).
     */
    protected function tableInitializingHtml(string $message, int $retryAfter): string
    {
        $countdown = esc_html(exmtrans('error.table_initializing_reload', ['seconds' => '__SECONDS__']));
        $countdown = str_replace('__SECONDS__', '<span class="exment-initializing-seconds">' . $retryAfter . '</span>', $countdown);
        return '<div id="exment-table-initializing" data-retry-after="' . $retryAfter . '" data-max-reloads="' . self::TABLE_INITIALIZING_RELOADS . '">'
            . '<p>' . esc_html($message) . '</p>'
            . '<p class="exment-initializing-countdown">' . $countdown . '</p>'
            . '<p class="exment-initializing-gave-up" style="display:none">' . esc_html(exmtrans('error.table_initializing_gave_up')) . '</p>'
            . '<p><button type="button" class="btn btn-default btn-sm exment-initializing-reload">' . esc_html(exmtrans('error.table_initializing_reload_now')) . '</button></p>'
            . '</div>';
    }

    /** The script of the notice: the countdown, and the button that opens the page again now. */
    protected static function tableInitializingScript(): string
    {
        return <<<'JS'
(function () {
    var box = document.getElementById('exment-table-initializing');
    if (!box || box.getAttribute('data-started') === '1') { return; }
    box.setAttribute('data-started', '1');
    var wait = parseInt(box.getAttribute('data-retry-after'), 10) || 5;
    var max = parseInt(box.getAttribute('data-max-reloads'), 10) || 3;
    var key = 'exment.table_initializing.' + location.pathname;
    var tries = 0;
    try {
        var kept = JSON.parse(sessionStorage.getItem(key) || 'null');
        if (kept && (Date.now() - kept.t) < 60000) { tries = kept.n; }
    } catch (e) {}
    var button = box.querySelector('.exment-initializing-reload');
    if (button) { button.addEventListener('click', function () { location.reload(); }); }
    var countdown = box.querySelector('.exment-initializing-countdown');
    var gaveUp = box.querySelector('.exment-initializing-gave-up');
    if (tries >= max) {
        try { sessionStorage.removeItem(key); } catch (e) {}
        countdown.style.display = 'none';
        gaveUp.style.display = '';
        return;
    }
    var seconds = box.querySelector('.exment-initializing-seconds');
    var left = wait;
    var timer = setInterval(function () {
        if (!document.body.contains(box)) { clearInterval(timer); return; }
        left -= 1;
        seconds.textContent = String(Math.max(left, 0));
        if (left <= 0) {
            clearInterval(timer);
            try { sessionStorage.setItem(key, JSON.stringify({n: tries + 1, t: Date.now()})); } catch (e) {}
            location.reload();
        }
    }, 1000);
})();
JS;
    }

    /** How many times in a row the notice of a table being prepared opens the page again by itself. */
    public const TABLE_INITIALIZING_RELOADS = 3;

    /**
     * this url is ApiEndpoint
     */
    /**
     * The answer to a refused change of the storage (StorageConversionException) of a request that is not a read of a page:
     * the API gets JSON 422 with the reason; a screen is told on the page it came from (toastr, or the ajax answer).
     * null: not such an exception, or a GET (the default error page). The one place for it (ISS00064 H-18).
     *
     * @param \Illuminate\Http\Request $request
     * @param \Throwable $exception
     * @return mixed|null
     */
    public function storageRefusal($request, $exception)
    {
        if ($exception instanceof \Exceedone\Exment\Exceptions\TableInitializingException) {
            return $this->tableInitializing($request, $exception);
        }
        if (!($exception instanceof \Exceedone\Exment\Exceptions\StorageConversionException) || $request->method() === 'GET') {
            return null;
        }
        $message = exmtrans('storage_conversion.message_refused') . ' ' . $exception->reason();
        if ($this->isApiEndpoint()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->reason()], 422);
            }
        } elseif (!$request->pjax() && $request->ajax()) {
            return getAjaxResponse(['result' => false, 'toastr' => $message, 'errors' => []]);
        }
        admin_toastr($message, 'error');
        return redirect()->back()->withInput();
    }

    /**
     * @return bool
     */
    public function isApiEndpoint()
    {
        $basePath = ltrim(admin_base_path(), '/');
        // the API under its own prefix (EXMENT_API_ROUTE_PREFIX, ISS03105; the app prefix when not set)
        $apiPath = ltrim(\Exceedone\Exment\Services\Site\RoutePrefixes::apiBasePath('api'), '/');
        $route = config('exment.publicformapi_route_prefix', 'publicformapi');
        return request()->is($apiPath . '/*') || request()->is($basePath . '/webapi/*') || request()->is("{$route}/*");
    }

    /**
     * The input of a request to give back to the page (old()) when it could not be run: without
     * passwords, tokens, secrets and keys, at any depth. Files are left out by withInput().
     *
     * @param array<mixed> $input
     * @return array<mixed>
     */
    public static function inputToKeep(array $input): array
    {
        $kept = [];
        foreach ($input as $key => $value) {
            // "pass" only as a word of its own: a passport number is given back
            if (is_string($key) && preg_match('/password|passwd|passphrase|passcode|(^|[_\-.])pass($|[_\-.])|(?-i:[a-z0-9]Pass(?![a-z]))|token|secret|api_?key|private_?key/i', $key)) {
                continue;
            }
            $kept[$key] = is_array($value) ? static::inputToKeep($value) : $value;
        }
        return $kept;
    }

    /**
     * this url is Public form endpoint
     */
    // @phpstan-ignore-next-line
    public function isPublicFormEndpoint()
    {
        // the old place or the new one under the public prefix (ISS03105)
        return \Exceedone\Exment\Services\Site\PublicFormPaths::isFormPath(request()->decodedPath());
    }


    /**
     * get tmp folder path. Uses for
     * @param string $type "plugin", "template", "backup", "data".
     */
    // @phpstan-ignore-next-line
    public function getTmpFolderPath($type, $fullpath = true)
    {
        $path = path_join('tmp', $type, short_uuid());
        if (!$fullpath) {
            return $path;
        }
        $tmppath = getFullpath($path, Define::DISKNAME_ADMIN_TMP);
        \Exment::makeDirectory($tmppath);

        return $tmppath;
    }


    /**
     * Replace \ to /
     *
     * @param string $path
     * @return string
     */
    public function replaceBackToSlash($path)
    {
        return str_replace('\\', '/', $path);
    }

    /**
     * Replace \ or /, to system os slash
     * Windows : "\"
     * Others : "/"
     *
     * @param string $path
     * @return string
     */
    public function replaceOsSeparator($path): string
    {
        if ($this->isWindows()) {
            return str_replace('/', '\\', $path);
        } else {
            return str_replace('\\', '/', $path);
        }
    }


    /**
     * Set time limit long
     */
    // @phpstan-ignore-next-line
    public function setTimeLimitLong($time = 6000)
    {
        $max_execution_time = ini_get('max_execution_time');
        if ($max_execution_time == 0 || $max_execution_time > $time) {
            return;
        }
        set_time_limit($time);
    }


    /**
     * get Upload Max File Size. get php.ini config
     *
     * @return int byte size.
     */
    public function getUploadMaxFileSize()
    {
        // get mega size
        $post_max_size = $this->getFileMegaSizeValue(ini_get('post_max_size'));
        $upload_max_filesize = $this->getFileMegaSizeValue(ini_get('upload_max_filesize'));

        // return min size post_max_size or upload_max_filesize
        $minsize = collect([$post_max_size, $upload_max_filesize])->min();

        // return byte size
        return $minsize * 1024 * 1024;
    }

    /**
     * Get file size
     *
     * @param $val
     * @return int
     */
    // @phpstan-ignore-next-line
    public function getFileMegaSizeValue($val)
    {
        $val = strtolower(strval($val));
        $val = str_replace('m', '', $val);

        if (strpos($val, 'g') !== false) {
            // @phpstan-ignore-next-line
            $val = str_replace('g', '', $val) * 1024;
        }
        return intval($val);
    }

    /**
     * make directory(0775)
     *
     * @param string|null $path
     * @return void
     */
    public function makeDirectory(?string $path, int $mode = 0775)
    {
        if (\File::exists($path)) {
            return;
        }
        \File::makeDirectory($path, $mode, true);
    }

    /**
     * make directory for disk(0775)
     *
     * @param string|null $path
     * @return void
     */
    // @phpstan-ignore-next-line
    public function makeDirectoryDisk($disk, ?string $path, int $mode = 0775)
    {
        if (!$disk) {
            return;
        }
        if ($disk->exists($path)) {
            return;
        }
        $disk->makeDirectory($path, $mode, true);
    }


    /**
     * Get all of the directories within a given directory.
     *
     * @param  string  $directory
     * @return array
     */
    // @phpstan-ignore-next-line
    public function allDirectories($directory)
    {
        $directories = [];

        foreach (Finder::create()->in($directory)->directories()->sortByName() as $dir) {
            $directories[] = $dir->getPathname();
        }

        return $directories;
    }

    /**
     * Whether db is sqlserver.
     *
     * @return boolean
     */
    public function isSqlServer(): bool
    {
        return \DB::getSchemaBuilder() instanceof \Illuminate\Database\Schema\SqlServerBuilder;
    }


    /**
     * Whether server os is Windows
     *
     * @return boolean
     */
    public function isWindows(): bool
    {
        return 0 === strpos(PHP_OS, 'WIN');
    }


    /**
     * Get composer path. If env EXMENT_COMPOSER_PATH set, return this env value.
     *
     * @return string
     */
    public function getComposerPath(): string
    {
        $path = config('exment.composer_path');
        if (!\is_nullorempty($path)) {
            return $path;
        }

        return 'composer';
    }


    /**
     * Convert to array for Carbon
     *
     * @param \Carbon\Carbon $carbon
     * @return array
     */
    // @phpstan-ignore-next-line
    public function carbonToArray(\Carbon\Carbon $carbon): array
    {
        return [
            'date' => $carbon->format("Y-m-d H:i:s.u"),
            'timezone_type' => 3,  // Directly set timezone type, because cannot get.
            'timezone' => $carbon->getTimezone()->getName(),
        ];
    }

    /**
     * Convert to only day
     *
     * @param Carbon|string|null $value
     * @return Carbon|null
     */
    public function getCarbonOnlyDay($value): ?Carbon
    {
        if (is_nullorempty($value)) {
            return null;
        }
        $carbon = Carbon::parse($value);
        return Carbon::create($carbon->year, $carbon->month, $carbon->day);
    }

    /**
     * Contains 2 array.
     * *This function only check testArr item contains targetArr. Whether targetArr's item not contains testArr, maybe return true.*
     *
     * @param array|Collection $testArr
     * @param array|Collection $targetArr
     * @return boolean
     */
    // @phpstan-ignore-next-line
    public function isContains2Array($testArr, $targetArr): bool
    {
        foreach ($testArr as $arrKey => $arrValue) {
            if (!collect($targetArr)->contains(function ($v, $k) use ($arrKey, $arrValue) {
                return isMatchString($arrKey, $k) && isMatchString($arrValue, $v);
            })) {
                return false;
            };
        }
        return true;
    }


    /**
     * Whether Google reCAPTCHA can be used, that is whether the optional
     * google/recaptcha library is installed.
     *
     * @return boolean
     */
    public function isAvailableGoogleRecaptcha()
    {
        return Services\ReCaptchaService::isAvailable();
    }


    /**
     * save file info to database
     *
     * @param mixed $field
     * @param string|UploadedFile $file
     * @param string $file_type
     * @param CustomTable $custom_table
     * @param boolean $replace
     * @return string
     */
    public function setFileInfo($field, $file, $file_type, $custom_table, bool $replace = true)
    {
        $dirname = $field->getDirectory();

        if ($file instanceof UploadedFile) {
            $filename = $file->getClientOriginalName();
        } else {
            $filename = $file;
        }

        // save file info
        $exmentfile = ExmentFile::saveFileInfo($file_type, $dirname, [
            'filename' => $filename,
        ]);

        // the file is put on the disk after this: it goes when the save does not
        \Exceedone\Exment\Services\UploadCleanup::watch($exmentfile);

        $this->setFileRequestSession($exmentfile, $field->column(), $custom_table, $replace);

        // return filename
        return $exmentfile->local_filename;
    }

    /**
     * save file request session. for after saved custom value, set custom value's id.
     *
     * @param ExmentFile $exmentfile
     * @param string $column_name
     * @param CustomTable $custom_table
     * @param bool $replace
     * @return mixed
     */
    public function setFileRequestSession(ExmentFile $exmentfile, string $column_name, CustomTable $custom_table, bool $replace = true)
    {
        // set request session to save this custom_value's id and type into files table.
        $file_uuids = System::requestSession(Define::SYSTEM_KEY_SESSION_FILE_UPLOADED_UUID) ?? [];
        $file_uuids[] = [
            'uuid' => $exmentfile->uuid,
            'column_name' => $column_name,
            'custom_table' => $custom_table,
            'path' => $exmentfile->path,
            'replace' => $replace,
        ];
        System::requestSession(Define::SYSTEM_KEY_SESSION_FILE_UPLOADED_UUID, $file_uuids);

        // return filename
        return $exmentfile->local_filename;
    }


    /**
     * Get select option key (as query string)
     *
     * @param string $column_key
     * @param boolean $append_table if true, append table info to qeury
     * @param string $table_id target table id
     * @param array $options
     * @return string
     */
    // @phpstan-ignore-next-line
    public function getOptionKey($column_key, $append_table = true, $table_id = null, $options = [])
    {
        $options = array_merge(
            [
                'view_pivot_column' => null,
                'view_pivot_table' => null,
                'codition_type' => null,
            ],
            $options
        );

        $view_pivot_column = $options['view_pivot_column'];
        $view_pivot_table = $options['view_pivot_table'];
        $codition_type = $options['codition_type'];

        $query = [];

        if ($append_table && isset($table_id)) {
            $query['table_id'] = $table_id;
        }

        // set as select_table key
        if (isset($view_pivot_column)) {
            if ($view_pivot_column == SystemColumn::PARENT_ID) {
                $query['view_pivot_column_id'] = SystemColumn::PARENT_ID;
            } else {
                $query['view_pivot_column_id'] = CustomColumn::getEloquent($view_pivot_column)->id ?? null;
            }

            $query['view_pivot_table_id'] = CustomTable::getEloquent($view_pivot_table)->id ?? null;
        }

        if (isset($codition_type)) {
            if ($view_pivot_column == SystemColumn::PARENT_ID) {
                $query['view_pivot_column_id'] = SystemColumn::PARENT_ID;
            } else {
                $query['view_pivot_column_id'] = CustomColumn::getEloquent($view_pivot_column)->id ?? null;
            }

            $query['view_pivot_table_id'] = CustomTable::getEloquent($view_pivot_table)->id ?? null;
        }

        if (count($query) == 0) {
            return $column_key;
        }

        return $column_key . '?' . implode('&', collect($query)->map(function ($val, $key) {
            return $key . '=' . $val;
        })->toArray());
    }


    /**
     * Unique and merge custom value. Check same id and table.
     *
     * @return Collection
     */
    // @phpstan-ignore-next-line
    public static function uniqueCustomValues(...$collections): Collection
    {
        $result = collect();
        if (is_nullorempty($collections)) {
            return $result;
        }

        // Add collection if unique.
        $fulterFunc = function ($col) use (&$result) {
            foreach ($col as $custom_value) {
                // Check contains same table and id
                if ($result->contains(function ($r) use ($custom_value) {
                    return isMatchString($custom_value->custom_table_name, $r->custom_table_name)
                        && isMatchString($custom_value->id, $r->id);
                })) {
                    continue;
                }

                // Add target value
                $result->push($custom_value);
            }
        };

        foreach ($collections as $collection) {
            if (!is_nullorempty($collection)) {
                $fulterFunc($collection);
            }
        }

        return $result;
    }


    /**
     * Prefix a path.
     *
     * @param string $path
     *
     * @return string prefixed path
     */
    // @phpstan-ignore-next-line
    public function getPathPrefix($adapeer, string $path): string
    {
        return $this->getPrefixer($adapeer)->prefixPath($path);
    }

    /**
     * Get PathPrefixer.
     * From filesystem 3.0, $prefixer is private, so we have to get this property forcibly.
     *
     * @return PathPrefixer
     */
    // @phpstan-ignore-next-line
    protected function getPrefixer($adapter): PathPrefixer
    {
        $reflectionClass = new \ReflectionClass($adapter);
        try {
            $property = $reflectionClass->getProperty('prefixer');
        } catch (\ReflectionException $ex) {
            // @phpstan-ignore-next-line
            $property = $reflectionClass->getParentClass()->getProperty('prefixer');
        }
        return $property->getValue($adapter);
    }
}
