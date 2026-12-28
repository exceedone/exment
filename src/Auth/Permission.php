<?php

namespace Exceedone\Exment\Auth;

use Illuminate\Http\Request;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Enums\Permission as PermissionEnum;
use ExmentAdminCore\Admin\Auth\Permission as AdminPermission;

class Permission
{
    /**
     * The endpoints added by an application: endpoint => the endpoint whose rule it uses
     * (string), or fn(Permission $permission, string $endpoint, bool $isMenu): bool.
     *
     * @var array<string, string|callable>
     */
    protected static $endpointRules = [];

    /**
     * Add an endpoint ("plugin-market" as "plugin", "ocr-setting" as "column", or a callback).
     * An endpoint of a table ("name/{table}") is added with CoreExtensions::addTablePage().
     *
     * @param string|callable $rule
     */
    public static function extendEndpoint(string $endpoint, $rule): void
    {
        static::$endpointRules[$endpoint] = $rule;
    }

    /**
     * Forget the added endpoints (tests).
     */
    public static function resetEndpoints(): void
    {
        static::$endpointRules = [];
    }

    /**
     * The endpoints whose rule reads the table of the permission (matchEndPointTable()): the
     * left menu asks every table of a user apart only for these (Auth\MenuPermissionIndex).
     * A case of hasPermissionByEndpoint() that calls matchEndPointTable() or
     * validateCustomValuePermission() must be here (MenuPermissionIndexTest reads them).
     */
    public const TABLE_MATCHED_ENDPOINTS = [
        'column', 'relation', 'copy', 'operation', 'data_maintenance',
        'form', 'formpriority', 'formpublic', 'view', 'data',
    ];

    /**
     * Summary of $role_type
     * @var string
     */
    protected $role_type;

    /**
     * Summary of $table_name
     * @var string
     */
    protected $table_name;

    /**
     * Summary of $plugin_id
     * @var string
     */
    protected $plugin_id;

    /**
     * Summary of $permission_details
     * @var array
     */
    // @phpstan-ignore-next-line
    protected $permission_details;

    /**
     * $shouldPass custom
     * @var \Closure[]
     */
    protected static $bootingShouldPasses = [];

    /**
     * Create a new Eloquent model instance.
     *
     * @param array $attributes
     */
    // @phpstan-ignore-next-line
    public function __construct(array $attributes = [])
    {
        $this->role_type = array_get($attributes, 'role_type');
        $this->table_name = array_get($attributes, 'table_name');
        $this->plugin_id = array_get($attributes, 'plugin_id');
        $this->permission_details = array_get($attributes, 'permission_details', []);
    }

    // @phpstan-ignore-next-line
    public function getRoleType()
    {
        return $this->role_type;
    }

    // @phpstan-ignore-next-line
    public function getTableName()
    {
        return $this->table_name;
    }

    // @phpstan-ignore-next-line
    public function getPluginId()
    {
        return $this->plugin_id;
    }

    // @phpstan-ignore-next-line
    public function getPermissionDetails()
    {
        return $this->permission_details;
    }

    /**
     * @param callable $callback
     */
    // @phpstan-ignore-next-line
    public static function bootingShouldPass(callable $callback)
    {
        // @phpstan-ignore-next-line
        static::$bootingShouldPasses[] = $callback;
    }

    /**
     * Send not found or deny error.
     */
    // @phpstan-ignore-next-line
    public static function notFoundOrDeny()
    {
        return AdminPermission::error(exmtrans('common.message.notfound_or_deny'));
    }

    /**
     * Send error response page.
     */
    // @phpstan-ignore-next-line
    public static function error($message = null)
    {
        if (empty($message)) {
            $message = trans('admin.deny');
        }

        // an ajax request (not pjax): the status and the message only, as before
        if (!request()->pjax() && request()->ajax()) {
            abort(403, $message);
        }

        // the page of the feature turned off: the message, whom to ask, and the way back home
        // (HTTP 200 as before)
        try {
            $content = \ExmentAdminCore\Admin\Facades\Admin::content()
                ->header(exmtrans('common.message.deny_title'))
                ->row(view('exment::feature.denied', [
                    'message' => strval($message),
                    'note' => strval(exmtrans('common.message.deny_note')),
                    'feature_url' => null,
                    'home_url' => admin_url(''),
                ])->render());
        } catch (\Throwable $e) {
            return AdminPermission::error($message);
        }

        /** @phpstan-ignore-next-line response() takes the content of the page */
        \ExmentAdminCore\Admin\Middleware\Pjax::respond(response($content));
    }

