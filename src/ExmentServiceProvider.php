<?php

namespace Exceedone\Exment;

use Storage;
use ExmentAdminCore\Admin\Admin;
use ExmentAdminCore\Admin\Middleware as AdminMiddleware;
use ExmentAdminCore\Admin\AdminServiceProvider as ServiceProvider;
use Exceedone\Exment\Providers as ExmentProviders;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Plugin\PluginPublicBase;
use Exceedone\Exment\Services\Plugin\PluginApiBase;
use Exceedone\Exment\Services\Plugin\PluginCrudBase;
use Exceedone\Exment\Services\Plugin\PluginBootGuard;
use Exceedone\Exment\Enums\Driver;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Auth\PublicFormGuard;
use Exceedone\Exment\Validator\ExmentCustomValidator;
use Exceedone\Exment\Middleware\Initialize;
use Exceedone\Exment\Database as ExmentDatabase;
use Exceedone\Exment\Services\SafetyCheck\EarthquakeFeedInterface;
use Exceedone\Exment\Services\SafetyCheck\P2pQuakeFeed;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Database\Connection;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Auth\RequestGuard;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Passport\Passport;
use Laravel\Passport\Client;

class ExmentServiceProvider extends ServiceProvider
{
    /**
     * Application Policy Map
     *
     * @var array
     */
    // @phpstan-ignore-next-line
    protected $policies = [
        'Exceedone\Exment\Model' => 'App\Policies\ModelPolicy',
    ];

    /**
     * ServiceProviders
     *
     * @var array
     */
    // @phpstan-ignore-next-line
    protected $serviceProviders = [
        ExmentProviders\RouteServiceProvider::class,
        ExmentProviders\Route2factorServiceProvider::class,
        ExmentProviders\RouteOAuthServiceProvider::class,
        ExmentProviders\PasswordResetServiceProvider::class,
        ExmentProviders\RoutePublicFormServiceProvider::class,
        ExmentProviders\RouteFileShareServiceProvider::class,
        ExmentProviders\RouteDocumentReceiveServiceProvider::class,
        ExmentProviders\PluginServiceProvider::class,
    ];

    /**
     * @var array commands
     */
    // @phpstan-ignore-next-line
    protected $commands = [
        \Exceedone\Exment\Console\TemplateImportCommand::class,
        \Exceedone\Exment\Console\MeiliIndexCommand::class,
        \Exceedone\Exment\Console\MeiliSearchCommand::class,
        \Exceedone\Exment\Console\MeiliSettingsCommand::class,
        \Exceedone\Exment\Console\MeiliHealthCommand::class,
        \Exceedone\Exment\Console\MeiliReconcileCommand::class,
        \Exceedone\Exment\Console\MeiliSetupCommand::class,
        \Exceedone\Exment\Console\MeiliExtractTextCommand::class,
        \Exceedone\Exment\Console\FileTextBackfillCommand::class,
        \Exceedone\Exment\Console\VersionCommand::class,
        \Exceedone\Exment\Console\UpgradeCommand::class,
        \Exceedone\Exment\Console\InstallCommand::class,
        \Exceedone\Exment\Console\InstallStepCommand::class,
        \Exceedone\Exment\Console\UpdateCommand::class,
        \Exceedone\Exment\Console\CacheClearCommand::class,
        \Exceedone\Exment\Console\PublishCommand::class,
        \Exceedone\Exment\Console\ScheduleCommand::class,
        \Exceedone\Exment\Console\NotifyScheduleCommand::class,
        \Exceedone\Exment\Console\NotifyCommand::class,
        \Exceedone\Exment\Console\BatchCommand::class,
        \Exceedone\Exment\Console\BackupCommand::class,
        \Exceedone\Exment\Console\RestoreCommand::class,
        \Exceedone\Exment\Console\ClientListCommand::class,
        \Exceedone\Exment\Console\BulkInsertCommand::class,
        \Exceedone\Exment\Console\PatchDataCommand::class,
        \Exceedone\Exment\Console\InitTestCommand::class,
        \Exceedone\Exment\Console\CheckLangCommand::class,
        \Exceedone\Exment\Console\CheckRequireCommand::class,
        \Exceedone\Exment\Console\CheckTemplateViewsCommand::class,
        \Exceedone\Exment\Console\CheckChoicesCommand::class,
        \Exceedone\Exment\Console\TuningCommand::class,
        \Exceedone\Exment\Console\NotifyTestCommand::class,
        \Exceedone\Exment\Console\RefreshDataCommand::class,
        \Exceedone\Exment\Console\RefreshTableDataCommand::class,
        \Exceedone\Exment\Console\ImportCommand::class,
        \Exceedone\Exment\Console\ExportCommand::class,
        \Exceedone\Exment\Console\ExportChunkCommand::class,
        \Exceedone\Exment\Console\ResetPasswordCommand::class,
        \Exceedone\Exment\Console\LoginUnlockCommand::class,
        \Exceedone\Exment\Console\CheckConnectionCommand::class,
        \Exceedone\Exment\Console\TotalUpdateCommand::class,
        \Exceedone\Exment\Console\FileServerPurgeCommand::class,
        \Exceedone\Exment\Console\InvoiceScheduleCommand::class,
        \Exceedone\Exment\Console\GuestDailyCommand::class,
        \Exceedone\Exment\Console\AccountInactivityCommand::class,
        \Exceedone\Exment\Console\VersionThinningCommand::class,
        \Exceedone\Exment\Console\AccessReviewCommand::class,
        \Exceedone\Exment\Console\FileServerIndexCommand::class,
        \Exceedone\Exment\Console\StorageReindexCommand::class,
        \Exceedone\Exment\Console\StorageTextCollationCommand::class,
        \Exceedone\Exment\Console\StorageCleanCommand::class,
        \Exceedone\Exment\Console\StorageReleaseCommand::class,
        \Exceedone\Exment\Console\StorageLateRowsCommand::class,
        \Exceedone\Exment\Console\IndexNumericCommand::class,
        \Exceedone\Exment\Console\FileColumnImportCommand::class,
        \Exceedone\Exment\Console\DocumentImportCommand::class,
        \Exceedone\Exment\Console\WorkflowClearCommand::class,
        \Exceedone\Exment\Console\SetupDirCommand::class,
        \Exceedone\Exment\Console\LogClearCommand::class,
        \Exceedone\Exment\Console\LogMaintenanceCommand::class,
        \Exceedone\Exment\Console\LogAlertsCommand::class,
        \Exceedone\Exment\Console\LogSealCommand::class,
        \Exceedone\Exment\Console\LogVerifyCommand::class,
        \Exceedone\Exment\Console\CountryFilterCommand::class,
        \Exceedone\Exment\Console\GeoipUpdateCommand::class,
        \Exceedone\Exment\Console\AppKeyCommand::class,
        \Exceedone\Exment\Console\LogDbCommand::class,
        \Exceedone\Exment\Console\TrashPurgeCommand::class,
        \Exceedone\Exment\Console\DataArchiveCommand::class,
        \Exceedone\Exment\Console\DbMaintenanceCommand::class,
        \Exceedone\Exment\Console\PostalImportCommand::class,
        \Exceedone\Exment\Console\QueueHeartbeatCommand::class,
        \Exceedone\Exment\Console\TuningDataCommand::class,
        \Exceedone\Exment\Console\InsightsCommand::class,
        \Exceedone\Exment\Console\QueueCronCommand::class,
        \Exceedone\Exment\Console\AutomationScheduleCommand::class,
        \Exceedone\Exment\Console\DataKeyCommand::class,
        \Exceedone\Exment\Console\SyncCommand::class,
        \Exceedone\Exment\Console\EncryptColumnCommand::class,
        \Exceedone\Exment\Console\AuditReportCommand::class,
        \Exceedone\Exment\Console\LineLinkCodeCommand::class,
        \Exceedone\Exment\Console\SafetyWatchCommand::class,
        \Exceedone\Exment\Console\MaintenanceCommand::class,
        \Exceedone\Exment\Console\ScheduleStatusCommand::class,
        \Exceedone\Exment\Console\ScheduledJobFinishCommand::class,
        \Exceedone\Exment\Console\FixDecimalNotationCommand::class,
    ];


    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array
     */
    // @phpstan-ignore-next-line
    protected $middleware = [
        // the records of the logs after the response (ISS02903)
        \Exceedone\Exment\Middleware\WriteLogsAfterResponse::class,
        // the rows a save wrote late into a converted table, after the response (Services\Storage\LateRows)
        \Exceedone\Exment\Middleware\LookForLateRows::class,
        \Exceedone\Exment\Middleware\TrustProxies::class,
        \Exceedone\Exment\Middleware\ExmentDebug::class,
        // the operator's maintenance, before the database and the login (MaintenanceMode::earlyResponse)
        \Exceedone\Exment\Middleware\MaintenanceOperatorGuard::class,
        // every answer of Exment says it is (ISS02935): one without the mark was given by a firewall in front
        \Exceedone\Exment\Middleware\MarkResponse::class,
    ];


