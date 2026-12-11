<?php

namespace Exceedone\Exment\Services\Site;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Features;
use Illuminate\Support\Facades\Config;

/**
 * The bar at the very top of the screens (ISS03105 / ISS03083, feature "admin_bar"), like the
 * black bar of WordPress: the links between the three layers (the public site, the screens of
 * every day, the settings), a menu to add things, "edit this page", and the user on the right.
 *
 * A skeleton for the design to be checked: shown on the screens after the login (the app layer)
 * only. Off at first: then nothing is rendered, no stylesheet or script is asked for, and the
 * class of <body> is not added. The public pages get it later (it needs the cookie of the session
 * at the root of the site, 8.1).
 *
 * The header (vendor/admin/partials/header.blade.php) renders it on every page. A pjax page has
 * the header too, but only the content goes to the browser: the bar of the new page is sent in a
 * script of the content, and admin-bar.js puts it in place of the old one (no request of its own).
 */
class AdminBar
{
    /** The class of <body> while the bar is shown (the left menu starts below it). */
    public const CLASS_NAME = 'exm-admin-bar-on';

    /** The id of the bar (admin-bar.js finds it). */
    public const ID = 'exm-admin-bar';

    public const STYLESHEET = 'vendor/exment/css/admin-bar.css';
    public const SCRIPT = 'vendor/exment/js/admin-bar.js';

    /** At most this many items in the menu to add things. */
    public const MAX_NEW_ITEMS = 6;

    /** @var array{url: string, label: string}|null set by a screen (setEditLink()) */
    protected static $editLink = null;

