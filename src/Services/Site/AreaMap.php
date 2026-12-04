<?php

namespace Exceedone\Exment\Services\Site;

/**
 * Which "area" a route of Exment belongs to (ISS03011 stage 1):
 *
 * - admin: the settings of the site, for the system administrators and the people with the
 *   permission of each setting (tables, columns, forms, plugins, backup, logs, features, ...)
 * - site: the screens used every day (dashboard, data, search, notifications, the pages of
 *   plugins, the file server, the own settings of a user, ...)
 * - none: not a screen of either (the API, public forms and links, files, the login and the
 *   installer, the handlers of the admin base)
 *
 * The area is told by the first part of the path after the admin prefix. Nothing changes on
 * the screens yet: later stages give the two areas their own menus and themes. Every route has
 * to be in one of the lists; a test fails for a route that is in none (a new screen must be
 * put in its area).
 */
class AreaMap
{
    public const ADMIN = 'admin';
    public const SITE = 'site';
    public const NONE = 'none';

    /** The first parts of the path of the settings (admin). */
    public const ADMIN_PATHS = [
        'access_reviews', 'account_inactivity', 'api_keys', 'api_rate_raises', 'api_setting',
        'backup', 'cell_style_preset', 'column', 'copy', 'country_filter',
        'data_archive', 'data_maintenance', 'document_issuer', 'document_layout',
        'feature', 'form', 'formpriority', 'formpublic', 'guests', 'insights',
        'log_alerts', 'log_integrity', 'log_management', 'login_setting', 'loginuser',
        'lookup_setting', 'mail_oauth_setting', 'mail_queue', 'maintenance',
        'meili-dictionary', 'meili-filter', 'meili_setting', 'notify', 'operation', 'plugin',
        'relation', 'role', 'role_group', 'safety_check_setting', 'scheduled_jobs',
        'security_check', 'studio', 'sync', 'system', 'table', 'template', 'tuning', 'version_thinning', 'workflow',
    ];

    /** The first parts of the path of the screens used every day (site). */
    public const SITE_PATHS = [
        '', 'dashboard', 'dashboardbox', 'data', 'file_server', 'notify_navbar', 'plugins',
        'safety', 'safety_check', 'search', 'trash', 'view', 'workflow_task',
    ];

    /** The first parts of the path that are not a screen of either (none). */
    public const NONE_PATHS = [
        '_handle_action_', '_handle_form_', '_handle_renderable_', '_handle_selectable_', '_ignition',
        'api', 'app', 'assign-jan-code', 'auth', 'auth-2factor', 'dav', 'favicon', 'files',
        'initialize', 'install', 'jan-code', 'line', 'oauth', 'publicform', 'publicformapi',
        'qr-code', 'receive', 'sanctum', 'share', 'tmpfiles', 'tmpimages', 'webapi',
        '{legacy_admin_path?}',
    ];

    /**
     * The area of a path (a route's uri or a request's path), or null when it is in no list.
     *
     * @param string $path e.g. "admin/data/customer" or "data/customer" (the prefix is removed)
     */
    public static function areaOfPath(string $path): ?string
    {
        $first = static::firstPart($path);
        if (in_array($first, static::ADMIN_PATHS, true)) {
            return static::ADMIN;
        }
        if (in_array($first, static::SITE_PATHS, true)) {
            return static::SITE;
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
        $parts = explode('/', $path, 2);
        return $parts[0];
    }
}
