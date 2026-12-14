<?php

namespace Exceedone\Exment\Services\Site;

/**
 * Which "area" a route of Exment belongs to (ISS03011 stage 1):
 *
 * - admin: the settings of the site, for the system administrators and the people with the
 *   permission of each setting (tables, columns, forms, plugins, backup, logs, features, ...)
 * - site: the screens used every day (dashboard, data, search, notifications, the pages of
 *   plugins, the file server, the own settings of a user, ...)
 * - public: the pages before the login (public forms, shared files, received documents),
 *   which become the public layer of ISS03105
 * - none: not a screen of either (the API, files, the login and the installer, the handlers
 *   of the admin base)
 *
 * The area is told by the first part of the path after the admin prefix. Nothing changes on
 * the screens yet: later stages give the two areas their own menus and themes. Every route has
 * to be in one of the lists; a test fails for a route that is in none (a new screen must be
 * put in its area). Where the routes of the public pages are now (outside the admin prefix,
 * or under it) does not change their area.
 */
class AreaMap
{
    public const ADMIN = 'admin';
    public const SITE = 'site';
    public const NONE = 'none';
    public const PUBLIC = 'public';

    /** The first parts of the path of the settings (admin). */
    public const ADMIN_PATHS = [
        'access_reviews', 'account_inactivity', 'ai_agent_runs', 'ai_agents', 'ai_guard', 'ai_masking', 'ai_service', 'ai_usage', 'appearance', 'api_keys', 'api_rate_raises', 'api_setting', 'automations',
        'backup', 'cell_style_preset', 'column', 'copy', 'country_filter',
        'data_archive', 'data_maintenance', 'document_issuer', 'document_layout',
        'feature', 'form', 'formpriority', 'formpublic', 'guests', 'insights',
        'log_alerts', 'log_integrity', 'log_management', 'login_setting', 'loginuser',
        'lookup_setting', 'mail_oauth_setting', 'mail_queue', 'maintenance',
        'meili-dictionary', 'meili-filter', 'meili_setting', 'notify', 'operation', 'plugin',
        'relation', 'role', 'role_group', 'safety_check_setting', 'scheduled_jobs',
        'security_check', 'site_spec', 'storage_conversion', 'storage_usage', 'studio', 'sync', 'system', 'table', 'template', 'tuning', 'version_thinning', 'workflow',
    ];

    /**
     * Two parts of a path that are of another area than their first part ("auth" is the login,
     * but the menu, the operation log and the users of the admin base under it are settings, and
     * the own settings of a user are of the site).
     */
    public const SUB_PATHS = [
        'auth/logs' => self::ADMIN,
        'auth/menu' => self::ADMIN,
        'auth/menu_arrange' => self::ADMIN,
        'auth/permissions' => self::ADMIN,
        'auth/roles' => self::ADMIN,
        'auth/users' => self::ADMIN,
        'auth/insights' => self::ADMIN,
        'auth/setting' => self::SITE,
        'auth/api_keys' => self::SITE,
        // the callbacks of the AI of exments.com (ISS03119): not a screen
        'ai_service/callback' => self::NONE,
        'auth/change' => self::SITE,
    ];

    /** The first parts of the path of the screens used every day (site). */
    public const SITE_PATHS = [
        '', 'ai_chat', 'asset_board', 'contracts', 'dashboard', 'expense_board', 'general_board', 'hr_board', 'sales_board', 'dashboardbox', 'data', 'file_server', 'notify_navbar', 'plugins',
        'safety', 'safety_check', 'search', 'trash', 'view', 'workflow_task',
    ];

    /**
     * The first parts of the path of the pages before the login (public, ISS03105). "forms" is
     * the new place of the public forms when the public prefix is empty (PublicFormPaths).
     */
    public const PUBLIC_PATHS = [
        'forms', 'publicform', 'receive', 'share',
    ];

    /** The first parts of the path that are not a screen of either (none). */
    public const NONE_PATHS = [
        '_handle_action_', '_handle_form_', '_handle_renderable_', '_handle_selectable_', '_ignition',
        'api', 'app', 'assign-jan-code', 'auth', 'auth-2factor', 'dav', 'favicon', 'files',
        'initialize', 'install', 'jan-code', 'line', 'oauth', 'publicformapi',
        'qr-code', 'sanctum', 'theme-assets', 'tmpfiles', 'tmpimages', 'webapi',
        '{legacy_admin_path?}',
    ];

    /**
     * The area of a path (a route's uri or a request's path), or null when it is in no list.
     *
     * @param string $path e.g. "admin/data/customer" or "data/customer" (the prefix is removed)
     */
    public static function areaOfPath(string $path): ?string
    {
        // the public forms, at the old place or under the public prefix ("p/forms/{form_key}")
        if (PublicFormPaths::isFormPath($path)) {
            return static::PUBLIC;
        }
        $first = static::firstPart($path);
        $two = static::firstParts($path, 2);
        if (array_key_exists($two, static::SUB_PATHS)) {
            return static::SUB_PATHS[$two];
        }
        if (in_array($first, static::ADMIN_PATHS, true)) {
            return static::ADMIN;
        }
        if (in_array($first, static::SITE_PATHS, true)) {
            return static::SITE;
        }
        if (in_array($first, static::PUBLIC_PATHS, true)) {
            return static::PUBLIC;
        }
        if (in_array($first, static::NONE_PATHS, true)) {
            return static::NONE;
        }
        return null;
    }

    /**
     * The area of the request now (site when it cannot be told: the screens of every day are
     * the safe default, they show nothing of the settings).
     */
    public static function current(): string
    {
        $request = request();
        $route = $request->route();
        $path = $route instanceof \Illuminate\Routing\Route ? $route->uri() : $request->path();
        return static::areaOfPath($path) ?? static::SITE;
    }

    /**
     * The first part of a path after the admin prefix ("" for the top page of the prefix).
     */
    public static function firstPart(string $path): string
    {
        return static::firstParts($path, 1);
    }

    /**
     * The first parts of a path after the admin prefix, joined with "/" (e.g. "auth/menu").
     */
    public static function firstParts(string $path, int $count): string
    {
        $path = trim($path, '/');
        $prefix = trim(strval(config('admin.route.prefix')), '/');
        if ($prefix !== '') {
            if ($path === $prefix) {
                return '';
            }
            if (str_starts_with($path, $prefix . '/')) {
                $path = substr($path, strlen($prefix) + 1);
            }
        }
        return implode('/', array_slice(explode('/', $path), 0, max(1, $count)));
    }
}