    /**
     * The application's route middleware.
     *
     * @var array
     */
    // @phpstan-ignore-next-line
    protected $routeMiddleware = [
        'admin.auth'       => \Exceedone\Exment\Middleware\Authenticate::class,
        'admin.security-headers' => \Exceedone\Exment\Middleware\SecurityHeaders::class,
        'log.exec.time' => \Exceedone\Exment\Middleware\LogRouteExecutionTime::class,
        'check.logging.enabled' => \Exceedone\Exment\Middleware\CheckLoggingEnabled::class,
        'admin.auth-2factor'       => \Exceedone\Exment\Middleware\Authenticate2factor::class,
        'admin.password-limit'       => \Exceedone\Exment\Middleware\AuthenticatePasswordLimit::class,
        'admin.bootstrap2'  => \Exceedone\Exment\Middleware\Bootstrap::class,
        'admin.initialize'  => \Exceedone\Exment\Middleware\Initialize::class,
        'admin.login'  => \Exceedone\Exment\Middleware\Login::class,
        'admin.morph'  => \Exceedone\Exment\Middleware\Morph::class,
        'adminapi.auth'       => \Exceedone\Exment\Middleware\AuthenticateApi::class,
        'adminwebapi.auth'       => \Exceedone\Exment\Middleware\AuthenticateWebApi::class,
        'admin.browser'  => \Exceedone\Exment\Middleware\Browser::class,
        'admin.web-ipfilter'  => \Exceedone\Exment\Middleware\WebIPFilter::class,
        'admin.api-ipfilter'  => \Exceedone\Exment\Middleware\ApiIPFilter::class,
        // the access by country (ISS00103)
        'admin.country-filter' => \Exceedone\Exment\Middleware\CountryFilterMiddleware::class,
        'admin.log'        => \Exceedone\Exment\Middleware\LogOperation::class,

        'admin.pjax'       => AdminMiddleware\Pjax::class,
        // a page refused: the page of Exment (Auth\Permission::error()), not a red bar alone
        'admin.permission' => \Exceedone\Exment\Middleware\AdminPermission::class,
        'admin.bootstrap'  => AdminMiddleware\Bootstrap::class,
        'admin.session'    => AdminMiddleware\Session::class,

        'pluginapi.auth'       => \Exceedone\Exment\Middleware\AuthenticatePluginApi::class,

        'publicform.auth'       => \Exceedone\Exment\Middleware\AuthenticatePublicForm::class,
        'publicform.bootstrap'       => \Exceedone\Exment\Middleware\BootstrapPublicForm::class,
        'publicformapi.auth'       => \Exceedone\Exment\Middleware\AuthenticatePublicFormApi::class,
        'publicform.session'    => \Exceedone\Exment\Middleware\PublicFormSession::class,

        'scope' => \Exceedone\Exment\Middleware\CheckForAnyScope::class,

        'admin.demo-mode' => \Exceedone\Exment\Middleware\DemoModeGuard::class,
        'admin.feature' => \Exceedone\Exment\Middleware\FeatureGuard::class,
        'exment.tuning-usage' => \Exceedone\Exment\Middleware\TuningUsage::class,
        // the Content-Type of the API checked strictly (ISS02915 #5)
        'exment.api-content-type' => \Exceedone\Exment\Middleware\ApiContentType::class,
        // maintenance mode (Services\MaintenanceMode), with the kind of the pages
        'exment.maintenance' => \Exceedone\Exment\Middleware\MaintenanceGuard::class,
        // the language and the time zone of the user (ISS02835)
        'exment.user-locale' => \Exceedone\Exment\Middleware\UserLocaleTimezone::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array
     */
    // @phpstan-ignore-next-line
    protected $middlewareGroups = [
        // Exment web page default
        'admin' => [
            'admin.security-headers',
            'admin.browser',
            'admin.web-ipfilter',
            'admin.country-filter:web',
            'admin.initialize',
            'admin.auth',
            // the language and the time zone of the user: after the login is known
            'exment.user-locale',
            // maintenance mode: after the login is known
            'exment.maintenance:web',
            'log.exec.time',
            'check.logging.enabled',
            'admin.auth-2factor',
            'admin.password-limit',
            'admin.morph',
            'admin.bootstrap2',
            'admin.pjax',
            'admin.log',
            'admin.bootstrap',
            'admin.permission',
            'admin.session',
            'admin.demo-mode',
            // the features not used (Admin setting → Feature management)
            'admin.feature',
            // the usage of the pages for the performance advice, while it is on (ISS03041)
            'exment.tuning-usage',
        ],
        // Exment not login web page. (Ex. login, forget password)
        'admin_anonymous' => [
            'admin.security-headers',
            'admin.browser',
            // the login pages: shown to a user exempt from the IP filter (ISS02915)
            'admin.web-ipfilter:login',
            'admin.country-filter:login',
            'admin.initialize',
            'exment.maintenance:anonymous',
            // the language of the login page (cookie, browser)
            'exment.user-locale',
            'admin.login',
            'admin.morph',
            'admin.bootstrap2',
            'admin.pjax',
            'admin.log',
            'admin.bootstrap',
            'admin.permission',
            'admin.session',
            'admin.demo-mode',
        ],
        // Exment not login web page, and simple config, (Almost use image)
        'admin_anonymous_simple' => [
            // the images of the login page: shown while there are exemptions (ISS02915)
            'admin.web-ipfilter:assets',
            'admin.initialize',
        ],
        // Exment install page
        'admin_install' => [
            'admin.browser',
            'admin.web-ipfilter:strict',
            'admin.initialize',
            'admin.session',
        ],
        // Exment plugin's css and js. Not admin.bootstrap2: it readies a page (the theme, the css and
        // js of the page, the menu's layout, the dark mode) with queries of its own, and a file has no
        // page (ISS03038). Who may read a file is decided as before (admin.auth, admin.auth-2factor).
        'admin_plugin_public' => [
            'admin.auth',
            'admin.auth-2factor',
        ],
        // Exment Web page. custom verify
        'adminweb' => [
            \Exceedone\Exment\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Exceedone\Exment\Middleware\KeepAdminMessageOnRedirect::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            // a form PHP cut (max_input_vars): before the token, which is cut off with it
            \Exceedone\Exment\Middleware\RefuseCutInput::class,
            \Exceedone\Exment\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],
        // Exment API page
        'adminapi' => [
            'admin.api-ipfilter',
            'admin.country-filter:api',
            'adminapi.auth',
            'exment.user-locale:api',
            \Exceedone\Exment\Middleware\RefuseCutInput::class,
            'exment.maintenance:api',
            'admin.morph',
            'admin.log',
            // 'throttle:60,1',
            //'bindings',
            //　↓
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            'admin.demo-mode',
            'admin.feature',
        ],
        // Exment Plugin API
        'pluginapi' => [
            'pluginapi.auth',
            'exment.maintenance:api',
        ],
        // Exment API not login page. (Ex. get token)
        'adminapi_anonymous' => [
            'admin.api-ipfilter',
            'admin.country-filter:api',
            'exment.maintenance:api_anonymous',
            // 'throttle:60,1',
            'admin.morph',
            'admin.log',
            // 'bindings',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            'admin.demo-mode',
        ],
        // Extends web middleware If call exment's parts by user, please Add
        'exment_web' => [
            'admin.initialize',
            'admin.morph',
        ],
        // Exment public form page.
        'publicform' => [
            'exment.maintenance:public',
            'publicform.auth',
            'admin.browser',
            'admin.initialize',
            'admin.morph',
            'admin.pjax',
            'admin.bootstrap',
            'publicform.bootstrap',
            'publicform.session',
        ],
        // Exment plugin's css and js for publicform.
        'publicform_plugin_public' => [
            'publicform.auth',
            'admin.bootstrap2',
        ],

        // Dynamic append ----------------------------------------------------
        //'adminwebapi' : web api middleware. Alomost same "adminapi", but difference Auth and ip-filter.
        //'publicformapi' : Publicofmr api middleware. Alomost same "adminapi", but difference Auth, and not use ip-filter.
    ];

    /**
     * Bootstrap the application services.
     *
     * @return void
     */
    public function boot()
    {
        parent::boot();

        // again: a provider registered after Exment (an application) may have added its file
        Services\OperatorConfig::apply();

        // the tests (APP_ENV testing): the tables they create in typed columns keep the JSON copy, as the tests were
        // written, unless EXMENT_STORAGE_PHYSICAL_ONLY is set or EXMENT_TEST_FORCE_PHYSICAL_ONLY forces physical only
        if ($this->app->runningUnitTests()) {
            Services\Storage\PhysicalOnlyDefault::keepCopyInTests();
        }

        // the pages of the packs (contracts, sales, assets, people, expenses, general affairs): open to every user; each page
        // answers 404 while its feature is off and reads only the tables and rows the user may read
        foreach (['contracts', 'sales_board', 'asset_board', 'hr_board', 'expense_board', 'general_board'] as $endpoint) {
            \Exceedone\Exment\Auth\Permission::extendEndpoint($endpoint, fn () => true);
        }

        // the record templates (ISS02898): the view of the templates in the options of a table, and
        // a list of them on the page to make a new row
        Services\ScreenExtensions::add('custom_table.options', function ($form, $id) {
            $table = isset($id) ? Model\CustomTable::getEloquent($id) : null;
            if (!$table instanceof Model\CustomTable) {
                return;
            }
            if (!Services\RecordTemplates::enabled()) {
                // kept as it is while the feature is off (the options are saved as a whole)
                $form->hidden(Services\RecordTemplates::OPTION);
                return;
            }
            $form->select(Services\RecordTemplates::OPTION, exmtrans('record_templates.view'))
                ->options(Services\RecordTemplates::viewOptions($table))
                ->help(exmtrans('record_templates.view_help'));
        });
        Services\ScreenExtensions::add('data_form.tools', function ($tools, $table, $id) {
            if (isset($id) || !$table instanceof Model\CustomTable) {
                return;
            }
            $templates = Services\RecordTemplates::templates($table);
            if (count($templates) === 0) {
                return;
            }
            $items = '';
            foreach ($templates as $template) {
                $items .= '<li><a href="' . e($template['url']) . '" data-record-template="' . $template['id'] . '">' . e($template['label']) . '</a></li>';
            }
            $tools->append('<div class="btn-group" style="margin-right:5px" id="record-templates">'
                . '<button type="button" class="btn btn-sm btn-default dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">'
                . '<i class="fa fa-clone"></i> ' . e(exmtrans('record_templates.button')) . ' <span class="caret"></span></button>'
                . '<ul class="dropdown-menu dropdown-menu-right" style="max-height:360px;overflow-y:auto">' . $items . '</ul></div>');
        });

        // the page of the contracts: a button on the list of the contracts, while the feature is on
        Services\ScreenExtensions::add('data_grid.tools', function ($tools, $table) {
            if ($table instanceof Model\CustomTable && in_array($table->table_name, [Services\GeneralApp::BOOKING, Services\GeneralApp::FILING, Services\GeneralApp::RESOURCE, Services\GeneralApp::INSPECTION], true) && Services\GeneralApp::enabled()) {
                $tools->append('<a href="' . e(admin_url('general_board')) . '" class="btn btn-sm btn-default" id="general-app-open"><i class="fa fa-building"></i> ' . e(exmtrans('general_app.open')) . '</a>');
            }
            if ($table instanceof Model\CustomTable && $table->table_name === Services\ExpenseApp::EXPENSE && Services\ExpenseApp::enabled()) {
                $tools->append('<a href="' . e(admin_url('expense_board')) . '" class="btn btn-sm btn-default" id="expense-app-open"><i class="fa fa-jpy"></i> ' . e(exmtrans('expense_app.open')) . '</a>');
            }
            if ($table instanceof Model\CustomTable && in_array($table->table_name, [Services\HrApp::EMPLOYEE, Services\HrApp::PROCEDURE], true) && Services\HrApp::enabled()) {
                $tools->append('<a href="' . e(admin_url('hr_board')) . '" class="btn btn-sm btn-default" id="hr-app-open"><i class="fa fa-users"></i> ' . e(exmtrans('hr_app.open')) . '</a>');
            }
            if ($table instanceof Model\CustomTable && in_array($table->table_name, [Services\AssetApp::ITEM, Services\AssetApp::LENDING], true) && Services\AssetApp::enabled()) {
                $tools->append('<a href="' . e(admin_url('asset_board')) . '" class="btn btn-sm btn-default" id="asset-app-open"><i class="fa fa-cubes"></i> ' . e(exmtrans('asset_app.open')) . '</a>');
            }
            if ($table instanceof Model\CustomTable && in_array($table->table_name, [Services\SalesApp::DEAL, Services\SalesApp::ORDER, Services\SalesApp::INVOICE], true) && Services\SalesApp::enabled()) {
                $tools->append('<a href="' . e(admin_url('sales_board')) . '" class="btn btn-sm btn-default" id="sales-app-open"><i class="fa fa-line-chart"></i> ' . e(exmtrans('sales_app.open')) . '</a>');
            }
            if ($table instanceof Model\CustomTable && $table->table_name === Services\ContractApp::TABLE && Services\ContractApp::enabled()) {
                $tools->append('<a href="' . e(admin_url('contracts')) . '" class="btn btn-sm btn-default" id="contract-app-open"><i class="fa fa-file-text-o"></i> ' . e(exmtrans('contract_app.open')) . '</a>');
            }
        });

        // a site not installed yet without APP_KEY: made before the cookies need it
        if (!$this->app->runningInConsole()) {
            Services\Installer\AppKey::ensure();
        }

        // Re-register route middleware aliases.
        // The auto-discovered AdminServiceProvider runs register() after this provider,
        // and re-aliases names like "admin.log" or "admin.auth" back to the core classes.
        // boot() always runs after every register(), so aliasing here makes Exment's win.
        foreach ($this->routeMiddleware as $key => $middleware) {
            app('router')->aliasMiddleware($key, $middleware);
        }

        foreach ($this->getMiddlewareGroups() as $key => $middleware) {
            app('router')->middlewareGroup($key, $middleware);
        }
        $this->bootApp();
        $this->bootSetting();
        $this->bootDatabase();
        // the prefixes of the URLs (.env) that collide: the site goes on, the log tells it (ISS03105). It reads the
        // cache, which may be the database: after Exment's connections are registered, and it never stops the boot
        Services\Site\RoutePrefixes::warnIfWrong();
        $this->bootSchedule();
        $this->bootMeilisearch();
        // a transaction ended: the locks of its tables too (StorageWriteGate::holding). Also when a new one
        // begins: the callbacks after a commit run before its event, and a commit that fails has none
        \Illuminate\Support\Facades\Event::listen([\Illuminate\Database\Events\TransactionBeginning::class, \Illuminate\Database\Events\TransactionCommitted::class, \Illuminate\Database\Events\TransactionRolledBack::class], function ($event) {
            $level = $event->connection->transactionLevel();
            if ($event instanceof \Illuminate\Database\Events\TransactionRolledBack || $level === ($event instanceof \Illuminate\Database\Events\TransactionBeginning ? 1 : 0)) {
                \Exceedone\Exment\Services\Storage\StorageWriteGate::forgetLocks();
            }
            $begins = $event instanceof \Illuminate\Database\Events\TransactionBeginning;
            if ($level === ($begins ? 1 : 0) && $event->connection->getName() === \Illuminate\Support\Facades\DB::getDefaultConnection()) {
                \Exceedone\Exment\Services\Storage\StorageWriteGate::transactionBegan($begins ? hrtime(true) / 1e9 : null);
            }
            if ($level === 0) {
                \Exceedone\Exment\Services\Storage\TableStorage::transactionEnded();
                \Exceedone\Exment\Services\Storage\StorageWriteGate::endRefused($event->connection, false);
            }
        });
        // a transaction that was refused is not committed
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionCommitting::class, function ($event) {
            \Exceedone\Exment\Services\Storage\StorageWriteGate::endRefused($event->connection, true);
        });
        // when the user signed in to the pages (SSO too): a user of SSO makes an API key only soon after
        // "php artisan cache:clear" keeps the restart signal of the queue (ISS02908)
        \Illuminate\Support\Facades\Event::listen('cache:clearing', function () {
            \Exceedone\Exment\Services\QueueWorker::holdSignal();
        });
        \Illuminate\Support\Facades\Event::listen('cache:cleared', function () {
            \Exceedone\Exment\Services\QueueWorker::putBackSignal();
        });
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($event) {
            \Exceedone\Exment\Services\UserApiKeys::rememberSignIn($event->guard);
        });
        // the record of the logins of the pages, and the settings of the application log (ISS02839)
        \Exceedone\Exment\Services\LogManagement\LoginRecorder::register();
        // "Create a web form" in the menu of a table: the data list and the table settings (ISS02942);
        // once (the provider boots again in a test)
        $webFormPage = 'formpublic/:table_name/easy';
        if (!collect(\Exceedone\Exment\Services\CoreExtensions::tablePages())->contains(function ($page) use ($webFormPage) {
            return array_get($page, 'href') === $webFormPage;
        })) {
            \Exceedone\Exment\Services\CoreExtensions::addTablePage([
                'name' => 'formpublic',
                'href' => $webFormPage,
                'icon' => 'fa-globe',
                // already a list of permissions
                'roles' => \Exceedone\Exment\Enums\Permission::EDIT_CUSTOM_FORM_PUBLIC,
                'exmtrans' => 'custom_form_public.easy.menu',
                'description' => 'custom_form_public.easy.menu_description',
                'visible' => function ($table) {
                    return isset($table) && boolval(\Exceedone\Exment\Model\System::publicform_available())
                        && !boolval($table->getOption('one_record_flg'))
                        && !in_array($table->table_name, \Exceedone\Exment\Enums\SystemTableName::SYSTEM_TABLE_NAME_MASTER(), true);
                },
            ], 'form');
        }
        // the reads and the writes of the data (ISS02905)
        \Exceedone\Exment\Services\LogManagement\DataAccessLogs::register();
        \Exceedone\Exment\Services\LogManagement\LogSettings::apply();

