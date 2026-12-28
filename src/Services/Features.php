<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Enums\JoinedOrgFilterType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\System;
use Illuminate\Http\Request;

/**
 * The features of the site that an administrator turns on (Admin setting →
 * Feature management).
 *
 * Exment is used by many sites, so a new feature is off until a system
 * administrator turns it on: updating the site does not change its pages or
 * its menu. The rules, from the top (a lower one never opens more than the
 * one above it):
 *
 * 1. the server: EXMENT_FEATURES_LOCKED=file_server,studio keeps features off
 *    whatever the administrators of the site choose (a SaaS)
 * 2. the site: the feature is used or not ("features" below). When it is not,
 *    its pages and its API answer "not found", even when the URL is opened
 *    directly, and its menus are hidden. Its data stays: turning it on again
 *    brings everything back. A new feature is off until it is turned on; only
 *    Exment's own pages for the system administrators (as Tuning) may be on
 *    from the start ("default"). A plugin cannot ask for it: it has "existing".
 * 3. who: all users, or the users of some role groups (none chosen: the
 *    system administrators only, who always may)
 * 4. the settings of the feature itself (as the permissions of the tables
 *    for Studio, or the permissions of a workspace)
 *
 * The plugins are on the same page, with what they had already (their
 * "active" flag and the plugin_access permission of the role groups), and the
 * menu flag kept here. A plugin may register a feature of its own
 * (Features::register()) and check it in its pages (Features::allowed()).
 *
 * The setting is the system setting "features" (json):
 * {"file_server": {"enabled": true, "role_groups": [1, 3], "menu": true},
 *  "plugin:<plugin name>": {"menu": false}, "_since": "<when the site got this page>"}
 * role_groups: null = all users, [] = the system administrators only.
 */
class Features
{
    public const SETTING = 'features';

    public const FILE_SERVER = 'file_server';
    public const FILE_SERVER_DAV = 'file_server_dav';
    public const STUDIO = 'studio';
    public const TUNING = 'tuning';
    public const API_KEYS = 'api_keys';
    public const MCP = 'mcp';
    /** Making tables from MCP (ISS02962): plan_table, create_table. */
    public const MCP_BUILD = 'mcp_build';
    /** Adding and changing rows from MCP, for the tables and role groups chosen: Services\Mcp\McpWriting. */
    public const MCP_WRITE = 'mcp_write';
    /** The AI agents (ISS03067): an AI does a part of the work of a workflow step or of a plugin. */
    public const AI_AGENT = 'ai_agent';
    /** AI-OCR (ISS03119): an AI reads a document into the form of a new row, with BYO AI */
    public const BYO_AI_OCR = 'byo_ai_ocr';
    /** The chatbot (ISS03119): a page to ask an AI questions, with BYO AI */
    public const BYO_AI_CHAT = 'byo_ai_chat';
    public const SAFETY_CHECK = 'safety_check';
    public const DATA_MAINTENANCE = 'data_maintenance';
    public const TEAMS_NOTIFY = 'teams_notify';
    public const WEBHOOK_NOTIFY = 'webhook_notify';
    public const LINE_WORKS_NOTIFY = 'lineworks_notify';
    public const CHATWORK_NOTIFY = 'chatwork_notify';
    public const MAIL_OAUTH = 'mail_oauth';
    public const SALES = 'sales';
    /** The general affairs pack: rooms and equipment with their bookings, the filings and renewals. */
    public const GENERAL_AFFAIRS = 'general_affairs';
    /** The design document of the site (Services\SiteSpec, ISS02953). */
    public const SITE_SPEC = 'site_spec';
    /** The packs that were templates only (ISS03035): installed and brought up to date in Feature management. */
    public const ASSET = 'asset';
    public const HR = 'hr';
    public const REQUEST = 'request';
    public const CONTRACT = 'contract';
    /** The site design: the settings and the screens of every day apart, themes (ISS03011). */
    public const SITE_THEME = 'site_theme';
    /**
     * The three layers of the screens (ISS03105): the settings in their own place (the manage
     * prefix), the bar at the top, the public site. Registered and off; hidden until a screen
     * uses them.
     */
    public const ADMIN_AREA = 'admin_area';
    public const ADMIN_BAR = 'admin_bar';
    public const PUBLIC_SITE = 'public_site';

    /** The key of the menu flag of a plugin in the setting. */
    public const PLUGIN_PREFIX = 'plugin:';

    /** The header of the answers of deny() (Exment::error gives them as they are when they are thrown). */
    public const DENIED_HEADER = 'X-Exment-Feature-Denied';

    /** When the site got Feature management (the plugins installed before it keep their features). */
    public const SINCE = '_since';

    /**
     * The features a new site had when it was installed (written by the
     * migration on a new site only): they are not new to it, nothing is told
     * of them. A feature added by a later update is not in it.
     */
    public const KNOWN = '_known';

    /**
     * The features of plugins (Features::register()).
     *
     * @var array<string, array<string, mixed>>
     */
    protected static array $registered = [];

    /**
     * The role groups of the users (per request).
     *
     * @var array<int, int[]>
     */
    protected static array $userRoleGroups = [];

    /**
     * The plugins (per request).
     *
     * @var Plugin[]|null
     */
    protected static ?array $plugins = null;

    /**
     * The definitions (core() + the plugins'), kept until one more is registered.
     *
     * @var array<string, array<string, mixed>>|null
     */
    protected static ?array $definitions = null;

    /** Whether the classes of the plugin pages were made here (the routes cached). */
    protected static bool $pluginsBooted = false;

    /** The cache of what the plugins registered (the routes cached). */
    public const PLUGINS_CACHE_KEY = 'exment_features_plugins_';

    public const PLUGINS_CACHE_SECONDS = 3600;

    protected static ?bool $routesCachedForTests = null;

    /**
     * The stored settings and their decoded array (settings())
     *
     * @var array{0: mixed, 1: array<string, mixed>}|null
     */
    protected static ?array $settingsMemo = null;

    /**
     * core() as it was made, with what it was made for (whether the server offers the typed
     * columns): made once, not again for each feature a plugin registers and each time the
     * definitions are made again (53 times in one request of a site with 7 plugins).
     *
     * @var array{0: string, 1: array<string, array<string, mixed>>}|null
     */
    protected static ?array $coreMemo = null;

    /** How many times core() was made (for the tests). */
    protected static int $coreBuilds = 0;