    /**
     * Whether the bar is shown on this request: the feature is used and someone is logged in.
     */
    public static function on(): bool
    {
        try {
            return Features::enabled(Features::ADMIN_BAR) && !is_null(\Exment::user());
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The class of <body> (config admin.layout) for the page. */
    public static function applyLayout(): void
    {
        $layout = array_values(array_diff((array) config('admin.layout', []), [static::CLASS_NAME]));
        if (static::on()) {
            $layout[] = static::CLASS_NAME;
        }
        Config::set('admin.layout', $layout);
    }

    /**
     * "Edit this page" of a screen that knows where it is edited (a dashboard, a page of a
     * plugin). Without it, the bar finds the place from the address (the data of a table).
     */
    public static function setEditLink(string $url, string $label): void
    {
        static::$editLink = ['url' => $url, 'label' => $label];
    }

    /** Forget what a screen set (the tests, a long running process). */
    public static function reset(): void
    {
        static::$editLink = null;
    }

    /**
     * The HTML of the bar ("" when it is off). On a pjax request, the same HTML also goes to the
     * script of the content, so the bar of the page shown is the bar of the new page.
     */
    public static function render(): string
    {
        if (!static::on()) {
            return '';
        }
        try {
            $html = view('exment::partials.admin_bar', static::items())->render();
        } catch (\Throwable $e) {
            // the bar never breaks a page
            \Log::warning('admin bar: ' . $e->getMessage());
            return '';
        }
        if (request()->pjax()) {
            \ExmentAdminCore\Admin\Facades\Admin::script('window.ExmentAdminBar && window.ExmentAdminBar.replace(' . strval(json_encode($html, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) . ');');
        }
        return $html;
    }

    /**
     * What the bar shows to the login user on this request.
     *
     * @return array{
     *     id: string,
     *     home: array{url: string, label: string},
     *     layers: array<int, array{key: string, url: string, label: string, icon: string, current: bool}>,
     *     new_items: array<int, array{url: string, label: string, icon: string}>,
     *     edit: array{url: string, label: string}|null,
     *     user: array{name: string, avatar: string, setting_url: string|null, logout_url: string}
     * }
     */
    public static function items(): array
    {
        $user = \Exment::user();
        $current = AreaMap::current() === AreaMap::ADMIN ? RoutePrefixes::MANAGE : RoutePrefixes::APP;
        $table = static::currentTable();

        return [
            'id' => static::ID,
            'home' => [
                'url' => admin_url(''),
                'label' => strval(\Exceedone\Exment\Model\System::site_name() ?: config('admin.name')),
            ],
            'layers' => static::layers($current),
            'new_items' => static::newItems($table),
            'edit' => static::$editLink ?? static::editLinkOf($table),
            'user' => [
                'name' => strval($user->name ?? ''),
                'avatar' => strval($user->display_avatar ?? ''),
                'setting_url' => isset($user) && $user->visible('auth/setting') ? admin_url('auth/setting') : null,
                'logout_url' => admin_url('auth/logout'),
            ],
        ];
    }

    /**
     * The links between the layers. The public site only while its feature is used; the
     * settings only for a user who sees one of them in the menu (the same rule as the link of
     * the split menu, SiteMenu::switchLink()).
     *
     * @return array<int, array{key: string, url: string, label: string, icon: string, current: bool}>
     */
    public static function layers(string $current): array
    {
        $layers = [];
        if (Features::enabled(Features::PUBLIC_SITE)) {
            $layers[] = [
                'key' => RoutePrefixes::PUBLIC,
                'url' => static::rootUrl(RoutePrefixes::publicPrefix()),
                'label' => strval(exmtrans('admin_bar.layer_public')),
                'icon' => 'fa-globe',
                'current' => $current === RoutePrefixes::PUBLIC,
            ];
        }
        $layers[] = [
            'key' => RoutePrefixes::APP,
            'url' => admin_url(''),
            'label' => strval(exmtrans('admin_bar.layer_app')),
            'icon' => 'fa-th-large',
            'current' => $current === RoutePrefixes::APP,
        ];
        $manageUrl = static::manageUrl();
        if (!is_null($manageUrl)) {
            $layers[] = [
                'key' => RoutePrefixes::MANAGE,
                'url' => $manageUrl,
                'label' => strval(exmtrans('admin_bar.layer_manage')),
                'icon' => 'fa-cogs',
                'current' => $current === RoutePrefixes::MANAGE,
            ];
        }
        return $layers;
    }

    /**
     * Where "the settings" goes, or null for a user who sees no setting. While the settings have
     * no place of their own (feature "admin_area", 8.0.x), the first setting of the menu.
     */
    public static function manageUrl(): ?string
    {
        $first = SiteMenu::firstLeaf(SiteMenu::filter(\Exment::menu(), AreaMap::ADMIN));
        if (is_null($first)) {
            return null;
        }
        if (Features::enabled(Features::ADMIN_AREA)) {
            return static::rootUrl(RoutePrefixes::managePrefix());
        }
        return admin_url(strval($first['uri'] ?? ''));
    }

    /**
     * The menu to add things (a stub: what goes in it is to be decided): the data of the table on
     * the screen, a user, a table. Only what the login user may add.
     *
     * @return array<int, array{url: string, label: string, icon: string}>
     */
    public static function newItems(?CustomTable $table): array
    {
        $user = \Exment::user();
        if (is_null($user)) {
            return [];
        }
        $items = [];
        $tables = [];
        if (isset($table)) {
            $tables[] = $table;
        }
        $userTable = CustomTable::getEloquent(\Exceedone\Exment\Enums\SystemTableName::USER);
        if (isset($userTable) && (!isset($table) || $table->id !== $userTable->id)) {
            $tables[] = $userTable;
        }
        foreach ($tables as $t) {
            if ($t->enableCreate() !== true) {
                continue;
            }
            $items[] = [
                'url' => admin_url('data/' . $t->table_name . '/create'),
                'label' => strval($t->table_view_name),
                'icon' => strval($t->getOption('icon') ?: 'fa-file-o'),
            ];
        }
        if ($user->visible('table')) {
            $items[] = [
                'url' => admin_url('table/create'),
                'label' => strval(exmtrans('admin_bar.new_table')),
                'icon' => 'fa-table',
            ];
        }
        return array_slice($items, 0, static::MAX_NEW_ITEMS);
    }

    /**
     * "Edit this page" from the address: the columns of the table whose data is on the screen,
     * for a user who may change them.
     *
     * @return array{url: string, label: string}|null
     */
    public static function editLinkOf(?CustomTable $table): ?array
    {
        $user = \Exment::user();
        if (is_null($table) || is_null($user) || !$user->visible('column/' . $table->table_name)) {
            return null;
        }
        return [
            'url' => admin_url('column/' . $table->table_name),
            'label' => strval(exmtrans('admin_bar.edit_page')),
        ];
    }

    /**
     * The table of the data on the screen (data/<table>/...), or null.
     */
    public static function currentTable(): ?CustomTable
    {
        $parts = explode('/', AreaMap::firstParts(request()->path(), 2));
        if (($parts[0] ?? '') !== 'data' || ($parts[1] ?? '') === '') {
            return null;
        }
        $table = CustomTable::getEloquent($parts[1]);
        return $table instanceof CustomTable ? $table : null;
    }

    /**
     * The URL of a prefix from the root of the site ("" is the root).
     */
    protected static function rootUrl(string $prefix): string
    {
        return url('/' . ltrim($prefix, '/'));
    }
}