    /**
     * Call the booting ShouldPasses for the exment application.
     */
    // @phpstan-ignore-next-line
    protected function fireShouldPasses($endpoint)
    {
        foreach (static::$bootingShouldPasses as $callable) {
            $result = call_user_func($callable, $endpoint);

            if ($result === true || $result === false) {
                return $result;
            }
        }
    }

    /**
     * If request should pass through the current permission.
     * called form can request check.
     *
     * @param Request $request
     *
     * @return bool
     */
    public function shouldPassThrough(Request $request): bool
    {
        // get target endpoint
        $endpoint = $this->getEndPoint($request->url());

        return $this->shouldPass($endpoint, false);
    }

    /**
     * If endpoint should pass through the current permission.
     * called form menu.
     *
     * @param string $endpoint
     *
     * @return bool
     */
    public function shouldPassEndpoint(?string $endpoint): bool
    {
        // get target endpoint
        $endpoint = $this->getEndPoint($endpoint);

        return $this->shouldPass($endpoint, true);
    }

    /**
     * The endpoint of the uri of a menu, as shouldPassEndpoint() reads it. It does not depend on the
     * permission: the menu works it out once for a menu, not once for each permission of the user.
     */
    public function menuEndpoint(?string $uri): ?string
    {
        return $this->getEndPoint($uri);
    }

    /**
     * shouldPassEndpoint() with the endpoint already worked out (menuEndpoint()).
     */
    public function shouldPassMenuEndpoint(?string $endpoint): bool
    {
        return $this->shouldPass($endpoint, true);
    }

    /**
     * If request should pass through the current permission.
     *
     * @param string|null $endpoint processed endpoint
     * @param bool $isMenu this method is menu.
     *
     * @return bool
     */
    protected function shouldPass(?string $endpoint, bool $isMenu): bool
    {
        // checking booting function
        $result = $this->fireShouldPasses($endpoint);
        if ($result === true || $result === false) {
            return $result;
        }

        // open-admin's builtin user/role/permission screens. Exment replaces them with
        // loginuser and role_group, and InstallSeeder drops their tables, so deny everyone.
        if (in_array($endpoint, ['auth/users', 'auth/roles', 'auth/permissions'])) {
            return false;
        }

        // if 'role' or 'role_group' and !System::permission_available(), false
        if (in_array($endpoint, ['role', 'role_group']) && !System::permission_available()) {
            return false;
        }
        // if api setting, check config. Not in the menu; the page itself says that the API is off
        // (ApiSettingController::callAction), so the permission of the page is checked as usual
        if (in_array($endpoint, ['api_setting']) && !System::api_available() && $isMenu) {
            return false;
        }

        // if system doesn't use role, return true
        if (!System::permission_available()) {
            return true;
        }

        // not admin page's (for custom url), return true
        if ($this->isNotAdminUrl($endpoint)) {
            return true;
        }

        // if system user, return true
        if ($this->role_type == RoleType::SYSTEM && array_key_exists('system', $this->permission_details)) {
            return true;
        }

        return $this->hasPermissionByEndpoint($endpoint, $isMenu);
    }