        // Always: the web installer and the update screens run exment:publish (vendor:publish)
        // inside a web request, and without these lists it copies nothing and says nothing (the
        // site then has no CSS / JS). It only registers a few paths, nothing is copied here.
        $this->publish();
        $this->load();

        $this->registerPolicies();

        $this->bootPassport();
    }

    /**
     * Apply the System-screen settings to config + set up realtime index sync.
     *
     * @return void
     */
    protected function bootMeilisearch()
    {
        // Push the saved values (systems table) into config('meilisearch.*').
        \Exceedone\Exment\Services\Meili\MeiliConfig::apply();

        // Saved searches do not depend on realtime sync or the SDK. 'deleted', not 'forceDeleted':
        // CustomValue::delete() returns nothing, so Laravel never fires forceDeleted for it.
        \Illuminate\Support\Facades\Event::listen('eloquent.deleted: *', function ($eventName, $payload) {
            \Exceedone\Exment\Model\MeiliSavedSearch::deleteOwnedBy($payload[0] ?? null);
        });

        if (!boolval(config('meilisearch.realtime_sync'))) {
            return;
        }
        if (!class_exists(\Meilisearch\Client::class)) {
            return;
        }

        // Record changed -> dispatch a sync job; table/column config changed -> reindex the table.
        \Illuminate\Support\Facades\Event::listen('eloquent.updating: *', function ($eventName, $payload) {
            \Exceedone\Exment\Services\Meili\MeiliSync::rememberLabel($payload[0] ?? null);
        });
        \Illuminate\Support\Facades\Event::listen('eloquent.saved: *', function ($eventName, $payload) {
            \Exceedone\Exment\Services\Meili\MeiliSync::handle($payload[0] ?? null, 'upsert');
            \Exceedone\Exment\Services\Meili\MeiliSync::handleLabelChange($payload[0] ?? null);
            \Exceedone\Exment\Services\Meili\MeiliDefinitionSync::handle($payload[0] ?? null);
        });
        \Illuminate\Support\Facades\Event::listen('eloquent.deleted: *', function ($eventName, $payload) {
            \Exceedone\Exment\Services\Meili\MeiliSync::handle($payload[0] ?? null, 'delete');
            \Exceedone\Exment\Services\Meili\MeiliDefinitionSync::handle($payload[0] ?? null);
        });
        // A record restored from the trash is not saved again (ISS03092), so
        // 'restored' is what brings it back to the index; other models still
        // fire 'saved' on restore, and a duplicate upsert job is harmless.
        \Illuminate\Support\Facades\Event::listen('eloquent.restored: *', function ($eventName, $payload) {
            \Exceedone\Exment\Services\Meili\MeiliSync::handle($payload[0] ?? null, 'upsert');
            \Exceedone\Exment\Services\Meili\MeiliSync::handleRestoredChildren($payload[0] ?? null);
        });
    }

    /**
     * The settings of the package that the config of the site does not have, below the first level
     * too (Services\ConfigDefaults). Not with a cached config, as mergeConfigFrom(): the cache was
     * written with them ("php artisan config:cache" starts the application without the cache).
     *
     * @return void
     */
    protected function fillConfigDefaults()
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }
        $config = $this->app->make('config');
        foreach (array_keys(Services\ConfigDefaults::FILES) as $key) {
            Services\ConfigDefaults::fillConfig($config, $key);
        }
    }

    /**
     * Register the application services.
     *
     * @return void
     */
    public function register()
    {
        parent::register();
        require_once(__DIR__ . '/Services/Helpers.php');

        // Exment's connections (canConnection() and the rest) before anything can open one: a connection is made once
        // for the process, so one opened before this (the cache of the "database" store, the session, a query of a
        // provider or a plugin while the application boots) stays Illuminate's class, and every page and command
        // that asks it canConnection() fails (rc24: CACHE_STORE=database and a wrong prefix)
        $this->bootDatabase();

        // "throttle:10,1" counts an IPv6 address as its /64 (ISS02909)
        $this->app->bind(\Illuminate\Routing\Middleware\ThrottleRequests::class, Middleware\ThrottleRequests::class);

        // an object somebody keeps in the cache, which cannot be read back: told in the log
        Services\CachedObjectWarning::register();

        // the class of a custom table is built when it is first used (ISS00413)
        Services\ClassBuilder::registerAutoloader();

        // the classes of the plugins made while the application boots are for the boot only
        Plugin::forgetBootClasses();
        $this->app->booted(function () {
            Plugin::forgetBootClasses();
        });

        $this->mergeConfigFrom(
            __DIR__ . '/../config/exment.php',
            'exment'
        );

        // global search config.
        $this->mergeConfigFrom(
            __DIR__.'/../config/meilisearch.php',
            'meilisearch'
        );

        // a site with its own config/exment.php: the settings added later inside an array it has
        // (as ai_agent) are filled in too - mergeConfigFrom() merges the first level only
        $this->fillConfigDefaults();

        // the routes of Passport are under admin/oauth, with Exment's middleware (RouteOAuthServiceProvider):
        // Passport does not register its own ones under /oauth, a way around the IP filter, the two-factor
        // login and the maintenance mode
        Passport::ignoreRoutes();

        // the secrets of the server from a service, not .env (ISS00152): before anything connects.
        // Not for a command that writes or shows the settings (config:cache, also from Artisan::call,
        // makes a fresh application in this process: it must not write them)
        $this->app->make('events')->listen(\Illuminate\Console\Events\CommandStarting::class, function ($event) {
            Services\Encryption\ServerSecrets::onCommand($event->command);
        });
        try {
            Services\Encryption\ServerSecrets::apply();
        } catch (\Throwable $e) {
            // as .env says (the security check tells why)
        }

        // the keys APP_KEY had before, read too (ISS00152): before the encrypter is made
        if (empty(config('app.previous_keys')) && strval(config('exment.app_previous_keys', '')) !== '') {
            config(['app.previous_keys' => array_values(array_filter(array_map('trim', explode(',', strval(config('exment.app_previous_keys'))))))]);
        }

        // left by the job before: this comes before the next job is fetched, and a queue in the database fetches it in a
        // transaction, which cannot begin in one that was rolled back (no answer here: false would make the worker wait)
        $this->app->make('events')->listen(\Illuminate\Queue\Events\Looping::class, function (): void {
            \Exceedone\Exment\Exceptions\TransactionRolledBackException::endAll();
        });

        // maintenance mode: the queue workers wait (a listener of Looping that answers false)
        $this->app->make('events')->listen(\Illuminate\Queue\Events\Looping::class, function () {
            return \Exceedone\Exment\Services\MaintenanceMode::stopsQueue() ? false : null;
        });
        // each job of a queue worker reads the data as it is now: what an earlier job kept in this
        // process (the records it read, as the parent of a record and its person in charge) is
        // dropped. Not on the sync queue, which runs inside the caller's request.
        $this->app->make('events')->listen(\Illuminate\Queue\Events\JobProcessing::class, function ($event) {
            if ($event->connectionName === 'sync' || $event->job instanceof \Illuminate\Queue\Jobs\SyncJob) {
                return;
            }
            // left by the job before
            \Exceedone\Exment\Exceptions\TransactionRolledBackException::endAll();
            \Exceedone\Exment\Model\System::clearRequestSession();
            // and the generation of the cache, read again: a job within a second of the one before would read the
            // values of before a change made meanwhile from a store that keeps them (redis)
            \Exceedone\Exment\Model\System::forgetCacheGeneration();
            // and the indexes of the tables: a name another process dropped meanwhile is an error in IGNORE INDEX (1176)
            \Exceedone\Exment\Services\Storage\StorageListIndexHint::forget();
        });

        // register global middleware.
        $kernel = $this->app->make(Kernel::class);
        foreach ($this->middleware as $middleware) {
            $kernel->pushMiddleware($middleware);
        }
        // the pages of the backup while a restore goes on (ISS02943): first of all, before the
        // maintenance (the restore has the site down), the session and the database. The other
        // requests go on to the maintenance as before.
        $kernel->prependMiddleware(\Exceedone\Exment\Middleware\BackupRestoreGuard::class);
        // a site not installed whose .env cannot be written: a page that says so, before the
        // session and the cookies (AppKey::ensure)
        $kernel->prependMiddleware(\Exceedone\Exment\Middleware\EnvNotWritable::class);
        // around the maintenance of Laravel ("down"), which answers before MarkResponse
        $kernel->prependMiddleware(\Exceedone\Exment\Middleware\MarkMaintenance::class);

        // Exment's API routes use the "api" group and its "api" rate limiter (RouteServiceProvider).
        // The Laravel 10 app Kernel had "throttle:api" in that group; Laravel 11+ adds it only when
        // bootstrap/app.php calls throttleApi(), so add it here unless the app already throttles the group.
        $apiGroup = $kernel->getMiddlewareGroups()['api'] ?? null;
        if (is_array($apiGroup) && !collect($apiGroup)->contains(function ($m) {
            // @phpstan-ignore function.alreadyNarrowedType (typed string on Laravel 13; kept as a runtime guard)
            return is_string($m) && (str_starts_with($m, 'throttle') || str_starts_with($m, ThrottleRequests::class));
        })) {
            $kernel->prependMiddlewareToGroup('api', 'throttle:api');
        }

        // register route middleware.
        foreach ($this->routeMiddleware as $key => $middleware) {
            app('router')->aliasMiddleware($key, $middleware);
        }

        // register database
        $this->app->resolving('db', function ($db, $app) {
            $db->extend('mariadb', function ($config, $name) use ($app) {
                return (new ExmentDatabase\Connectors\MariaDBConnectionFactory($app))->make($config, $name);
            });
        });

        // bind plugin for page
        $this->app->bind(PluginPublicBase::class, function ($app) {
            return Plugin::getPluginPageModel();
        });
        $this->app->bind(PluginApiBase::class, function ($app) {
            return Plugin::getPluginPageModel();
        });
        $this->app->bind(PluginCrudBase::class, function ($app) {
            return Plugin::getPluginPageModel();
        });
        $this->app->bind(PublicForm::class, function ($app) {
            return PublicForm::getPublicFormByRequest();
        });
        $this->app->bind(CustomTable::class, function ($app) {
            return CustomTable::findByEndpoint();
        });

        $this->app->bind(EarthquakeFeedInterface::class, P2pQuakeFeed::class);

        // asked before bulkinsert / restore write anything (W4); refuses only while a table is not
        // plain JSON storage - with every table JSON it allows all, as before (Stage B block 1)
        $this->app->bindIf(\Exceedone\Exment\Services\BulkLoad\BulkLoadPreflight::class, \Exceedone\Exment\Services\Storage\StorageStateBulkLoadPreflight::class);

        // hybrid storage: table conversion (and creating a table with typed columns) is offered only while
        // both switches are on - the server (EXMENT_STORAGE_CONVERSION_ENABLED, off by default) and the
        // feature in Feature management (off until turned on). Otherwise UnavailableConversion: every step
        // forward is refused, the steps back to JSON still run (ConversionSwitch)
        $this->app->bindIf(\Exceedone\Exment\Services\Storage\ConversionAvailability::class, function () {
            return \Exceedone\Exment\Services\Storage\ConversionSwitch::availability();
        });

        // told about value writes Exment can see coming; observes nothing (W6)
        $this->app->bindIf(\Exceedone\Exment\Model\ValueWriteObserver::class, \Exceedone\Exment\Model\NullValueWriteObserver::class);

        $this->app->bind(\Exceedone\Exment\Services\Line\LineMessagingClient::class, function () {
            return new \Exceedone\Exment\Services\Line\LineMessagingClient();
        });

        // mail with OAuth 2.0 (ISS02913): the mailer MailOAuth::applyConfig() sets. Added when the
        // mail manager is made: in register() it is not there yet (MailServiceProvider is deferred)
        $this->callAfterResolving('mail.manager', function (\Illuminate\Mail\MailManager $manager) {
            $manager->extend(\Exceedone\Exment\Services\MailOAuth\MailOAuth::MAILER, function (array $config) {
                return \Exceedone\Exment\Services\MailOAuth\MailOAuth::transport($config);
            });
        });

        // guard provider
        // Laravel 13 binds the custom-creator closure's $this to the AuthManager (not this
        // provider), so $this->makeGuard() would be proxied to the default guard and fail.
        // Capture the provider explicitly and use the $app argument instead of $this.
        $provider = $this;
        Auth::extend('publicformtoken', function ($app, $name, array $config) use ($provider) {
            return tap($provider->makeGuard($config), function ($guard) use ($app) {
                $app->refresh('request', $guard, 'setRequest');
            });
        });

        // Set error page
        if (!boolval(config('exment.disable_exment_exception_handler', false))) {
            $this->app->singleton(
                \Illuminate\Contracts\Debug\ExceptionHandler::class,
                \Exceedone\Exment\Exceptions\Handler::class
            );
        }

        // the settings the operator of the server decides, over the config of the site (ISS02861)
        Services\OperatorConfig::apply();
    }

    // @phpstan-ignore-next-line
    protected function publish()
    {
        $this->publishes([__DIR__ . '/../config' => config_path()]);
        $this->publishes([__DIR__ . '/../public' => public_path('')], 'public');
        $this->publishes([__DIR__ . '/../resources/views/vendor' => resource_path('views/vendor')], 'views_vendor');
        $this->publishes([base_path('vendor/' . Define::COMPOSER_PACKAGE_NAME_EXMENT_ADMIN . '/resources/assets') => public_path('vendor/open-admin')], 'open-admin-assets-exment');
        $this->publishes([base_path('vendor/' . Define::COMPOSER_PACKAGE_NAME_EXMENT_ADMIN . '/resources/lang') => resource_path('lang')], 'open-admin-lang-exment');
        $this->publishes([__DIR__ . '/../resources/lang_vendor' => resource_path('lang')], 'lang_vendor');
    }

    // @phpstan-ignore-next-line
    protected function load()
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'exment');
        $this->loadTranslationsFrom(__DIR__ . '/../resources/lang', 'exment');

        // exment:update and cache:clear: no plugin is read, so that a broken one cannot stop them
        if (PluginBootGuard::skipsBoot()) {
            return;
        }

        // load plugins
        if (!canConnection() || !hasTable(SystemTableName::PLUGIN)) {
            return;
        }

        // on every page, the login too: an error of one plugin leaves out that plugin only
        $pluginPages = Plugin::getByPluginTypes(PluginType::PLUGIN_TYPE_PLUGIN_USE_VIEW(), true);
        foreach ($pluginPages as $pluginPage) {
            if (!is_object($pluginPage) || !method_exists($pluginPage, '_getLoadView')) {
                // e.g. its files replaced by a version of other types: the class made is another one
                PluginBootGuard::report($pluginPage, 'views', (is_object($pluginPage) ? get_class($pluginPage) : gettype($pluginPage)) . ' has no _getLoadView()');
                continue;
            }
            PluginBootGuard::run($pluginPage, 'views', function () use ($pluginPage) {
                if (!is_null($items = $pluginPage->_getLoadView())) {
                    $this->loadViewsFrom($items[0], $items[1]);
                }
                if (method_exists($pluginPage, '_getLoadTranslation') && !is_null($items = $pluginPage->_getLoadTranslation())) {
                    $this->loadTranslationsFrom($items[0], $items[1]);
                }
            });
        }
    }

    // @phpstan-ignore-next-line
    protected function bootApp()
    {
        foreach ($this->serviceProviders as $serviceProvider) {
            $this->app->register($serviceProvider);
        }

        $this->commands($this->commands);

        if (!$this->app->runningInConsole()) {
            $this->commands(\Laravel\Passport\Console\KeysCommand::class);
        }

        if (config('admin.https') || config('admin.secure')) {
            \URL::forceScheme('https');
            // @phpstan-ignore-next-line
            $this->app['request']->server->set('HTTPS', true);
        }
        if (boolval(config('admin.use_app_url', false))) {
            \URL::forceRootUrl(config('app.url'));
        }
    }

    // @phpstan-ignore-next-line
    protected function bootSchedule()
    {
        if (!$this->app->runningInConsole()) {
            return;
        }

        // set hourly event
        $this->app->booted(function () {
            $schedule = $this->app->make(Schedule::class);
            if (boolval(config('meilisearch.repair_enabled')) && is_null(static::meiliRepairAt())) {
                \Illuminate\Support\Facades\Log::warning(
                    "[Meili] ignoring index repair schedule: '" . strval(config('meilisearch.repair_at', '03:00')) . "' is not a HH:MM time."
                );
            }
            static::registerSchedule($schedule);

            // maintenance mode: the planned start and end (the tick); in maintenance the others are skipped
            foreach ($schedule->events() as $event) {
                $command = strval($event->command);
                if (static::isMaintenanceTick($command)) {
                    continue;
                }
                $event->skip(function () use ($command) {
                    return \Exceedone\Exment\Services\MaintenanceMode::skipsScheduled($command);
                });
            }

            // a job with nothing to do now is not started: each is a process that boots Exment
            foreach ($schedule->events() as $event) {
                $event->skip(function () use ($event) {
                    return \Exceedone\Exment\Services\ScheduledJobs\IdleChecks::idle($event);
                });
            }

            // Log debug
            \Exceedone\Exment\Middleware\ExmentDebug::logSchedule($schedule);
        });

        // what the scheduler did, for the tuning page: whether cron runs it, and how long its tasks take (ISS02823)
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\ScheduledTaskFinished::class, function ($event) {
            try {
                \Exceedone\Exment\Services\SystemRequire\Tuning\ScheduleStatus::record(
                    \Exceedone\Exment\Services\SystemRequire\Tuning\ScheduleStatus::taskName($event->task),
                    floatval($event->runtime)
                );
            } catch (\Throwable $ex) {
                // never stop the scheduler for this
            }
        });

        // the runs of each scheduled job, for the page "Scheduled jobs" (ISS02832): only while its feature is used
        \Exceedone\Exment\Services\ScheduledJobs\Recorder::listen();
    }

    /**
     * The scheduled jobs of Exment (php artisan schedule:run), on the schedule given. Static and
     * without side effects, so that the page "Scheduled jobs" builds the same list on a new
     * Schedule (ISS02832). The console (bootSchedule) adds the skip in a maintenance and the debug.
     */
    public static function registerSchedule(Schedule $schedule): void
    {
        $schedule->command('exment:schedule')->hourly();
        // the heartbeat of the queue's worker, only while a queue is used (ISS02908)
        $schedule->command('exment:queue-heartbeat')->everyFiveMinutes()->when(function () {
            return \Exceedone\Exment\Services\QueueWorker::used();
        });
        // the queue run from cron, without a resident worker (ISS02836): every minute, at most 50 seconds
        $schedule->command('exment:queue-cron')->everyMinute()->withoutOverlapping(5)->when(function () {
            return \Exceedone\Exment\Services\QueueByCron::active();
        });
        // only when the safety check watches the feed: otherwise it would start PHP every minute for nothing (ISS02823)
        $schedule->command('exment:safetywatch')->cron(static::safetyWatchCron())->withoutOverlapping(10)->when(function () {
            return static::safetyWatchUsed();
        });
        // file server: empty the trash past the days of each workspace (ISS00293)
        $schedule->command('exment:file-server-purge')->dailyAt('03:30')->withoutOverlapping(60);
        // the sales pack: the invoices made every month (ISS02990, S6)
        $schedule->command('exment:invoice-schedule')->dailyAt('05:00')->withoutOverlapping(60);
        // the guests: tell before a guest ends, end the guests who do not sign in (ISS02980)
        $schedule->command('exment:guest-daily')->dailyAt('04:25')->withoutOverlapping(30);
        $schedule->command('exment:account-inactivity')->dailyAt('04:20')->withoutOverlapping(30);
        // the thinning of the older versions of the attachments (ISS02982): nothing while the feature is off
        $schedule->command('exment:version-thin schedule')->dailyAt('04:25')->withoutOverlapping(120);
        $schedule->command('exment:access-review')->dailyAt('04:40')->withoutOverlapping(30);
        // the fingerprints of the secrets, so that a change is dated on its day (ISS00152, stage 4)
        $schedule->call(function () {
            \Exceedone\Exment\Services\Encryption\SecretAges::record();
        })->dailyAt('04:45')->name('exment:secret-ages')->withoutOverlapping(10);
        // the encrypted values can be read with the keys of now (ISS03002): only on a site with keys of its own
        $schedule->command('exment:data-key check')->dailyAt('04:55')->withoutOverlapping(60)->when(function () {
            return \Exceedone\Exment\Services\Encryption\DataKeys::configured();
        });

        // Daily index repair (fix drift accumulated from missed/failed sync
        // jobs). Uses exment:meili-reconcile (only re-indexes missing docs + removes
        // orphans) instead of a full exment:meili-index reindex, so it is cheap.
        $repairAt = boolval(config('meilisearch.repair_enabled')) ? static::meiliRepairAt() : null;
        if (!is_null($repairAt)) {
            $schedule->command('exment:meili-reconcile')
                ->dailyAt($repairAt)
                ->withoutOverlapping()
                ->runInBackground();
        }

        // the text of the files attached before the search of the attachments on the database was
        // turned on: a step every five minutes, only while it runs (ISS02836)
        $schedule->command('exment:file-text-backfill')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->when(function () {
                try {
                    return \Exceedone\Exment\Services\Meili\FileTextBackfill::running();
                } catch (\Throwable $e) {
                    return false;
                }
            });

        // set cron event
        try {
            if (hasTable(SystemTableName::PLUGIN)) {
                $plugins = Plugin::getCronBatches();
                foreach ($plugins as $plugin) {
                    // a plugin whose cron cannot be read is left out, the others are kept
                    PluginBootGuard::run($plugin, 'schedule', function () use ($schedule, $plugin) {
                        $cron = strval(array_get($plugin, 'options.batch_cron'));
                        if (!\Cron\CronExpression::isValidExpression($cron)) {
                            throw new \InvalidArgumentException("the cron of the batch '{$cron}' is not valid");
                        }
                        $schedule->command("exment:batch {$plugin->id}")->cron($cron);
                    });
                }
            }
        } catch (\Throwable $ex) {
            // the plugins cannot be read (the database): the schedule of Exment is made without them
        }

        // the jobs an application added (CoreExtensions::addSchedule())
        foreach (\Exceedone\Exment\Services\CoreExtensions::schedules() as $register) {
            $register($schedule);
        }

        // the data sync (ISS00113): the mappings whose time has come, while the feature is used
        $schedule->command('exment:sync')->everyFiveMinutes()->withoutOverlapping(30)->when(function () {
            return \Exceedone\Exment\Services\Sync\SyncEngine::enabled();
        });

        // the logs older than they are kept (ISS02839)
        $schedule->command('exment:log-maintenance')->dailyAt('03:40')->withoutOverlapping(60);
        // the alerts of the logs (ISS00150): the hour before, a few minutes after the hour
        $schedule->command('exment:log-alerts')->hourlyAt(5)->withoutOverlapping(30);
        // the chain of the logs (ISS00150, stage 2): the new rows every 5 minutes, the check at night (after the retention at 03:40 deletes, outside 04:00-05:00)
        $schedule->command('exment:log-seal')->everyFiveMinutes()->withoutOverlapping(30);
        $schedule->command('exment:log-verify')->dailyAt('05:10')->withoutOverlapping(120);
        // the data of the countries of the addresses (ISS00103): before the jobs of the night
        $schedule->command('exment:geoip-update')->dailyAt('02:40')->withoutOverlapping(60);

        // the deleted data past the days of its table: archived, then deleted for good (ISS00147)
        $schedule->command('exment:trash-purge')->dailyAt('03:50')->withoutOverlapping(120);
        // the data archive (ISS02970): the sources with a policy, then the purge of its trash (only
        // while the feature is used)
        $schedule->command('exment:data-archive schedule')->dailyAt('04:00')->withoutOverlapping(180);
        // the IT audit report of the month or the quarter before, when it is set (ISS02840)
        $schedule->command('exment:audit-report')->dailyAt('04:10')->withoutOverlapping(60);
        // the rows saved in the old form while a table was converted: also by the web requests, after their answer
        $schedule->command('exment:storage-late-rows --due')->everyTenMinutes()->withoutOverlapping(30)->when(function () {
            try {
                return \Exceedone\Exment\Services\Storage\LateRows::due();
            } catch (\Throwable $e) {
                return false;
            }
        });
        // the counts of the data for the tuning page (ISS02927)
        $schedule->command('exment:tuning-data')->dailyAt('04:30')->withoutOverlapping(120);
        // the upkeep of the database at the hour of its plan (ISS02989): nothing without a plan
        $schedule->command('exment:db-maintenance scheduled')->hourlyAt(15)->withoutOverlapping(360);
        // the numbers of the page "Insights", after the counts of the data (ISS02964)
        $schedule->command('exment:insights')->dailyAt('04:50')->withoutOverlapping(120);
        // the automations of trigger "schedule" whose time came (ISS00165), while the feature is used
        $schedule->command('exment:automation-schedule')->everyFiveMinutes()->withoutOverlapping(10)->when(function () {
            return \Exceedone\Exment\Services\Automation\Triggers::used();
        });
        // the postal code data of Japan Post (updated by Japan Post at the end of a month): imported
        // again when it changed, while the feature is used with the data on the server
        $schedule->command('exment:postal-import --scheduled')->monthlyOn(3, '05:20')->withoutOverlapping(120)->when(function () {
            return \Exceedone\Exment\Console\PostalImportCommand::scheduled();
        });

        // maintenance mode: the planned start and end (never skipped in a maintenance)
        $schedule->command('exment:maintenance tick')->everyMinute()->withoutOverlapping(5);

        // a SaaS: the sites of one server shifted by a few minutes, the same each time (off when not set)
        \Exceedone\Exment\Services\ScheduledJobs\ScheduledJobs::spread($schedule);
    }

    /**
     * The time of the daily index repair (config meilisearch.repair_at, HH:MM), null when it is not a time.
     */
    public static function meiliRepairAt(): ?string
    {
        $repairAt = (string) config('meilisearch.repair_at', '03:00');
        return preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D', $repairAt) ? $repairAt : null;
    }

    /**
     * Whether a command of the schedule is "exment:maintenance tick" (not skipped in a maintenance).
     */
    public static function isMaintenanceTick(string $command): bool
    {
        return str_ends_with(trim(str_replace(["'", '"'], '', $command)), 'exment:maintenance tick');
    }

    /**
     * The cron expression of "exment:safetywatch" (config exment.safety_check.watch_interval).
     * Impure: it reads the config, so two calls may answer differently.
     *
     * @phpstan-impure
     */
    public static function safetyWatchCron(): string
    {
        // config exment.safety_check.watch_interval: 1, 5, 10 or 15 minutes; anything else is 5
        $minutes = intval(config('exment.safety_check.watch_interval', 5));
        if (!in_array($minutes, [1, 5, 10, 15], true)) {
            $minutes = 5;
        }

        return $minutes === 1 ? '* * * * *' : '*/' . $minutes . ' * * * *';
    }

    /**
     * Whether "exment:safetywatch" has anything to do: the safety check is used and watches the earthquake feed.
     */
    public static function safetyWatchUsed(): bool
    {
        try {
            return \Exceedone\Exment\Services\Features::enabled(\Exceedone\Exment\Services\Features::SAFETY_CHECK)
                && boolval(\Exceedone\Exment\Model\System::safety_check_auto_enabled());
        } catch (\Throwable $ex) {
            // before the install: let the command decide
            return true;
        }
    }

    // @phpstan-ignore-next-line
    protected function bootPassport()
    {
        // adding rule for laravel-passport
        Client::creating(function (Client $client) {
            $client->incrementing = false;
            $client->id = make_uuid();
        });
        Client::retrieved(function (Client $client) {
            $client->incrementing = false;
        });
        Passport::tokensCan(ApiScope::transArray('api.scopes'));
    }


    // @phpstan-ignore-next-line
    protected function bootSetting()
    {
        Initialize::requireBootstrap();

        // Extend --------------------------------------------------
        Auth::provider('exment-auth', function ($app, array $config) {
            // Return an instance of Illuminate\Contracts\Auth\UserProvider...
            return new Providers\LoginUserProvider($app['hash'], LoginUser::class);
        });
        Auth::provider('publicform-provider-driver', function ($app, array $config) {
            // Return an instance of Illuminate\Contracts\Auth\UserProvider...
            return new Providers\PublicFormUserProvider($app['hash'], LoginUser::class);
        });

        \Validator::resolver(function ($translator, $data, $rules, $messages, $customAttributes) {
            return new ExmentCustomValidator($translator, $data, $rules, $messages, $customAttributes);
        });

        foreach (['exment', 'backup', 'plugin', 'template'] as $driverKey) {
            Storage::extend("exment-driver-$driverKey", function ($app, $config) use ($driverKey) {
                return Driver::getExmentDriver($app, $config, $driverKey);
            });
        }

        Initialize::initializeConfig(false);

        // demo mode: drop Slack, Teams and other outside notifications
        \Exceedone\Exment\Services\DemoMode::boot();

        if (method_exists("\ExmentAdminCore\Admin\Admin", "registered")) {
            Admin::registered(function () {
                Initialize::registeredLaravelAdmin();
            });
        } else {
            Admin::booting(function () {
                Initialize::registeredLaravelAdmin();
            });
        }
    }

    /**
     * Boot database for extend
     *
     * @return void
     */
    protected function bootDatabase()
    {
        Connection::resolverFor('mysql', function (...$parameters) {
            return new ExmentDatabase\MySqlConnection(...$parameters);
        });
        Connection::resolverFor('mariadb', function (...$parameters) {
            return new ExmentDatabase\MariaDBConnection(...$parameters);
        });
        Connection::resolverFor('sqlsrv', function (...$parameters) {
            return new ExmentDatabase\SqlServerConnection(...$parameters);
        });
        static::dropForeignConnections($this->app);
    }

    /**
     * A connection opened before Exment's classes were registered (by another provider or a plugin while the
     * application boots) is Illuminate's class for the rest of the process: it is closed, so that the next use opens
     * Exment's one. Not one inside a transaction (it is left, and said in the log). Never stops the boot.
     *
     * @param \Illuminate\Contracts\Foundation\Application $app
     */
    public static function dropForeignConnections($app): void
    {
        try {
            // only when the manager is already made: making it here would come before its extensions (register())
            if (!$app->resolved('db')) {
                return;
            }
            $manager = $app->make('db');
            foreach ($manager->getConnections() as $name => $connection) {
                if (!in_array($connection->getDriverName(), ['mysql', 'mariadb', 'sqlsrv'], true)
                    || $connection instanceof ExmentDatabase\ConnectionInterface) {
                    continue;
                }
                if ($connection->transactionLevel() > 0) {
                    \Log::warning('[Exment] the database connection ' . $name . ' was opened before Exment registered its connections and is in a transaction: it is kept');
                    continue;
                }
                $manager->purge($name);
            }
        } catch (\Throwable $e) {
            // nothing to drop
        }
    }

    /**
     * Register the application's policies.
     *
     * @return void
     */
    public function registerPolicies()
    {
        foreach ($this->policies as $key => $value) {
            Gate::policy($key, $value);
        }
    }

    /**
     * Get the policies defined on the provider.
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    public function policies()
    {
        return $this->policies;
    }

    /**
     * Get Middleware Groups
     * *Merge adminapioauth, adminwebapi
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    public function getMiddlewareGroups()
    {
        ////// register middleware group.
        $middlewareGroups = $this->middlewareGroups;
        // append oauth login
        $middleware = $middlewareGroups['admin'];
        foreach ($middleware as &$m) {
            if ($m == 'admin.web-ipfilter') {
                $m = 'admin.api-ipfilter';
            }
            if ($m == 'admin.country-filter:web') {
                $m = 'admin.country-filter:api';
            }
        }
        $middlewareGroups['adminapioauth'] = $middleware;

        // append adminwebapi and publicformapi
        $middleware = $middlewareGroups['adminapi'];
        foreach ($middleware as &$m) {
            if ($m == 'admin.api-ipfilter') {
                $m = 'admin.web-ipfilter';
            }
            if ($m == 'adminapi.auth') {
                $m = 'adminwebapi.auth';
            }
            // the web API of the pages: the time zone of the user too
            if ($m == 'exment.user-locale:api') {
                $m = 'exment.user-locale';
            }
            // the web API of the pages: as the pages
            if ($m == 'exment.maintenance:api') {
                $m = 'exment.maintenance:webapi';
            }
        }
        $middlewareGroups['adminwebapi'] = $middleware;

        $middleware = $middlewareGroups['adminapi'];
        foreach ($middleware as &$m) {
            if ($m == 'adminapi.auth') {
                $m = 'publicformapi.auth';
            }
            if ($m == 'exment.maintenance:api') {
                $m = 'exment.maintenance:public';
            }
        }
        $middlewareGroups['publicformapi'] = $middleware;

        return $middlewareGroups;
    }


    /**
     * Make an instance of the token guard.
     *
     * @param  array  $config
     * @return \Illuminate\Auth\RequestGuard
     */
    // @phpstan-ignore-next-line
    public function makeGuard(array $config)
    {
        return new RequestGuard(function ($request) use ($config) {
            return (new PublicFormGuard(
                Auth::createUserProvider($config['provider']),
                // @phpstan-ignore-next-line
                $this->app['request']
            ))->user();
        // @phpstan-ignore-next-line
        }, $this->app['request']);
    }
}