    /**
     * The features of Exment itself (the file server when Exment has it).
     *
     * - endpoints: the first part of the URL after the prefix of the admin
     *   pages (and of the API, after "api/" or "webapi/")
     * - menu: the system menu (admin_menu.menu_name) of the feature
     *
     * @return array<string, array<string, mixed>>
     */
    public static function core(): array
    {
        // what the list depends on besides the code: the server switch of the typed columns
        $for = Storage\ConversionSwitch::serverEnabled() ? 'conversion' : '';
        if (static::$coreMemo !== null && static::$coreMemo[0] === $for) {
            return static::$coreMemo[1];
        }
        $core = static::makeCore();
        static::$coreBuilds++;
        static::$coreMemo = [$for, $core];
        return $core;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected static function makeCore(): array
    {
        $core = [];
        if (class_exists('\Exceedone\Exment\Services\FileServer\Library')) {
            $core[static::FILE_SERVER] = static::definition([
                'label' => 'exment::exment.feature.features.file_server',
                'description' => 'exment::exment.feature.features.file_server_help',
                'endpoints' => ['file_server'],
                'menu' => 'file_server',
                'manual' => 'file_server',
            ]);
            // the file server in WebDAV (ISS02981): off until it is turned on (a site, a tenant)
            $core[static::FILE_SERVER_DAV] = static::definition([
                'label' => 'exment::exment.feature.features.file_server_dav',
                'description' => 'exment::exment.feature.features.file_server_dav_help',
                'manual' => 'file_server',
            ]);
        }
        $core[static::STUDIO] = static::definition([
            'label' => 'exment::exment.feature.features.studio',
            'description' => 'exment::exment.feature.features.studio_help',
            // the phone app (/app, its manifest, service worker and code) is a part of Studio
            'endpoints' => ['studio', 'app'],
            'api' => ['studio'],
            'menu' => 'studio',
            'manual' => 'studio',
        ]);
        // the API keys of the users (Services\UserApiKeys, ISS00437): off until an administrator
        // turns it on and chooses the role groups whose users may make keys
        $core[static::API_KEYS] = static::definition([
            'label' => 'exment::exment.feature.features.api_keys',
            'category' => static::CATEGORY_INTEGRATION,
            'description' => 'exment::exment.feature.features.api_keys_help',
            'manual' => 'api_key',
            'endpoints' => ['auth/api_keys'],
        ]);
        // the API of the members (Controllers\ApiMemberController, ISS00335): the users of an
        // organization and the members of the role groups. Off until it is turned on; who may use it
        // is the permission of the role groups. Only its own paths ("*" is one part of the path):
        // webapi/user/... and webapi/organization/... are also the API of the screens for the
        // tables user and organization (the cell style presets, the filters), which must not need it
        $core[\Exceedone\Exment\Controllers\ApiMemberController::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.api_members',
            'category' => static::CATEGORY_INTEGRATION,
            'description' => 'exment::exment.feature.features.api_members_help',
            'api' => ['organization/*/users', 'user/*/organizations', 'role_group'],
            'manual' => 'api_members',
            'who' => false,
        ]);
        // the MCP server (api/mcp, ISS00439): off until an administrator turns it on and
        // chooses the role groups whose users may use it from an AI
        // the column types of the plugins (ISS02874): new columns of them only while it is on
        $core[\Exceedone\Exment\Services\Plugin\PluginColumnTypes::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.plugin_column_types',
            'description' => 'exment::exment.feature.features.plugin_column_types_help',
            'manual' => 'plugin',
            'who' => false,
        ]);
        $core[static::MCP] = static::definition([
            'label' => 'exment::exment.feature.features.mcp',
            'category' => static::CATEGORY_AI,
            'description' => 'exment::exment.feature.features.mcp_help',
            'manual' => 'mcp',
            'api' => ['mcp'],
            // an AI (a client of MCP) reads and writes the data
            'ai' => true,
            // what of the data an AI is given (BYO AI): the masking of the texts
            'action' => ['label' => 'exment::exment.ai_masking.open', 'url' => admin_url('ai_masking')],
        ]);
        // adding and changing rows from MCP, apart from making tables:
        // on at first (it needs MCP, whose AI data policy was agreed to): it writes only in the tables opened
        // to AI as "Read and change" (AiDataFilter::tableWritable()); off, in none at all
        $core[static::MCP_WRITE] = static::definition([
            'label' => 'exment::exment.feature.features.mcp_write',
            'category' => static::CATEGORY_AI,
            'description' => 'exment::exment.feature.features.mcp_write_help',
            'requires' => static::MCP,
            'manual' => 'mcp',
            'ai' => true,
            'action' => ['label' => 'exment::exment.ai_tables.open', 'url' => admin_url('ai_tables')],
            'default' => true,
        ]);
        // making tables from MCP (ISS02962): the plan first, then the table as planned; for the
        // system administrators with a key of the scope table_write; off until it is turned on
        $core[static::MCP_BUILD] = static::definition([
            'label' => 'exment::exment.feature.features.mcp_build',
            'category' => static::CATEGORY_AI,
            'description' => 'exment::exment.feature.features.mcp_build_help',
            'requires' => static::MCP,
            'manual' => 'mcp',
            'who' => false,
            'ai' => true,
        ]);
        // the AI agents (ISS03067): an AI reads the data of a step of a workflow (or of a plugin) and
        // writes a draft in the columns chosen; people check it. Off until a system administrator
        // turns it on (the AI data policy agreed); its pages answer "not found" while it is off
        $core[static::AI_AGENT] = static::definition([
            'label' => 'exment::exment.feature.features.ai_agent',
            'category' => static::CATEGORY_AI,
            'description' => 'exment::exment.feature.features.ai_agent_help',
            'manual' => 'byo_ai',
            // the page of the usage (ai_usage) is of the guard of the data given to AI, with MCP too
            // (AiUsageController::allow, AiGuard::dataGuardActive); the records of BYO AI stay here
            'endpoints' => ['ai_agents', 'ai_agent_runs', 'ai_guard', 'ai_usage/records'],
            'who' => false,
            // the data of the tables chosen goes to the service of the AI
            'ai' => true,
            'action' => ['label' => 'exment::exment.ai_agent.open', 'url' => admin_url('ai_agents')],
        ]);
        // AI-OCR (ISS03119): on the form of a new row, an AI reads a document (an image or a PDF) into
        // the fields; the person checks and saves. With BYO AI (the provider, the key and the guard of
        // the AI agents, which it needs), and a model that reads documents chosen on the page of the
        // guard (none by default). Off until a system administrator turns it on (the AI data policy agreed)
        $core[static::BYO_AI_OCR] = static::definition([
            'label' => 'exment::exment.feature.features.byo_ai_ocr',
            'category' => static::CATEGORY_AI,
            'description' => 'exment::exment.feature.features.byo_ai_ocr_help',
            'manual' => 'byo_ai',
            'requires' => static::AI_AGENT,
            // the document and the names of the columns (masked) go to the service of the AI
            'ai' => true,
            'action' => ['label' => 'exment::exment.ai_guard.ocr.open', 'url' => admin_url('ai_guard')],
        ]);
        // the chatbot (ISS03119): a page where a person asks an AI questions (the button at the top).
        // With BYO AI (the provider, the key and the guard of the AI agents, which it needs), and a
        // model chosen on the page of the guard (none by default). Off until a system administrator
        // turns it on (the AI data policy agreed)
        $core[static::BYO_AI_CHAT] = static::definition([
            'label' => 'exment::exment.feature.features.byo_ai_chat',
            'category' => static::CATEGORY_AI,
            'description' => 'exment::exment.feature.features.byo_ai_chat_help',
            'manual' => 'byo_ai',
            'requires' => static::AI_AGENT,
            'endpoints' => ['byo_ai_chat'],
            // the questions and the turns before them (masked) go to the service of the AI
            'ai' => true,
            'action' => ['label' => 'exment::exment.ai_guard.chat.open', 'url' => admin_url('ai_guard')],
        ]);
        // the safety check: its page, the answer page (SafetyCheckAnswerController),
        // the automatic sending (exment:safetywatch) and its LINE answers. Every
        // site it was on before keeps it on (the migration keep_safety_check_feature);
        // a new site starts with it off. The LINE link stays: the notifications use LINE too.
        $core[static::SAFETY_CHECK] = static::definition([
            'label' => 'exment::exment.feature.features.safety_check',
            'description' => 'exment::exment.feature.features.safety_check_help',
            'endpoints' => ['safety_check'],
            'manual' => 'safety_check',
        ]);
        // phones and tablets with the modern design (Services\MobileLayout, ISS00357): off until it is turned on
        $core[MobileLayout::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.mobile_layout',
            'description' => 'exment::exment.feature.features.mobile_layout_help',
            'manual' => 'mobile',
        ]);
        // data maintenance of a table (#1829): delete the attachments of a table at once.
        // It deletes files for good, so it is off until an administrator turns it on; who may
        // use it is the permission to change the table (Permission::CUSTOM_TABLE).
        $core[static::DATA_MAINTENANCE] = static::definition([
            'label' => 'exment::exment.feature.features.data_maintenance',
            'description' => 'exment::exment.feature.features.data_maintenance_help',
            'endpoints' => ['data_maintenance'],
            'manual' => 'data_maintenance',
            'who' => false,
        ]);
        // the plugins a template carries (TemplatePlugins): a plugin is PHP that runs on the site,
        // so off until a system administrator turns it on; then a carried plugin (signed or not) is
        // installed only when a system administrator chooses so on the import, and uploads are allowed
        $core[\Exceedone\Exment\Services\TemplateImportExport\TemplatePlugins::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.template_plugins',
            'description' => 'exment::exment.feature.features.template_plugins_help',
            'endpoints' => ['template/plugins'],
            'manual' => 'template',
            'who' => false,
        ]);
        // notifications to a person's Teams chat through a Teams workflow (ISS02863): off until a
        // system administrator turns it on (and sets the address of the workflow)
        $core[static::TEAMS_NOTIFY] = static::definition([
            'label' => 'exment::exment.feature.features.teams_notify',
            'category' => static::CATEGORY_INTEGRATION,
            'description' => 'exment::exment.feature.features.teams_notify_help',
            'manual' => 'notify_teams',
            'who' => false,
        ]);
        // a notification as JSON to any URL (ISS02912): the data leaves the site, so it is off until
        // a system administrator turns it on
        $core[static::WEBHOOK_NOTIFY] = static::definition([
            'label' => 'exment::exment.feature.features.webhook_notify',
            'category' => static::CATEGORY_INTEGRATION,
            'description' => 'exment::exment.feature.features.webhook_notify_help',
            'manual' => 'notify_webhook',
            'who' => false,
        ]);
        // the data sync with other services (ISS00113): the system administrators only, off until
        // it is turned on
        $core[Sync\SyncEngine::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.data_sync',
            'category' => static::CATEGORY_INTEGRATION,
            'description' => 'exment::exment.feature.features.data_sync_help',
            'endpoints' => ['sync'],
            'menu' => 'sync',
            'manual' => 'sync',
            'who' => false,
        ]);
        // notifications to LINE WORKS (ISS00114): the data leaves the site, so it is off until a
        // system administrator turns it on (and sets the app)
        $core[static::LINE_WORKS_NOTIFY] = static::definition([
            'label' => 'exment::exment.feature.features.lineworks_notify',
            'category' => static::CATEGORY_INTEGRATION,
            'description' => 'exment::exment.feature.features.lineworks_notify_help',
            'manual' => 'notify_lineworks',
            'who' => false,
        ]);
        // notifications to a Chatwork room: the data leaves the site, so it is off until a system
        // administrator turns it on (and sets the API token)
        $core[static::CHATWORK_NOTIFY] = static::definition([
            'label' => 'exment::exment.feature.features.chatwork_notify',
            'category' => static::CATEGORY_INTEGRATION,
            'description' => 'exment::exment.feature.features.chatwork_notify_help',
            'manual' => 'notify_chatwork',
            'who' => false,
        ]);
        // the trash (Services\Trash, ISS00334): the deleted rows of all the tables on one page. Off
        // until it is turned on; who may use it is the permission to see the deleted rows of a table
        $core[Trash::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.trash',
            'description' => 'exment::exment.feature.features.trash_help',
            'manual' => 'trash',
            'endpoints' => ['trash'],
            'menu' => 'trash',
            'who' => false,
        ]);
        // the favorites and the search of the left menu (Services\MenuFavorites, ISS00357): off
        // until it is turned on; for every user, or the role groups chosen
        // the page of the contracts (Services\ContractApp): the contract pack of 8.0 made an application;
        // off until it is turned on; the people see the contracts they may read
        // the page of the sales outlook (Services\SalesApp): the sales pack made an application; off
        // until it is turned on; the people see what they may read of its tables
        // the page of the assets (Services\AssetApp): the asset pack made an application; off until
        // it is turned on; the people see what they may read of its tables
        // the page of the people (Services\HrApp): the HR pack made an application; off until it is
        // turned on; personal data: the people see what they may read of its tables
        // the page of the expenses (Services\ExpenseApp): the expenses of the request pack made an
        // application; off until it is turned on; an applicant sees their own claims
        // the page of general affairs (Services\GeneralApp): the general affairs pack made an
        // application; off until it is turned on; the staff see the bookings, not the filings
        $core[GeneralApp::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.general_app',
            'description' => 'exment::exment.feature.features.general_app_help',
            'endpoints' => ['general_board'],
            'manual' => 'general_app',
        ]);
        $core[ExpenseApp::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.expense_app',
            'description' => 'exment::exment.feature.features.expense_app_help',
            'endpoints' => ['expense_board'],
            'manual' => 'expense_app',
        ]);
        $core[HrApp::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.hr_app',
            'description' => 'exment::exment.feature.features.hr_app_help',
            'endpoints' => ['hr_board'],
            'manual' => 'hr_app',
        ]);
        $core[AssetApp::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.asset_app',
            'description' => 'exment::exment.feature.features.asset_app_help',
            'endpoints' => ['asset_board'],
            'manual' => 'asset_app',
        ]);
        $core[SalesApp::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.sales_app',
            'description' => 'exment::exment.feature.features.sales_app_help',
            'endpoints' => ['sales_board'],
            'manual' => 'sales_app',
        ]);
        $core[ContractApp::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.contract_app',
            'description' => 'exment::exment.feature.features.contract_app_help',
            'endpoints' => ['contracts'],
            'manual' => 'contract_app',
        ]);
        $core[MenuFavorites::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.menu_favorites',
            'description' => 'exment::exment.feature.features.menu_favorites_help',
            'endpoints' => ['menu_favorites'],
            'manual' => 'menu',
        ]);
        // the dark mode of the modern design (Services\DarkMode, ISS00357): off until it is turned on;
        // each user then chooses (follow the OS, light, dark)
        $core[DarkMode::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.dark_mode',
            'description' => 'exment::exment.feature.features.dark_mode_help',
            'manual' => 'dark_mode',
        ]);
        // the alerts of the logs (Services\LogManagement\LogAlerts, ISS00150): off until it is turned on
        $core[LogManagement\LogAlerts::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.log_alerts',
            'description' => 'exment::exment.feature.features.log_alerts_help',
            'endpoints' => ['log_alerts'],
            'menu' => 'log_alerts',
            'manual' => 'log_watch',
            'who' => false,
        ]);
        // the chain of the logs (Services\LogManagement\LogChain, ISS00150): off until it is turned on;
        // the key and the place of the copies are set on the server
        $core[LogManagement\LogChain::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.log_integrity',
            'description' => 'exment::exment.feature.features.log_integrity_help',
            'endpoints' => ['log_integrity'],
            'menu' => 'log_integrity',
            'manual' => 'log_watch',
            'who' => false,
        ]);
        // the access by country (Services\CountryFilter\CountryFilter, ISS00103): off until it is turned on;
        // the system administrators then choose the countries
        $core[CountryFilter\CountryFilter::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.country_filter',
            'description' => 'exment::exment.feature.features.country_filter_help',
            'endpoints' => ['country_filter'],
            'menu' => 'country_filter',
            'manual' => 'country_filter',
            'who' => false,
        ]);
        // one set of icons for the modern design (Services\IconSet, ISS00357): off until it is turned on
        // (Font Awesome as before); for the whole site
        $core[IconSet::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.icon_set',
            'description' => 'exment::exment.feature.features.icon_set_help',
            'manual' => 'icon_set',
            'who' => false,
        ]);
        // the log of the browsers (Services\LogManagement\BrowserLogs, ISS02904): off until it is
        // turned on; the role groups whose users' browsers send it
        $core[\Exceedone\Exment\Services\LogManagement\BrowserLogs::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.browser_log',
            'description' => 'exment::exment.feature.features.browser_log_help',
            'manual' => 'log_management',
        ]);
        // the log of the MCP calls (Services\LogManagement\McpLogs, ISS02915): off until it is turned
        // on; read by the system administrators and the role groups with "Audit"
        $core[\Exceedone\Exment\Services\LogManagement\McpLogs::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.mcp_log',
            'category' => static::CATEGORY_AI,
            'description' => 'exment::exment.feature.features.mcp_log_help',
            'manual' => 'log_management',
            'who' => false,
            // the log is kept on this site: it sends nothing to an AI, so no agreement to the AI
            // data policy (that is asked for MCP itself)
            'ai' => false,
        ]);
        // the data archive (ISS02970): old rows to files, deleted once the files are checked; off
        // until it is turned on; the system administrators (the role groups with "Audit" see it)
        $core[\Exceedone\Exment\Services\DataArchive\DataArchiver::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.data_archive',
            'description' => 'exment::exment.feature.features.data_archive_help',
            'endpoints' => ['data_archive'],
            'manual' => 'log_management',
            'who' => false,
        ]);
        // the upkeep of the database (ISS02989): its sizes, the statistics, compacting a table, on
        // the tuning page; off until it is turned on; the system administrators only
        $core[\Exceedone\Exment\Services\DbMaintenance\DbMaintenance::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.db_maintenance',
            'description' => 'exment::exment.feature.features.db_maintenance_help',
            'manual' => 'tuning',
            'who' => false,
        ]);
        // guests (ISS02980): people from outside who see only what is given to them by name; off
        // until it is turned on (a guest cannot sign in while it is off)
        $core[\Exceedone\Exment\Services\Guest\GuestPolicy::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.guest',
            'description' => 'exment::exment.feature.features.guest_help',
            'endpoints' => ['guests'],
            'menu' => 'guests',
            'manual' => 'guest',
            'who' => false,
        ]);
        // the accounts not used (Services\AccountInactivity, ISS00151): told, then stopped; off until it
        // is turned on (the system administrators only)
        $core[AccountInactivity::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.account_inactivity',
            'description' => 'exment::exment.feature.features.account_inactivity_help',
            'endpoints' => ['account_inactivity'],
            'menu' => 'account_inactivity',
            'manual' => 'account_inactivity',
            'who' => false,
        ]);
        // the thinning of the older versions of the attachments (ISS02982): off until it is turned on
        // (the system administrators only)
        $core[\Exceedone\Exment\Services\VersionThinning::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.version_thinning',
            'description' => 'exment::exment.feature.features.version_thinning_help',
            'endpoints' => ['version_thinning'],
            'menu' => 'version_thinning',
            'manual' => 'version_thinning',
            'who' => false,
        ]);
        // the storage usage (ISS03075): the breakdown of the storage, the largest tables and
        // folders, the temporary files left behind; off until it is turned on (the system
        // administrators only)
        $core[\Exceedone\Exment\Services\StorageUsage::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.storage_usage',
            'description' => 'exment::exment.feature.features.storage_usage_help',
            'endpoints' => ['storage_usage'],
            'menu' => 'storage_usage',
            'manual' => 'storage_usage',
            'who' => false,
        ]);
        // the periodic review of the permissions (Services\AccessReviews, ISS00151): off until it is
        // turned on; the system administrators start it, the reviewers chosen decide
        $core[AccessReviews::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.access_review',
            'description' => 'exment::exment.feature.features.access_review_help',
            'endpoints' => ['access_reviews'],
            'menu' => 'access_reviews',
            'manual' => 'access_review',
            'who' => false,
        ]);
        // mail with OAuth 2.0 (ISS02913): Microsoft 365, Google; off until a system administrator
        // turns it on and sets the application
        $core[static::MAIL_OAUTH] = static::definition([
            'label' => 'exment::exment.feature.features.mail_oauth',
            'category' => static::CATEGORY_INTEGRATION,
            'description' => 'exment::exment.feature.features.mail_oauth_help',
            'endpoints' => ['mail_oauth_setting'],
            'manual' => 'system_setting',
            'who' => false,
        ]);
        // sales (CRM, SFA, ISS00321): a feature that installs a set of tables (Services\FeaturePacks).
        // Off until it is turned on; turning it on adds the tables, views, dashboard, menu, notify
        // and role group of templates/sales_pack (what the site has already is kept). Who may use
        // them is the role group "Sales" (the permissions of the tables), not this page.
        $core[static::SALES] = static::definition([
            'label' => 'exment::exment.feature.features.sales',
            'description' => 'exment::exment.feature.features.sales_help',
            'manual' => 'feature_sales',
            'pack' => 'sales_pack',
            'who' => false,
        ]);
        // general affairs: a feature that installs a set of tables (Services\FeaturePacks), as sales.
        // Off until it is turned on; turning it on adds the tables, views, menu, notify and role
        // groups of templates/general_pack. Who may use them is the role groups "General affairs"
        // and "Staff" (the permissions of the tables), not this page.
        // the packs that were templates only (ISS03035): a row each, as sales. Off until it is turned
        // on; a site that read the template before sees in Feature management that its pack lacks
        // tables or columns of the version of now (FeaturePacks::outdated), and turning the row on
        // adds only what is missing (what the site changed is kept)
        foreach ([static::ASSET => 'asset_pack', static::HR => 'hr_pack', static::REQUEST => 'request_pack', static::CONTRACT => 'contract_pack'] as $packKey => $pack) {
            $core[$packKey] = static::definition([
                'label' => 'exment::exment.feature.features.' . $packKey,
                'description' => 'exment::exment.feature.features.' . $packKey . '_help',
                'manual' => 'pack_' . $packKey,
                'pack' => $pack,
                'who' => false,
            ]);
        }
        // the design document of the site (Services\SiteSpec, ISS02953): the system administrators
        // download what the site is made of (Markdown, Excel); off until it is turned on
        // the record templates (Services\RecordTemplates, ISS02898): a table names a view of its
        // templates, and the page to make a row lists them; off until it is turned on
        $core[RecordTemplates::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.record_templates',
            'description' => 'exment::exment.feature.features.record_templates_help',
            'manual' => 'record_templates',
        ]);
        $core[static::SITE_SPEC] = static::definition([
            'label' => 'exment::exment.feature.features.site_spec',
            'description' => 'exment::exment.feature.features.site_spec_help',
            'endpoints' => ['site_spec'],
            'manual' => 'site_spec',
            'who' => false,
            'action' => ['label' => 'exment::exment.site_spec.open', 'url' => admin_url('site_spec')],
        ]);
        $core[static::GENERAL_AFFAIRS] = static::definition([
            'label' => 'exment::exment.feature.features.general_affairs',
            'description' => 'exment::exment.feature.features.general_affairs_help',
            'manual' => 'pack_general',
            'pack' => 'general_pack',
            'who' => false,
        ]);
        // the invoices made every month from the schedules of the sales pack (ISS02990, S6): off
        // until it is turned on (the schedules can be written, nothing is made)
        $core[Sales\InvoiceSchedules::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.invoice_schedule',
            'description' => 'exment::exment.feature.features.invoice_schedule_help',
            'manual' => 'sales_documents_flow',
            'who' => false,
        ]);
        // the postal code to the address (Services\Lookup): the option of a text column, the data of
        // Japan Post kept on the server (or its API). Off until it is turned on
        $core[Lookup\Lookup::POSTAL_FEATURE] = static::definition([
            'label' => 'exment::exment.lookup.features.postal',
            'description' => 'exment::exment.lookup.features.postal_help',
            'api' => ['postal_lookup'],
            'manual' => 'lookup',
        ]);
        // the search of a company by its name or its corporate number (the Web-API of the National
        // Tax Agency): the name typed leaves the site, so it is off until it is turned on
        $core[Lookup\Lookup::CORPORATE_FEATURE] = static::definition([
            'label' => 'exment::exment.lookup.features.corporate',
            'description' => 'exment::exment.lookup.features.corporate_help',
            'api' => ['corporate_lookup'],
            'manual' => 'lookup',
        ]);
        // the check of an invoice registration number when the data is saved (the Web-API of the
        // National Tax Agency): off until it is turned on
        $core[Lookup\Lookup::INVOICE_FEATURE] = static::definition([
            'label' => 'exment::exment.lookup.features.invoice',
            'description' => 'exment::exment.lookup.features.invoice_help',
            'manual' => 'lookup',
            'who' => false,
        ]);
        // forms without templates (Document\DocumentLayouts): the layouts of the documents (quote,
        // invoice, delivery note, receipt) made to PDF with no template file. Off until it is turned
        // on: nothing saves a layout or an issuer while it is off
        $core[Document\DocumentLayouts::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.document_layout',
            'description' => 'exment::exment.feature.features.document_layout_help',
            // two rows under the system settings: the layouts and the issuer
            'menu' => ['document_layout', 'document_issuer'],
            'manual' => 'document_layout',
            'who' => false,
        ]);
        // sending the issued documents by mail, with a link to a page where they are received
        // (ISS02990, S5); off until it is turned on, and only with the layouts
        $core[Document\DocumentDeliveries::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.document_delivery',
            'description' => 'exment::exment.feature.features.document_delivery_help',
            'manual' => 'sales_documents_send',
            'who' => false,
        ]);
        // the advice is about the server (php.ini, .env): a SaaS keeps it from the tenants
        // with EXMENT_FEATURES_LOCKED=tuning (ISS00428)
        $core[static::TUNING] = static::definition([
            // keys, translated when shown (Features::label / description)
            'label' => 'exment::exment.feature.features.tuning',
            'description' => 'exment::exment.feature.features.tuning_help',
            'endpoints' => ['tuning'],
            'menu' => 'tuning',
            'manual' => 'tuning',
            // who is not asked here: Auth\Permission keeps the page to the system administrators
            'who' => false,
            // it was there before Feature management: on until it is turned off
            'default' => true,
        ]);
        // the performance advice (ISS03041): the usage of the pages counted, and what would make
        // the site faster with how much it is used. Off at first; it needs the tuning page
        $core[\Exceedone\Exment\Services\Tuning\UsageMeter::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.tuning_advice',
            'description' => 'exment::exment.feature.features.tuning_advice_help',
            'endpoints' => ['tuning/advice'],
            'manual' => 'tuning',
            'who' => false,
            'requires' => static::TUNING,
        ]);
        // the site design (ISS03011 stage 1): the left menu split into the settings (admin) and
        // the screens of every day (site). Off at first: the menu stays one as before
        $core[static::SITE_THEME] = static::definition([
            'label' => 'exment::exment.feature.features.site_theme',
            'description' => 'exment::exment.feature.features.site_theme_help',
            'endpoints' => ['appearance'],
            'menu' => 'appearance',
            'manual' => 'site_theme',
            // the whole site: not given to some of the users
            'who' => false,
        ]);
        // the three layers of the screens (ISS03105, Services\Site\RoutePrefixes). Off, and hidden
        // ("hidden": not on Feature management, not told as new) until a screen uses them. Their
        // URLs answer "not found" while they are off: the settings in their own place under the
        // app prefix ("<app>/manage" when EXMENT_MANAGE_ROUTE_PREFIX is not set), the bar from webapi.
        // The public pages are outside the app prefix: their routes ask it themselves
        // ("admin.feature:public_site", Site\PublicFormPaths)
        $core[static::ADMIN_AREA] = static::definition([
            'label' => 'exment::exment.feature.features.admin_area',
            'description' => 'exment::exment.feature.features.admin_area_help',
            'endpoints' => [Site\RoutePrefixes::MANAGE_SEGMENT],
            'who' => false,
            'hidden' => true,
        ]);
        $core[static::ADMIN_BAR] = static::definition([
            'label' => 'exment::exment.feature.features.admin_bar',
            'description' => 'exment::exment.feature.features.admin_bar_help',
            'endpoints' => ['admin_bar'],
            'api' => ['admin_bar'],
            'who' => false,
            'hidden' => true,
        ]);
        // the public site: on Feature management since the public forms use it (they open under
        // the public prefix too, "<public>/forms/{key}"; the old "/publicform/{key}" stays). Off
        $core[static::PUBLIC_SITE] = static::definition([
            'label' => 'exment::exment.feature.features.public_site',
            'description' => 'exment::exment.feature.features.public_site_help',
            'manual' => 'publicform',
            'who' => false,
        ]);
        // maintenance mode (Services\MaintenanceMode): the system administrators only
        $core[MaintenanceMode::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.maintenance_mode',
            'description' => 'exment::exment.feature.features.maintenance_mode_help',
            'manual' => 'maintenance',
            'endpoints' => ['maintenance'],
            'menu' => 'maintenance',
            'who' => false,
        ]);
        // the scheduled jobs (ScheduledJobs\ScheduledJobs, ISS02832): the system administrators only.
        // Off until it is turned on: the runs are kept only while it is used
        $core[ScheduledJobs\ScheduledJobs::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.scheduled_jobs',
            'description' => 'exment::exment.feature.features.scheduled_jobs_help',
            'endpoints' => ['scheduled_jobs'],
            'menu' => 'scheduled_jobs',
            'manual' => 'scheduled_jobs',
            'who' => false,
        ]);
        // failed mails and queue (MailQueue\FailedMails): the system administrators only. Off until
        // it is turned on: the failed mails are kept to be sent again only while it is used
        $core[MailQueue\FailedMails::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.mail_queue',
            'description' => 'exment::exment.feature.features.mail_queue_help',
            'manual' => 'mail_queue',
            'endpoints' => ['mail_queue'],
            'menu' => 'mail_queue',
            'who' => false,
        ]);
        // the automations (Automation\Automations, ISS00165): the system administrators only. Off
        // until it is turned on; a flow made runs only once it is turned on too
        $core[Automation\Automations::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.automations',
            'description' => 'exment::exment.feature.features.automations_help',
            'endpoints' => ['automations'],
            'menu' => 'automations',
            'who' => false,
        ]);
        // the insights from the logs (Insights\Insights, ISS02964): the system administrators and
        // Audit (Auth\Permission). Off until it is turned on: the nightly count runs only while it is used
        $core[Insights\Insights::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.insights',
            'description' => 'exment::exment.feature.features.insights_help',
            'manual' => 'insights',
            'endpoints' => ['insights'],
            'menu' => 'insights',
            'who' => false,
        ]);
        // "My insights" (Insights\MyInsights, ISS02964): each user sees only their own numbers. Off until it is
        // turned on; the role groups may be chosen
        $core[Insights\Insights::MY_FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.my_insights',
            'description' => 'exment::exment.feature.features.my_insights_help',
            'manual' => 'insights',
            'endpoints' => ['auth/insights'],
        ]);
        // temporary raises of the API rate limit (ApiRateRaises, ISS00442): the system
        // administrators only. Off until it is turned on
        $core[ApiRateRaises::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.api_rate_raise',
            'category' => static::CATEGORY_INTEGRATION,
            'description' => 'exment::exment.feature.features.api_rate_raise_help',
            'endpoints' => ['api_rate_raises'],
            'manual' => 'api_rate_raise',
            'who' => false,
        ]);
        // the encrypted columns (Encryption\EncryptedColumns, ISS00148): the option of a column.
        // Off until it is turned on; a column already encrypted stays so when it is turned off
        $core[Encryption\EncryptedColumns::FEATURE] = static::definition([
            'label' => 'exment::exment.feature.features.encrypted_columns',
            'description' => 'exment::exment.feature.features.encrypted_columns_help',
            'manual' => 'column',
            'who' => false,
        ]);
        // the typed (physical) columns of the hybrid storage (ISS00064): the conversion of a table and the
        // creation of a table with typed columns. Listed only when the server allows it
        // (EXMENT_STORAGE_CONVERSION_ENABLED); off until it is turned on. No endpoints: the conversion page
        // stays open for the steps back to JSON (Storage\ConversionSwitch). Its menu (storage_conversion, in
        // "Admin Setting") shows while it is on, so Feature management shows it as the menu of the feature
        if (Storage\ConversionSwitch::serverEnabled()) {
            $core[Storage\ConversionSwitch::FEATURE] = static::definition([
                'label' => 'exment::exment.feature.features.storage_conversion',
                'description' => 'exment::exment.feature.features.storage_conversion_help',
                'menu' => 'storage_conversion',
                'who' => false,
            ]);
        }
        return $core;
    }

    /**
     * A feature of a plugin (call it when the plugin is made, as in its
     * constructor). The key starts with the uri of the plugin (the "uri" of
     * its config.json, as "exment_groupware"): "exment_groupware.mail".
     *
     * It is off until an administrator turns it on, but a feature that the
     * plugin had before (existing) stays on in the sites that had the plugin
     * before they got Feature management.
     *
     * @param array<string, mixed> $definition
     *   - label, description
     *   - endpoints: the pages, after the prefix of the admin pages ("plugins/exment_groupware/mail")
     *   - api: the same, of the API (after "api/")
     *   - menu: a system menu name (rare for a plugin)
     *   - existing: the plugin had it before (default false)
     *   - (not "default": a feature of a plugin starts off, or as it was with "existing")
     *   - who: whether "who may use it" is asked here (default true; false: all who may use the plugin)
     *   - requires: the key of another feature it needs (off when that one is)
     *   - plugin: the uri or the name of the plugin (default: the key before the first ".")
     *   - manual: its manual, a page of the Exment manual ("file_server", "file_server?id=share")
     *     or a full https:// URL (the plugin's own). The help button of its pages and the
     *     row of Feature management open it.
     *   - action: a button in its row of Feature management, ['label' => ..., 'url' => ...]: what
     *     the feature needs done before it can work (as "install the editor"). The URL is an
     *     http(s) URL or a path of the site; anything else drops the button. A plugin registers
     *     on every request, so it gives the button only while there is something to do.
     *   - plugin => false: a feature of the site itself (the SaaS, CoreExtensions), not of a plugin.
     *   - category: the tab of Feature management of such a feature (CATEGORY_CORE,
     *     CATEGORY_INTEGRATION, CATEGORY_AI). A feature of a plugin is always under its plugin.
     */
    public static function register(string $key, array $definition): void
    {
        $key = trim($key);
        if ($key === '' || str_starts_with($key, '_') || array_key_exists($key, static::core()) || str_starts_with($key, static::PLUGIN_PREFIX)) {
            return;
        }
        // 'plugin' => false: a feature of the site itself (the SaaS, CoreExtensions), not of a plugin:
        // it is listed in the tab of its category (e.g. "ai"); else the plugin of the key's first part
        $definition['plugin'] = array_key_exists('plugin', $definition) && $definition['plugin'] === false
            ? null : (array_get($definition, 'plugin') ?? strtok($key, '.'));
        // on from the start is for Exment's own pages only: a new feature of a plugin starts off.
        // A pack is a template of Exment (FeaturePacks): not for a plugin either
        unset($definition['default'], $definition['pack']);
        static::$registered[$key] = static::definition($definition);
        static::$definitions = null;
    }

    /**
     * The page of the AI data policy, in the language of the user (Japanese, else English). An
     * operator may give others (config exment.ai_data_policy_urls: locale => URL).
     */
    public const AI_DATA_POLICY_URLS = [
        'ja' => 'https://exment.net/ai-data-policy/',
        'en' => 'https://exment.net/en/ai-data-policy/',
    ];

    public static function aiPolicyUrl(?string $locale = null): string
    {
        $urls = (array)config('exment.ai_data_policy_urls', static::AI_DATA_POLICY_URLS);
        $locale = $locale ?? strval(app()->getLocale());
        return strval($urls[$locale] ?? $urls['en'] ?? 'https://exment.net/en/ai-data-policy/');
    }

    /**
     * Whether a feature sends data to an AI (its definition says "ai"; when it says nothing, a
     * feature of the category "ai"): the first time it is turned on, the person reads the AI data
     * policy and agrees (ISS00136). Feature management shows the agreement on the same features.
     */
    public static function isAi(string $key): bool
    {
        $ai = static::definitions()[$key]['ai'] ?? null;
        return is_bool($ai) ? $ai : static::category($key) === static::CATEGORY_AI;
    }

    /**
     * Who agreed to the AI data policy for a feature, and when (null: not yet).
     *
     * @return array{user_id: mixed, at: string, url: string}|null
     *
     * @phpstan-impure
     */
    public static function aiConsent(string $key): ?array
    {
        $consents = static::aiConsents();
        $consent = $consents[$key] ?? null;
        if (!is_array($consent)) {
            return null;
        }
        return ['user_id' => $consent['user_id'] ?? null, 'at' => strval($consent['at'] ?? ''), 'url' => strval($consent['url'] ?? '')];
    }

    /**
     * The agreements kept, as arrays (the setting is read back as objects).
     *
     * @return array<string, mixed>
     */
    protected static function aiConsents(): array
    {
        $consents = json_decode(strval(json_encode(\Exceedone\Exment\Model\System::ai_policy_consents())), true);
        return is_array($consents) ? $consents : [];
    }

    /**
     * Keep who agreed to the AI data policy for a feature, and when.
     */
    public static function keepAiConsent(string $key, mixed $userId): void
    {
        $consents = static::aiConsents();
        $consents[$key] = ['user_id' => $userId, 'at' => date('Y-m-d H:i:s'), 'url' => static::aiPolicyUrl()];
        \Exceedone\Exment\Model\System::ai_policy_consents($consents);
    }

    /**
     * The categories of the features: the tabs of Feature management, in their order.
     * - core: the features of Exment itself
     * - integration: the ways to and from other services (notices, webhooks, sync, API, mail)
     * - ai: the features that give data to an AI or take it from one (MCP; the AI of the SaaS)
     * - plugin: the plugins and their features
     */
    public const CATEGORY_CORE = 'core';
    public const CATEGORY_INTEGRATION = 'integration';
    public const CATEGORY_AI = 'ai';
    public const CATEGORY_PLUGIN = 'plugin';
    public const CATEGORIES = [self::CATEGORY_CORE, self::CATEGORY_INTEGRATION, self::CATEGORY_AI, self::CATEGORY_PLUGIN];

    /**
     * The groups in a tab of Feature management, in their order: headings over the rows of a long
     * tab (the tab of Exment's own features has more than fifty). Only for the page: what a feature
     * does and where its settings are do not change. "other": a feature that names none (as one of
     * the site registered by a plugin); a tab where no feature has a group has no headings.
     */
    public const GROUP_APPS = 'apps';
    public const GROUP_PACKS = 'packs';
    public const GROUP_DATA = 'data';
    public const GROUP_SCREENS = 'screens';
    public const GROUP_SECURITY = 'security';
    public const GROUP_OPERATION = 'operation';
    public const GROUP_NOTIFY = 'notify';
    public const GROUP_API = 'api';
    public const GROUP_MCP = 'mcp';
    public const GROUP_BYO_AI = 'byo_ai';
    public const GROUP_OTHER = 'other';
    public const GROUPS = [
        self::GROUP_APPS, self::GROUP_PACKS, self::GROUP_DATA, self::GROUP_SCREENS, self::GROUP_SECURITY,
        self::GROUP_OPERATION, self::GROUP_NOTIFY, self::GROUP_API,
        // the tab of the AI: whose AI it is
        self::GROUP_MCP, self::GROUP_BYO_AI,
        self::GROUP_OTHER,
    ];

    /**
     * The group of each feature of Exment (a definition may name its own: "group").
     *
     * @var array<string, string>
     */
    protected const GROUP_OF = [
        // the applications of every day
        'general_app' => self::GROUP_APPS, 'expense_app' => self::GROUP_APPS, 'hr_app' => self::GROUP_APPS,
        'asset_app' => self::GROUP_APPS, 'sales_app' => self::GROUP_APPS, 'contract_app' => self::GROUP_APPS,
        'safety_check' => self::GROUP_APPS,
        // the packs (tables, menus... installed) and the documents
        'sales' => self::GROUP_PACKS, 'asset' => self::GROUP_PACKS, 'hr' => self::GROUP_PACKS, 'request' => self::GROUP_PACKS,
        'contract' => self::GROUP_PACKS, 'general_affairs' => self::GROUP_PACKS, 'record_templates' => self::GROUP_PACKS,
        'invoice_schedule' => self::GROUP_PACKS, 'document_layout' => self::GROUP_PACKS, 'document_delivery' => self::GROUP_PACKS,
        // the data and the files
        'file_server' => self::GROUP_DATA, 'file_server_dav' => self::GROUP_DATA, 'trash' => self::GROUP_DATA,
        'data_maintenance' => self::GROUP_DATA, 'data_archive' => self::GROUP_DATA, 'version_thinning' => self::GROUP_DATA,
        'storage_usage' => self::GROUP_DATA, 'encrypted_columns' => self::GROUP_DATA, 'storage_conversion' => self::GROUP_DATA,
        'postal_lookup' => self::GROUP_DATA, 'corporate_lookup' => self::GROUP_DATA, 'invoice_check' => self::GROUP_DATA,
        'template_plugins' => self::GROUP_DATA, 'plugin_column_types' => self::GROUP_DATA,
        // the screens
        'studio' => self::GROUP_SCREENS, 'mobile_layout' => self::GROUP_SCREENS, 'menu_favorites' => self::GROUP_SCREENS,
        'dark_mode' => self::GROUP_SCREENS, 'icon_set' => self::GROUP_SCREENS, 'site_theme' => self::GROUP_SCREENS,
        'public_site' => self::GROUP_SCREENS,
        // the security and the logs
        'guest' => self::GROUP_SECURITY, 'account_inactivity' => self::GROUP_SECURITY, 'access_review' => self::GROUP_SECURITY,
        'country_filter' => self::GROUP_SECURITY, 'log_alerts' => self::GROUP_SECURITY, 'log_integrity' => self::GROUP_SECURITY,
        'browser_log' => self::GROUP_SECURITY, 'insights' => self::GROUP_SECURITY, 'my_insights' => self::GROUP_SECURITY,
        // the running of the site
        'tuning' => self::GROUP_OPERATION, 'tuning_advice' => self::GROUP_OPERATION, 'db_maintenance' => self::GROUP_OPERATION,
        'maintenance_mode' => self::GROUP_OPERATION, 'scheduled_jobs' => self::GROUP_OPERATION, 'mail_queue' => self::GROUP_OPERATION,
        'automations' => self::GROUP_OPERATION, 'site_spec' => self::GROUP_OPERATION,
        // the tab of the integrations
        'teams_notify' => self::GROUP_NOTIFY, 'webhook_notify' => self::GROUP_NOTIFY, 'lineworks_notify' => self::GROUP_NOTIFY,
        'chatwork_notify' => self::GROUP_NOTIFY,
        'api_keys' => self::GROUP_API, 'api_members' => self::GROUP_API, 'api_rate_raise' => self::GROUP_API,
        'data_sync' => self::GROUP_API, 'mail_oauth' => self::GROUP_API,
        // the tab of the AI
        self::MCP => self::GROUP_MCP, self::MCP_WRITE => self::GROUP_MCP,
        self::MCP_BUILD => self::GROUP_MCP, 'mcp_log' => self::GROUP_MCP,
        self::AI_AGENT => self::GROUP_BYO_AI, self::BYO_AI_OCR => self::GROUP_BYO_AI, self::BYO_AI_CHAT => self::GROUP_BYO_AI,
    ];

    /**
     * The group of a feature in its tab (GROUPS): the one its definition names, else the one of
     * GROUP_OF, else "other". A feature of a plugin is under its plugin: null.
     */
    public static function group(string $key): ?string
    {
        $definition = static::definitions()[$key] ?? null;
        if (!is_array($definition) || ($definition['category'] ?? null) === static::CATEGORY_PLUGIN) {
            return null;
        }
        $group = $definition['group'] ?? null;
        if (is_string($group) && in_array($group, static::GROUPS, true)) {
            return $group;
        }
        return static::GROUP_OF[$key] ?? static::GROUP_OTHER;
    }

    /**
     * Whether the site has the AI (config exment.ai_enable, EXMENT_AI_ENABLE; on by default).
     * Off, the features of the category "ai" (MCP, the log of MCP, the AI of the SaaS) are kept
     * off as locked (locked()) and are not on Feature management, nor is their tab; what was set
     * is kept.
     */
    public static function aiEnabled(): bool
    {
        return boolval(config('exment.ai_enable', true));
    }

    /**
     * The category of a definition: the one it names (one of CATEGORIES), else "core"; a feature
     * of a plugin is always "plugin" (it is listed under its plugin).
     */
    public static function categoryOf(mixed $category, mixed $plugin = null): string
    {
        if (!is_null($plugin) && $plugin !== '') {
            return static::CATEGORY_PLUGIN;
        }
        return is_string($category) && in_array($category, static::CATEGORIES, true) && $category !== static::CATEGORY_PLUGIN
            ? $category : static::CATEGORY_CORE;
    }

    /**
     * The category of a feature ("core" for one that is not defined).
     */
    public static function category(string $key): string
    {
        return strval(static::definitions()[$key]['category'] ?? static::CATEGORY_CORE);
    }

    /**
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    protected static function definition(array $definition): array
    {
        $paths = function ($list) {
            return array_values(array_filter(array_map(function ($endpoint) {
                return trim(strval($endpoint), '/');
            }, (array)$list)));
        };
        $requires = array_get($definition, 'requires');
        return [
            'label' => strval(array_get($definition, 'label', '')),
            'description' => strval(array_get($definition, 'description', '')),
            'endpoints' => $paths(array_get($definition, 'endpoints', [])),
            'api' => $paths(array_get($definition, 'api', [])),
            'menu' => array_get($definition, 'menu'),
            'plugin' => array_get($definition, 'plugin'),
            'existing' => boolval(array_get($definition, 'existing', false)),
            'default' => boolval(array_get($definition, 'default', false)),
            // not shown yet (no screen uses it): not on Feature management, not told as new
            'hidden' => boolval(array_get($definition, 'hidden', false)),
            'who' => boolval(array_get($definition, 'who', true)),
            'requires' => is_string($requires) && $requires !== '' ? $requires : null,
            'manual' => static::manualOf(array_get($definition, 'manual')),
            'action' => static::actionOf(array_get($definition, 'action')),
            // a template of Exment (templates/<pack>) installed when the feature is turned on (FeaturePacks)
            'pack' => static::packOf(array_get($definition, 'pack')),
            // the feature sends data to an AI: the AI data policy is agreed to the first time (ISS00136)
            // null: not said, the category "ai" decides (isAi())
            'ai' => is_null(array_get($definition, 'ai')) ? null : boolval(array_get($definition, 'ai')),
            // the tab of Feature management (a feature of a plugin is with its plugin)
            'category' => static::categoryOf(array_get($definition, 'category'), array_get($definition, 'plugin')),
            // the group in its tab (GROUPS); null: the one of GROUP_OF, else "other" (group())
            'group' => in_array(array_get($definition, 'group'), static::GROUPS, true) ? array_get($definition, 'group') : null,
        ];
    }

    /**
     * The pack of a definition as it may be kept: the name of one folder of templates/
     * (small letters, numbers and "_"). Null otherwise.
     */
    protected static function packOf(mixed $pack): ?string
    {
        return is_string($pack) && preg_match('/\A[a-z0-9_]+\z/', $pack) === 1 ? $pack : null;
    }

    /**
     * The pack (a folder of templates/) a feature installs when it is turned on (null: none).
     */
    public static function pack(string $key): ?string
    {
        $pack = static::attribute($key, 'pack');
        return is_string($pack) ? $pack : null;
    }

    /**
     * An action of a definition as it may be kept: a label and an http(s) URL or a path of
     * the site (no "javascript:", no quotes). Null otherwise.
     *
     * @return array{label: string, url: string}|null
     */
    protected static function actionOf(mixed $action): ?array
    {
        if (!is_array($action)) {
            return null;
        }
        $label = trim(strval($action['label'] ?? ''));
        $url = trim(strval($action['url'] ?? ''));
        if ($label === '' || $url === '' || mb_strlen($label) > 100) {
            return null;
        }
        if (preg_match('#\Ahttps?://[^\s"\'<>]+\z#i', $url) !== 1 && preg_match('#\A/(?!/)[^\s"\'<>]*\z#', $url) !== 1) {
            return null;
        }
        return ['label' => $label, 'url' => $url];
    }

    /**
     * The button of a feature in Feature management, its label translated (null: none).
     *
     * @return array{label: string, url: string}|null
     */
    public static function action(string $key): ?array
    {
        $action = static::attribute($key, 'action');
        if (!is_array($action)) {
            return null;
        }
        return ['label' => static::translated(strval($action['label'])), 'url' => strval($action['url'])];
    }

    /**
     * A manual of a definition as it may be kept: a page of the Exment manual (letters,
     * numbers, "_", "-", "/", a query and an anchor), or an http(s) URL. Anything else
     * (as "javascript:") is dropped.
     */
    protected static function manualOf(mixed $manual): ?string
    {
        if (!is_string($manual)) {
            return null;
        }
        $manual = trim($manual);
        if (preg_match('#\Ahttps?://[^\s"\'<>]+\z#i', $manual) === 1) {
            return $manual;
        }
        if (preg_match('#\A[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-]+)*(\?[A-Za-z0-9_\-=&%]*)?(\#[A-Za-z0-9_\-%]*)?\z#', $manual) === 1) {
            return $manual;
        }
        return null;
    }

    /**
     * The URL of the manual of a feature (null: it has none).
     */
    public static function manualUrl(string $key): ?string
    {
        $manual = static::attribute($key, 'manual');
        if (!is_string($manual) || $manual === '') {
            return null;
        }
        return preg_match('#\Ahttps?://#i', $manual) === 1 ? $manual : getManualUrl($manual);
    }

    /**
     * The entries of the help button (as Define::HELP_URLS) for the pages of the features
     * that have a manual. They come before Define::HELP_URLS: the first that matches is used.
     *
     * @return array<int, array{uri: string, help_uri: string}>
     */
    public static function helpUrls(): array
    {
        $urls = [];
        foreach (static::definitions() as $definition) {
            $manual = $definition['manual'] ?? null;
            if (!is_string($manual) || $manual === '') {
                continue;
            }
            foreach ($definition['endpoints'] as $endpoint) {
                $urls[] = ['uri' => $endpoint, 'help_uri' => $manual];
            }
        }
        return $urls;
    }

    /**
     * All the features (Exment's and the plugins').
     *
     * @return array<string, array<string, mixed>>
     */
    public static function definitions(): array
    {
        static::bootPlugins();
        return static::$definitions ??= static::core() + static::$registered;
    }

    /**
     * The plugins register their features when their classes are made: when
     * the routes are made (PluginServiceProvider::map). With the routes cached
     * (php artisan route:cache) they are not made there, so what they register
     * is kept in the cache, for the plugins as they are: the classes are made
     * once, not on each request.
     *
     * A feature not known is not stopped, so what is kept must be all: it is
     * kept only when the class of every active page plugin was made, it is
     * forgotten when a plugin is installed, changed or removed
     * (forgetPluginsCache), and it is kept for an hour at most. When the cache
     * cannot be read or written, the classes are made (as without the cache).
     */
    protected static function bootPlugins(): void
    {
        if (static::$pluginsBooted) {
            return;
        }
        static::$pluginsBooted = true;
        try {
            if (!static::routesAreCached() || !canConnection() || !hasTable(\Exceedone\Exment\Enums\SystemTableName::PLUGIN)) {
                return;
            }
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the features of the plugins: ' . $e->getMessage());
            return;
        }

        $cacheKey = null;
        try {
            $cacheKey = static::pluginsCacheKey();
            $kept = \Cache::get($cacheKey);
            if (is_array($kept) && !PlainCache::hasObject($kept)) {
                static::$registered += $kept;
                static::$definitions = null;
                return;
            }
        } catch (\Throwable $e) {
            // the cache cannot be read: made as without the cache
            \Log::warning('[Exment] the cache of the features of the plugins: ' . $e->getMessage());
            $cacheKey = null;
        }

        try {
            $built = Plugin::getPluginPages()->count();
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the features of the plugins: ' . $e->getMessage());
            return;
        }
        static::$definitions = null;
        if ($cacheKey === null || $built < static::activePagePluginCount()) {
            // a class could not be made (its files not there yet, an error): not kept
            return;
        }
        try {
            // all that is registered (also what was registered before in this
            // request, as by the scripts of the plugins in admin.bootstrap)
            if (!PlainCache::hasObject(static::$registered)) {
                PlainCache::put($cacheKey, static::$registered, static::PLUGINS_CACHE_SECONDS);
            }
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the cache of the features of the plugins: ' . $e->getMessage());
        }
    }

    /**
     * The active plugins that have pages (their classes register the features).
     */
    protected static function activePagePluginCount(): int
    {
        return Plugin::query()->where('active_flg', true)->get()->filter(function ($plugin) {
            return $plugin->matchPluginType(\Exceedone\Exment\Enums\PluginType::PLUGIN_TYPE_PLUGIN_PAGE());
        })->count();
    }

    /**
     * Forget what the plugins registered (a plugin was installed, changed,
     * turned on or off, or removed): the next request makes the classes again.
     */
    public static function forgetPluginsCache(): void
    {
        try {
            \Cache::forever(static::pluginsGenerationKey(), uniqid('', true));
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the cache of the features of the plugins: ' . $e->getMessage());
        }
        static::$pluginsBooted = false;
        static::$definitions = null;
        static::$coreMemo = null;
    }

    /**
     * Whether the routes are cached (php artisan route:cache); a test may say.
     */
    protected static function routesAreCached(): bool
    {
        return static::$routesCachedForTests ?? app()->routesAreCached();
    }

    /**
     * For the tests: as if the routes were cached (true), or not (false),
     * or as they are (null).
     */
    public static function routesCachedForTests(?bool $cached): void
    {
        static::$routesCachedForTests = $cached;
    }

    /**
     * The key of the cache of what the plugins registered: it changes when a
     * plugin is added, removed, turned on or off, or changed, and when the
     * cache is forgotten (forgetPluginsCache). The database and the URL of the
     * site are in it, so sites that share a cache store (a SaaS) do not share
     * the key.
     */
    public static function pluginsCacheKey(): string
    {
        $sign = Plugin::query()->orderBy('id')->get()->map(function ($plugin) {
            $row = $plugin->getAttributes();
            return [$row['id'] ?? null, $row['plugin_name'] ?? null, $row['plugin_types'] ?? $row['plugin_type'] ?? null,
                $row['version'] ?? null, $row['active_flg'] ?? null, strval($row['updated_at'] ?? '')];
        })->toJson();
        $generation = strval(\Cache::get(static::pluginsGenerationKey(), ''));
        return static::PLUGINS_CACHE_KEY . md5(static::siteSign() . "\n" . $generation . "\n" . $sign);
    }

    /** The site (its database and URL), for the keys of a cache store shared by sites. */
    protected static function siteSign(): string
    {
        $connection = strval(config('database.default'));
        return implode('|', [$connection, strval(config('database.connections.' . $connection . '.database')), strval(config('app.url'))]);
    }

    protected static function pluginsGenerationKey(): string
    {
        return static::PLUGINS_CACHE_KEY . 'generation_' . md5(static::siteSign());
    }

    /**
     * An attribute of the definition of a feature (the keys have dots: no array_get).
     */
    protected static function attribute(string $key, string $name, mixed $default = null): mixed
    {
        $definition = static::definitions()[$key] ?? null;
        return is_array($definition) && array_key_exists($name, $definition) ? $definition[$name] : $default;
    }

    public static function exists(string $key): bool
    {
        return array_key_exists($key, static::definitions());
    }

    /**
     * The name of a feature, in the language of the page. A plugin may give a
     * key of its translations ("exment_x::feature.desk"): the plugin registers
     * before its translations and the language of the user are known, so the
     * key is translated here, when the page shows it.
     */
    public static function label(string $key): string
    {
        return static::translated(strval(static::attribute($key, 'label', ''))) ?: $key;
    }

    public static function description(string $key): string
    {
        return static::translated(strval(static::attribute($key, 'description', '')));
    }

    protected static function translated(string $text): string
    {
        if (str_contains($text, '::') && preg_match('/\A[\w.\-]+::[\w.\-]+\z/', $text) === 1 && \Lang::has($text)) {
            return strval(trans($text));
        }
        return $text;
    }

    /**
     * The plugin of a feature of a plugin (null: a feature of Exment, or the plugin is not there).
     */
    public static function pluginOf(string $key): ?Plugin
    {
        $name = static::attribute($key, 'plugin');
        if (!is_string($name) || $name === '') {
            return null;
        }
        static::$plugins ??= Plugin::query()->get()->all();
        foreach (static::$plugins as $plugin) {
            if ($plugin->plugin_name === $name || $plugin->getOption('uri') === $name || pascalize(strval($plugin->plugin_name)) === pascalize($name)) {
                return $plugin;
            }
        }
        return null;
    }

    // ---------------------------------------------------------------- the setting

    /**
     * @return array<string, mixed>
     */
    public static function settings(): array
    {
        $raw = System::features();
        // asked several times for each row of the menu: decoded once while the stored value is the same (ISS00413)
        if (static::$settingsMemo !== null && static::$settingsMemo[0] === $raw) {
            return static::$settingsMemo[1];
        }
        // json_decode_ex may give objects
        $value = json_decode(strval(json_encode($raw ?? [])), true);
        $value = is_array($value) ? $value : [];
        static::$settingsMemo = [$raw, $value];
        return $value;
    }

    /**
     * Whether an administrator has not decided on the feature yet (it shows as new).
     */
    public static function isNew(string $key): bool
    {
        return !array_key_exists($key, static::settings());
    }

    /**
     * The setting of a feature (a feature not set is off, but for the
     * features plugins had before the site got this page).
     *
     * @return array{enabled: bool, role_groups: int[]|null, menu: bool}
     */
    public static function setting(string $key): array
    {
        $settings = static::settings();
        if (!array_key_exists($key, $settings) || !is_array($settings[$key])) {
            return ['enabled' => static::enabledByDefault($key, $settings), 'role_groups' => null, 'menu' => true];
        }
        $row = $settings[$key];
        $groups = array_get($row, 'role_groups');
        return [
            'enabled' => boolval(array_get($row, 'enabled', false)),
            // null: all users; []: the system administrators only
            'role_groups' => is_array($groups) ? array_values(array_unique(array_map('intval', $groups))) : null,
            'menu' => boolval(array_get($row, 'menu', true)),
        ];
    }

    /**
     * A feature not set yet: on only when a plugin had it before (existing)
     * and the plugin was there before the site got Feature management
     * ("_since", written by the migration on every site, new ones too: on a
     * new site every plugin comes after it). Without "_since" (the setting
     * written by hand, or restored from an old backup) the site is taken as
     * one that had its plugins before: their features stay on, so that
     * nothing a site used stops by itself.
     *
     * @param array<string, mixed> $settings
     */
    protected static function enabledByDefault(string $key, array $settings): bool
    {
        $definition = static::definitions()[$key] ?? null;
        if (is_array($definition) && $definition['default']) {
            // a feature that is on until it is turned off (as Tuning)
            return true;
        }
        if (!is_array($definition) || !$definition['existing']) {
            return false;
        }
        $since = array_get($settings, static::SINCE);
        if (!is_string($since) || $since === '') {
            // not known: the safe side (what the plugin had stays on)
            return true;
        }
        $plugin = static::pluginOf($key);
        if (!isset($plugin) || !isset($plugin->created_at)) {
            return true;
        }
        try {
            return static::dateOf($plugin->created_at)->lt(\Carbon\Carbon::parse($since));
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * A date of the database as a Carbon. A date object is taken as it is, never through its
     * text: the text of a Carbon follows the date-time format of the system setting
     * (Initialize: Carbon::setToStringFormat), and a format as "Y年m月d日 H時i分s秒" cannot be read
     * back (#3146). A text is read.
     *
     * @param mixed $value
     */
    public static function dateOf($value): \Carbon\Carbon
    {
        return $value instanceof \DateTimeInterface ? \Carbon\Carbon::instance($value) : \Carbon\Carbon::parse(strval($value));
    }

    /**
     * Save the settings (of the features given; the others are kept).
     *
     * @param array<string, array<string, mixed>> $values role_groups: null (all users) or a list (none: the system administrators only)
     */
    public static function save(array $values): void
    {
        $settings = static::settings();
        foreach ($values as $key => $row) {
            $key = strval($key);
            if ($key === '' || str_starts_with($key, '_')) {
                continue;
            }
            if (str_starts_with($key, static::PLUGIN_PREFIX)) {
                $settings[$key] = ['menu' => boolval(array_get($row, 'menu', true))];
                continue;
            }
            $groups = array_get($row, 'role_groups');
            $settings[$key] = [
                'enabled' => boolval(array_get($row, 'enabled', false)),
                'role_groups' => is_array($groups) ? array_values(array_unique(array_filter(array_map('intval', $groups)))) : null,
                'menu' => boolval(array_get($row, 'menu', true)),
            ];
        }
        System::features($settings);
        static::$userRoleGroups = [];

        // maintenance mode turned off: a maintenance of the site ends now (and does not come back)
        $maintenance = $values[MaintenanceMode::FEATURE] ?? null;
        if (is_array($maintenance) && !boolval(array_get($maintenance, 'enabled', false))) {
            MaintenanceMode::featureTurnedOff(\Exment::user());
        }
    }

    // ---------------------------------------------------------------- the checks

    /**
     * The features the server keeps off (EXMENT_FEATURES_LOCKED).
     *
     * @return string[]
     */
    public static function lockedKeys(): array
    {
        $value = config('exment.features_locked', '');
        $list = is_array($value) ? $value : explode(',', strval($value));
        return array_values(array_filter(array_map('trim', array_map('strval', $list))));
    }

    public static function locked(string $key): bool
    {
        if (in_array($key, static::lockedKeys(), true)) {
            return true;
        }
        // a feature of the AI, on a site without the AI (aiEnabled)
        return !static::aiEnabled() && static::exists($key) && static::category($key) === static::CATEGORY_AI;
    }

    /**
     * Whether the feature is used on the site (and the server allows it, and
     * the feature it needs is used).
     */
    public static function enabled(string $key, int $depth = 0): bool
    {
        if ($depth > 5 || !static::exists($key) || static::locked($key)) {
            return false;
        }
        if (!static::setting($key)['enabled']) {
            return false;
        }
        $requires = static::attribute($key, 'requires');
        return !isset($requires) || static::enabled($requires, $depth + 1);
    }

    /**
     * Whether the user (the login user by default) may use the feature: it is
     * used, and the user is a system administrator, or it is for all users,
     * or the user is in one of its role groups.
     *
     * @param mixed $user a login user (null: the login user)
     */
    public static function allowed(string $key, $user = null, int $depth = 0): bool
    {
        if (!static::enabled($key)) {
            return false;
        }
        $requires = static::attribute($key, 'requires');
        if (isset($requires) && ($depth > 5 || !static::allowed($requires, $user, $depth + 1))) {
            return false;
        }
        $groups = static::setting($key)['role_groups'];
        if ($groups === null || !static::attribute($key, 'who', true)) {
            return true;
        }
        $user = $user ?? \Exment::user();
        if (!isset($user)) {
            return false;
        }
        if ($user->hasPermission(Permission::SYSTEM)) {
            return true;
        }
        return count(array_intersect($groups, static::roleGroupIds($user))) > 0;
    }

    /**
     * Why a feature is not used (for the page): locked, off, requires (the
     * feature it needs is off), or null (it is used).
     */
    public static function reason(string $key): ?string
    {
        if (static::locked($key)) {
            return 'locked';
        }
        if (!static::setting($key)['enabled']) {
            return 'off';
        }
        if (!static::enabled($key)) {
            return 'requires';
        }
        return null;
    }

    /**
     * The answer to a request of a feature the user may not use: 404 when
     * it is not used on the site (a system administrator gets the link to
     * Feature management), 403 when the user may not use it; JSON for the
     * ajax and API requests. The middleware answers so; a plugin may answer
     * the same from its own pages: return Features::deny('exment_x.mail');
     * It may also be thrown (throw new HttpResponseException(Features::deny(...))):
     * Exment::error gives it as it is. (abort(404) in an admin page answers
     * 200 with the error page.)
     */
    public static function deny(string $key, ?Request $request = null): \Symfony\Component\HttpFoundation\Response
    {
        $request = $request ?? request();
        $used = static::enabled($key);
        $status = $used ? 403 : 404;
        $message = strval(exmtrans($used ? 'feature.message_not_allowed' : 'feature.message_not_used'));
        if ($request->expectsJson() || $request->ajax() || \Exceedone\Exment\Services\Site\RoutePrefixes::isApiPath($request->path())) {
            return response()->json(['result' => false, 'message' => $message, 'toastr' => $message], $status, [static::DENIED_HEADER => $key]);
        }

        $user = \Exment::user();
        $admin = isset($user) && $user->hasPermission(Permission::SYSTEM);
        $data = [
            'message' => $message,
            // the others: whom to ask; a system administrator: where to turn it on
            'note' => $admin ? null : strval(exmtrans('feature.message_not_used_user')),
            'feature_url' => !$used && $admin ? admin_url('feature') : null,
            'home_url' => admin_url(''),
        ];
        // in the page of the admin settings (its menu, its header), as the other errors
        try {
            $content = new \ExmentAdminCore\Admin\Layout\Content();
            $content->header(static::label($key))->row(view('exment::feature.denied', $data)->render());
            return response($content->render(), $status, [static::DENIED_HEADER => $key]);
        } catch (\Throwable $e) {
            // without the admin page (as out of a request of a page): the view alone
            return response(view('exment::feature.denied', $data)->render(), $status, ['Content-Type' => 'text/html; charset=UTF-8', static::DENIED_HEADER => $key]);
        }
    }

    /**
     * The role groups of a user (as a user, or by an organization).
     *
     * @param mixed $user a login user
     * @return int[]
     */
    public static function roleGroupIds($user): array
    {
        $userId = intval($user->getUserId());
        if (!array_key_exists($userId, static::$userRoleGroups)) {
            $enum = JoinedOrgFilterType::getEnum(System::org_joined_type_role_group(), JoinedOrgFilterType::ALL);
            // the organizations of this user (the ones of a login user are kept for the user of the
            // request: the IT audit report asks for every user)
            $groups = RoleGroup::getHasPermissionRoleGroup($userId, AuthUserOrgHelper::getOrganizationIdsForQuery($enum, $userId));
            static::$userRoleGroups[$userId] = collect($groups)->pluck('id')->map(function ($id) {
                return intval($id);
            })->all();
        }
        return static::$userRoleGroups[$userId];
    }

    /**
     * The feature of a request (null: none). The prefix of the admin pages,
     * and "api/" or "webapi/" for the API, are taken off the path first.
     */
    public static function forRequest(Request $request): ?string
    {
        // the routes match the decoded path (/admin/%73tudio is /admin/studio)
        $path = trim(rawurldecode($request->decodedPath()), '/');
        // after the app prefix, or after the API's own prefix for "api/" (EXMENT_API_ROUTE_PREFIX)
        $path = \Exceedone\Exment\Services\Site\RoutePrefixes::relativePath($path);
        if ($path === null) {
            return null;
        }
        $api = false;
        foreach (['api/', 'webapi/'] as $segment) {
            if (str_starts_with($path, $segment)) {
                $path = substr($path, strlen($segment));
                $api = true;
                break;
            }
        }
        return static::forPath($path, $api);
    }

    /**
     * The feature of a path after the prefix of the admin pages (null: none).
     * The longest endpoint wins (a feature inside a plugin before the whole plugin).
     *
     * @param bool $api the path of the API (after "api/" or "webapi/")
     */
    public static function forPath(string $path, bool $api = false): ?string
    {
        // a menu may have a query (data/x?view=...)
        $path = trim(strval(strtok($path, '?')), '/');
        if ($path === '') {
            return null;
        }
        $found = $api ? static::match($path, 'api') : null;
        // a path of the API that no "api" has: the pages ("endpoints"; a plugin
        // may have given only them, and its API is under the same path)
        return $found ?? static::match($path, 'endpoints');
    }

    /**
     * The feature whose endpoints (of the kind) the path is in; the longest one wins.
     */
    protected static function match(string $path, string $kind): ?string
    {
        $found = null;
        $length = -1;
        foreach (static::definitions() as $key => $definition) {
            $endpoints = (array)$definition[$kind];
            foreach ($endpoints as $endpoint) {
                if (static::pathIn($path, $endpoint) && strlen($endpoint) > $length) {
                    $found = strval($key);
                    $length = strlen($endpoint);
                }
            }
        }
        return $found;
    }

    /**
     * Whether the path is the endpoint or under it. A "*" in the endpoint is one
     * part of the path (an id): the endpoint of user/5/organizations does not
     * take user/cellstylepreset.
     */
    protected static function pathIn(string $path, string $endpoint): bool
    {
        if (!str_contains($endpoint, '*')) {
            return $path === $endpoint || str_starts_with($path, $endpoint . '/') || str_starts_with($path, $endpoint . '.');
        }
        $pattern = implode('[^/]+', array_map(function ($part) {
            return preg_quote($part, '#');
        }, explode('*', $endpoint)));
        return preg_match('#\A' . $pattern . '(?:[/.]|\z)#u', $path) === 1;
    }

    /**
     * Whether a menu of this URI (of any kind: system, plugin, custom) is
     * hidden, because the URI is a page of a feature the user may not use.
     * The menu then goes as its pages do.
     */
    public static function hidesMenuUri(?string $uri): bool
    {
        if (!isset($uri) || $uri === '' || preg_match('#\A[a-z]+://#i', $uri) === 1) {
            return false;
        }
        $feature = static::forPath($uri);
        return $feature !== null && !static::allowed($feature);
    }

    /**
     * Whether a system menu (admin_menu.menu_name) is hidden: its feature is
     * not used, the user may not use it, or its menu is off.
     */
    public static function hidesSystemMenu(?string $menuName): bool
    {
        if (!isset($menuName)) {
            return false;
        }
        foreach (static::definitions() as $key => $definition) {
            if (in_array($menuName, static::menusOf($definition), true)) {
                return !static::allowed($key) || !static::setting($key)['menu'];
            }
        }
        return false;
    }

    /**
     * The system menus of a feature (admin_menu.menu_name): one, a list (a feature with more than
     * one page), or none.
     *
     * @param array<string, mixed> $definition
     * @return array<int, string>
     */
    public static function menusOf(array $definition): array
    {
        return array_values(array_filter(array_map('strval', (array)($definition['menu'] ?? [])), fn ($menu) => $menu !== ''));
    }

    /**
     * The feature of a system menu (admin_menu.menu_name), when it has one.
     */
    public static function forSystemMenu(?string $menuName): ?string
    {
        foreach (static::definitions() as $key => $definition) {
            if (isset($menuName) && in_array($menuName, static::menusOf($definition), true)) {
                return strval($key);
            }
        }
        return null;
    }

    /**
     * Whether the menu of a plugin is hidden (its flag on this page; shown by default).
     */
    public static function hidesPluginMenu(?string $pluginName): bool
    {
        if (!isset($pluginName)) {
            return false;
        }
        $row = (array)array_get(static::settings(), static::PLUGIN_PREFIX . $pluginName, []);
        return !boolval(array_get($row, 'menu', true));
    }

    /**
     * For the tests.
     */
    public static function reset(): void
    {
        static::$registered = [];
        static::$userRoleGroups = [];
        static::$plugins = null;
        static::$definitions = null;
        static::$pluginsBooted = false;
        static::$settingsMemo = null;
        static::$coreMemo = null;
    }
}