    /**
     * Check has permission.
     *
     * @param string $endpoint endpoint uri. If endpoint is "data", $endpoint is table name.
     * @param boolean $isMenu Whether this method is menu.
     * @param string|null $target default is null. If endpoint is "data", $target is "data".
     * @param boolean $recursive Whether this method is recursive.
     * @return boolean
     */
    protected function hasPermissionByEndpoint(string $endpoint, bool $isMenu, ?string $target = null, bool $recursive = false): bool
    {
        if (!isset($target)) {
            $target = $endpoint;
        }
        // an endpoint added by an application (extendEndpoint()): the rule of another endpoint, or its own
        if (array_key_exists($target, static::$endpointRules)) {
            $rule = static::$endpointRules[$target];
            if (is_string($rule)) {
                $target = $rule;
            } else {
                return boolval(call_user_func($rule, $this, $endpoint, $isMenu));
            }
        }
        switch ($target) {
            case "":
            case "/":
            case "index":
            case "api":
            case "webapi":
            case "search":
            case "auth-2factor":
            case "auth/login":
            case "auth/logout":
            case "saml/login":
            case "saml/logout":
            case "auth/setting":
            // the API keys of the login user: the feature (its role groups) is checked by the page
            case "auth/api_keys":
            case "auth/insights":
            case "auth/reset":
            case "auth/change":
            case "auth/forget":
            case "dashboard":
            case "dashboardbox":
            case "initialize":
            case "install":
            case "oauth":
            case "files":
            case "qr-code":
            case "line":
                return true;
            case "jan-code":
                return true;
            case "assign-jan-code":
                return true;
            case "file_server":
                // every user; the workspaces, folders and files have their own permissions (Services\FileServer\Access)
                return true;
            case "access_reviews":
                // the pages: every user (the reviewers are users); the page shows a reviewer only
                // theirs and lets only the system administrators start and close (Services\AccessReviews).
                // The menu: the system administrators, and a user who has people to review now
                if (!$isMenu) {
                    return true;
                }
                if ($this->role_type == RoleType::SYSTEM && array_key_exists('system', $this->permission_details)) {
                    return true;
                }
                return \Exceedone\Exment\Services\AccessReviews::hasOpenItems();
            case "notify_navbar":
            case "workflow_task":
            // the chatbot (ISS03119): every user; the feature (Feature management) decides who may use it
            case "byo_ai_chat":
            case "tmpfiles":
            case "tmpimages":
                return true;
                ///// only system permission
            case "system":
            // the settings once on the detail page of the system settings (#2157)
            case "safety_check_setting":
            case "meili_setting":
            case "mail_oauth_setting":
            case "lookup_setting":
            case "document_issuer":
            case "document_layout":
            case "backup":
            case "storage_conversion":
            case "login_setting":
            case "database":
            case "auth/menu":
            case "auth/menu_arrange":
            case "auth/logs":
            case "tuning":
            case "security_check":
            case "api_keys":
            case "maintenance":
            case "appearance":
            case "scheduled_jobs":
            case "mail_queue":
            case "automations":
            case "api_rate_raises":
            case "sync":
            case "guests":
            case "account_inactivity":
            case "version_thinning":
            case "storage_usage":
            case "log_alerts":
            case "log_integrity":
            case "country_filter":
            // the tables AI can see, and the masking of the texts given to an AI
            case "ai_tables":
            case "ai_masking":
            // the guard of BYO AI: the AI allowed
            case "ai_guard":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_key_exists('system', $this->permission_details);
                }
                return false;
            // the log management: the system administrators, and Audit to read (ISS02839)
            case "log_management":
            // the insights from the logs (ISS02964): the same people
            case "insights":
            // the data archive: Audit reads it; the controller lets only the system administrators change it
            case "data_archive":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_keys_exists([PermissionEnum::SYSTEM, PermissionEnum::AUDIT], $this->permission_details);
                }
                return false;
            // the AI workers (BYO AI): the system administrators and "manage the AI workers"
            case "ai_agents":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_keys_exists([PermissionEnum::SYSTEM, PermissionEnum::AI_AGENT_MANAGE], $this->permission_details);
                }
                return false;
            // the works of the AI workers (BYO AI): those, and Audit
            case "ai_agent_runs":
            case "ai_usage":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_keys_exists([PermissionEnum::SYSTEM, PermissionEnum::AI_AGENT_MANAGE, PermissionEnum::AUDIT], $this->permission_details);
                }
                return false;
                ///// each permissions
            case "plugin":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_keys_exists([PermissionEnum::SYSTEM, PermissionEnum::PLUGIN_ALL], $this->permission_details);
                } elseif ($this->role_type == RoleType::PLUGIN) {
                    // if contains PermissionEnum::PLUGIN_SETTING, return true. Check at controller again.
                    return array_key_exists(PermissionEnum::PLUGIN_SETTING, $this->permission_details);
                }
                // no break
            case "plugins":
                return $this->validatePluginPermission($endpoint);
            // the trash (ISS00334): who may see the deleted rows of a table at least; the page lists only those tables
            case "trash":
                return \Exceedone\Exment\Services\Trash::available();
            case "notify":
                $user = \Exment::user();
                return $user ? $user->hasPermissionContainsTable(PermissionEnum::CUSTOM_TABLE) : false;
            case "loginuser":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_key_exists(PermissionEnum::LOGIN_USER, $this->permission_details);
                }
                return false;
            case "api_setting":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_keys_exists(PermissionEnum::AVAILABLE_API, $this->permission_details);
                }
                return false;
            case "workflow":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_keys_exists(PermissionEnum::WORKFLOW, $this->permission_details);
                }
                return false;
            case "feature":
                // Feature management: the system administrators only (they passed above)
                return false;
            case "role":
            case "role_group":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_keys_exists(PermissionEnum::AVAILABLE_ACCESS_ROLE_GROUP, $this->permission_details);
                }
                return false;
            case "app":
                // the phone app: every user; each screen and data checks its own permission
                return true;
            case "studio":
                // the screens of the tables the user may set; the page lists only those tables
                return array_keys_exists(\Exceedone\Exment\Services\Studio\ScreenList::TABLE_PERMISSIONS, $this->permission_details);
            case "table":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_key_exists('custom_table', $this->permission_details);
                }
                return array_key_exists('custom_table', $this->permission_details);
            case "column":
            case "relation":
            case "copy":
            case "operation":
            // data maintenance of the table (#1829): the feature is checked by the middleware admin.feature
            case "data_maintenance":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_key_exists('custom_table', $this->permission_details);
                }
                // check endpoint name and checking table_name.
                if (!$this->matchEndPointTable($endpoint)) {
                    return false;
                }
                return array_key_exists('custom_table', $this->permission_details);
            case "form":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_key_exists('custom_table', $this->permission_details);
                }
                // check endpoint name and checking table_name.
                if (!$this->matchEndPointTable($endpoint)) {
                    return false;
                }
                return array_keys_exists(PermissionEnum::AVAILABLE_CUSTOM_FORM, $this->permission_details);
            case "formpriority":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_key_exists('custom_table', $this->permission_details);
                }
                // check endpoint name and checking table_name.
                if (!$this->matchEndPointTable($endpoint)) {
                    return false;
                }
                return array_keys_exists(PermissionEnum::EDIT_CUSTOM_FORM, $this->permission_details);
            case "formpublic":
                if (!System::publicform_available()) {
                    return false;
                }
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_key_exists('custom_table', $this->permission_details);
                }
                // check endpoint name and checking table_name.
                if (!$this->matchEndPointTable($endpoint)) {
                    return false;
                }
                return array_keys_exists(PermissionEnum::EDIT_CUSTOM_FORM_PUBLIC, $this->permission_details);
            case "view":
                if ($this->role_type == RoleType::SYSTEM) {
                    return array_keys_exists(PermissionEnum::AVAILABLE_VIEW_CUSTOM_VALUE, $this->permission_details);
                }
                // check endpoint name and checking table_name.
                if (!$this->matchEndPointTable($endpoint)) {
                    return false;
                }
                return array_keys_exists(PermissionEnum::AVAILABLE_VIEW_CUSTOM_VALUE, $this->permission_details);
            case "data":
                return $this->validateCustomValuePermission($endpoint, $isMenu);
        }

        if ($recursive) {
            return false;
        }

        // if find endpoint "data/", check as data
        if (preg_match(static::tableEndpointPattern(), $endpoint, $matched)) {
            return $this->hasPermissionByEndpoint($matched[2], $isMenu, $matched[1], true);
        }


        return false;
    }

    /**
     * The pattern of an endpoint of a table or a plugin ("data/{table}", "plugins/{uri}"):
     * hasPermissionByEndpoint() reads such an endpoint as the rule of its first part.
     */
    public static function tableEndpointPattern(): string
    {
        $list = implode('|', array_merge(\Exceedone\Exment\Services\CoreExtensions::customTableEndpoints(), ['plugins']));
        return '/^(' . $list  . ')\/(.+)$/u';
    }

    /**
     * Whether a callback of bootingShouldPass() is set (it may decide any endpoint).
     */
    public static function hasBootingShouldPasses(): bool
    {
        return count(static::$bootingShouldPasses) > 0;
    }

    /**
     * Whether an application added a rule for the endpoint (extendEndpoint()).
     */
    public static function hasEndpointRule(string $endpoint): bool
    {
        return array_key_exists($endpoint, static::$endpointRules);
    }

    /**
     * Get Endpoint
     * @param ?string $endpoint
     * @return string|null
     */
    protected function getEndPoint(?string $endpoint): ?string
    {
        // not admin page's (for custom url), return $endpoint
        if ($this->isNotAdminUrl($endpoint)) {
            return $endpoint;
        }

        // remove admin url from request url.
        $url = str_replace_ex(admin_url(), '', $endpoint);

        // remove after query
        $url = $this->removeAfterQuery($url);

        ///// get last url.
        $uris = explode("/", $url);
        foreach ($uris as $k => $uri) {
            // @phpstan-ignore-next-line
            if (!is_null($uri) && mb_strlen($uri) == 0) {
                continue;
            }

            // if $uri is "auth", get next uri.
            if (in_array($uri, array_merge(\Exceedone\Exment\Services\CoreExtensions::customTableEndpoints(), ['auth', 'saml', 'plugins']))) {
                // but url is last item, return $uri.
                if (count($uris) <= $k+1) {
                    return $uri;
                }
                // return $uri adding next item.
                return url_join($uri, $uris[$k+1]);
            } else {
                return $uri;
            }
        }
        return "";
    }

    /**
     * Whether matching url endpoint and table_name for check.
     * @param string|null $endpoint
     * @return bool
     */
    protected function matchEndPointTable(?string $endpoint)
    {
        // Get Endpoint
        $table = CustomTable::findByEndpoint($endpoint);
        if (!isset($table)) {
            return false;
        }
        // check endpoint name and checking table_name.
        return $this->table_name == $table->table_name;
    }

    /**
     * Check plugin's permission
     *
     * @param string|null $endpoint
     * @return bool
     */
    protected function validatePluginPermission(?string $endpoint)
    {
        // Get plugin data by Endpoint
        $plugin = Plugin::firstRecord(function ($plugin) use ($endpoint) {
            return strcmp_ex($plugin->getOption('uri'), $endpoint) == 0;
        }, false);
        if (!isset($plugin)) {
            return false;
        }
        // check if all user permitted ("all users" is for the users, not the guests: ISS02980)
        if (boolval($plugin->getOption('all_user_enabled')) && !\Exceedone\Exment\Services\Guest\GuestPolicy::is()) {
            return true;
        }
        if ($this->role_type == RoleType::SYSTEM) {
            return array_keys_exists([PermissionEnum::SYSTEM, PermissionEnum::PLUGIN_ALL], $this->permission_details);
        } elseif ($this->role_type == RoleType::PLUGIN) {
            // check endpoint name and checking plugin name.
            if ($this->plugin_id == $plugin->id) {
                // if contains PermissionEnum::PLUGIN_ACCESS, return true. Check at controller again.
                return array_key_exists(PermissionEnum::PLUGIN_ACCESS, $this->permission_details);
            }
        }
        return false;
    }

    /**
     * Check custom value's permission
     *
     * @param string|null $endpoint
     * @param bool $isMenu If is menu, return true
     * @return boolean
     */
    protected function validateCustomValuePermission($endpoint, bool $isMenu)
    {
        if ($this->role_type == RoleType::PLUGIN) {
            return false;
        }

        // if request has id, permission contains CUSTOM_VALUE_ACCESS
        if (!$isMenu && $this->checkAsAccessCustomValue($endpoint)) {
            $permissions = PermissionEnum::AVAILABLE_ACCESS_CUSTOM_VALUE;
        } else {
            $permissions = PermissionEnum::AVAILABLE_VIEW_CUSTOM_VALUE;
        }

        if ($this->role_type == RoleType::SYSTEM) {
            return array_keys_exists($permissions, $this->permission_details);
        }
        // check endpoint name and checking table_name.
        if (!$this->matchEndPointTable($endpoint)) {
            return false;
        }
        return array_keys_exists($permissions, $this->permission_details);
    }

    /**
     * is "Access" for permission check.
     *
     * @param string $endpoint
     * @return bool if true, check as AVAILABLE_ACCESS_CUSTOM_VALUE. else, AVAILABLE_VIEW_CUSTOM_VALUE
     */
    protected function checkAsAccessCustomValue($endpoint)
    {
        // if request has id, permission contains CUSTOM_VALUE_ACCESS
        if (!is_null($id = request()->id) && request()->is(trim(admin_base_path("data/$endpoint/*"), '/'))) {
            return true;
        }
        // if modalframe, return true
        elseif (request()->has('modalframe')) {
            return true;
        }

        return false;
    }

    /**
     * not admin page's (for custom url), return true
     *
     * @param string|null $endpoint
     * @return boolean
     */
    protected function isNotAdminUrl(?string $endpoint): bool
    {
        $parse_url = parse_url_ex($endpoint);
        // @phpstan-ignore-next-line
        if ($parse_url && array_has($parse_url, 'host') && strpos($endpoint, admin_url()) === false) {
            return true;
        }
        return false;
    }

    // @phpstan-ignore-next-line
    protected function removeAfterQuery($url)
    {
        if (mb_strpos($url, '?') !== false) {
            return mb_substr($url, 0, (mb_strpos($url, '?')));
        }

        return $url;
    }
}
