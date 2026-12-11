<?php

namespace Exceedone\Exment\Services\Site;

use Exceedone\Exment\Services\Features;

/**
 * The left menu split into two (ISS03011 stage 1, feature "site_theme"): the menu of the settings
 * (admin) and the menu of the screens of every day (site). The menu table is not changed: each
 * item goes to the area of its address (AreaMap). An item whose address is in no area (a table's
 * data, a link to another site, a page of a plugin) is of the site. A folder is kept in a menu
 * while one of its items is there.
 */
class SiteMenu
{
    /** The folders of the menu Exment makes (system_template): never a place a person gave. */
    public const EXMENT_FOLDERS = ['groupware', 'master', 'admin_data', 'admin_user', 'admin', 'admin_automation', 'admin_appearance', 'admin_plugins', 'admin_logs', 'admin_tools'];

    /** Whether the menu is split (the feature is on). */
    public static function enabled(): bool
    {
        try {
            return Features::enabled(Features::SITE_THEME);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The area of the menu shown on this request: admin on the screens of the settings, site
     * on every other screen.
     */
    public static function currentArea(): string
    {
        return AreaMap::current() === AreaMap::ADMIN ? AreaMap::ADMIN : AreaMap::SITE;
    }

    /** The response header pjax compares with the page it is on (jquery.pjax "X-PJAX-Version"). */
    public const PJAX_VERSION_HEADER = 'X-PJAX-Version';

    /**
     * The "version" of the page for pjax: the area of its menu, while the menu is split (null:
     * not split). pjax swaps only the content, not the left menu: when a link goes to a page of
     * the other area (e.g. "Back to the site" on the settings), the versions differ and pjax loads
     * the whole page, so the menu of that area is drawn (vendor/exment/js/site-menu.js).
     */
    public static function pjaxVersion(): ?string
    {
        if (!static::enabled()) {
            return null;
        }
        return 'exment-' . static::currentArea();
    }

    /** The folders of the settings Exment makes: on the site they keep only their items of every day. */
    public const SETTINGS_FOLDERS = ['admin_data', 'admin_user', 'admin', 'admin_automation', 'admin_appearance', 'admin_plugins', 'admin_logs', 'admin_tools'];

    /**
     * The menu of the site with, at the end of each folder of the settings, the link "More
     * settings in the admin screens": on the site such a folder keeps only its items of every day
     * (e.g. the mail templates and the trash), and the rest of it is in the menu of the settings.
     * The link goes to the first item of the folder there, so only a user who sees one gets it.
     * It loads the whole page (nopjax), as the menu changes.
     *
     * @param array<int, mixed> $site the menu of the site (filter($tree, AreaMap::SITE))
     * @param array<int, mixed> $tree the whole menu of the user (Exment::menu())
     * @return array<int, mixed>
     */
    public static function withLinksToTheSettings(array $site, array $tree): array
    {
        $admin = static::filter($tree, AreaMap::ADMIN);
        // where "Admin screens" at the end of the menu goes (switchLink()): a folder whose link would
        // go there too gets none (the two links side by side went to the same page)
        $whole = static::firstLeaf($admin);
        foreach ($site as $index => $item) {
            if (!is_array($item) || !is_array($item['children'] ?? null)
                || !in_array(strval($item['menu_name'] ?? ''), static::SETTINGS_FOLDERS, true)) {
                continue;
            }
            $folder = collect($admin)->first(fn ($other) => is_array($other) && strval($other['id'] ?? '') === strval($item['id'] ?? '') && is_array($other['children'] ?? null));
            $first = is_array($folder) ? static::firstLeaf($folder['children']) : null;
            if (is_null($first) || (is_array($whole) && strval($whole['uri'] ?? '') === strval($first['uri'] ?? ''))) {
                continue;
            }
            // the item itself (the user sees it), with another title: not a favorite (no id)
            $site[$index]['children'][] = array_merge($first, [
                'id' => '',
                'title' => strval(exmtrans('feature.features.site_theme_more_settings')),
                'icon' => 'fa-cogs',
                'nopjax' => true,
                'site_more_settings' => true,
            ]);
        }
        return $site;
    }

    /**
     * The menu as it is drawn: a folder of the settings Exment makes (SETTINGS_FOLDERS) with one
     * item only that the user sees is drawn as that item (a group of one: "Automation" with only
     * "Workflow" in it, as the features that are off hide the rest). Only the drawing: the menu
     * table is not changed, and a folder a person made keeps its place.
     *
     * @param array<int, mixed> $tree
     * @return array<int, mixed>
     */
    public static function withoutFoldersOfOne(array $tree): array
    {
        foreach ($tree as $index => $item) {
            if (!is_array($item) || !is_array($item['children'] ?? null)
                || !in_array(strval($item['menu_name'] ?? ''), static::SETTINGS_FOLDERS, true)) {
                continue;
            }
            $children = array_values(array_filter($item['children'], 'is_array'));
            if (count($children) === 1 && !isset($children[0]['children']) && empty($children[0]['site_more_settings'])) {
                $tree[$index] = $children[0];
            }
        }
        return $tree;
    }

    /**
     * The items of the tree in the area.
     *
     * @param array<int, mixed> $tree the menu tree (Exment::menu())
     * @return array<int, mixed>
     */
    public static function filter(array $tree, string $area): array
    {
        $out = [];
        foreach ($tree as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['children']) && is_array($item['children'])) {
                $children = static::filter(static::keepPlaces($item), $area);
                if (count($children) === 0) {
                    continue;
                }
                $item['children'] = $children;
                $out[] = $item;
                continue;
            }
            if (static::areaOfItem($item) === $area) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * The link to the other menu: "to the admin screens" on the site (only for a user who sees
     * a setting in the menu), "back to the site" on the settings. Null when there is nothing to go to.
     *
     * @return array{url: string, title: string, icon: string}|null
     */
    public static function switchLink(): ?array
    {
        $tree = \Exment::menu();
        if (static::currentArea() === AreaMap::ADMIN) {
            return [
                'url' => admin_url(''),
                'title' => strval(exmtrans('feature.features.site_theme_to_site')),
                'icon' => 'fa-home',
            ];
        }
        $admin = static::filter($tree, AreaMap::ADMIN);
        $first = static::firstLeaf($admin);
        if (is_null($first)) {
            return null;
        }
        return [
            'url' => admin_url(strval($first['uri'] ?? '')),
            'title' => strval(exmtrans('feature.features.site_theme_to_admin')),
            'icon' => 'fa-cogs',
        ];
    }

    /**
     * @param array<int, mixed> $tree
     * @return array<string, mixed>|null
     */
    protected static function firstLeaf(array $tree): ?array
    {
        foreach ($tree as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['children']) && is_array($item['children'])) {
                if (!is_null($leaf = static::firstLeaf($item['children']))) {
                    return $leaf;
                }
                continue;
            }
            return $item;
        }
        return null;
    }

    /**
     * The children of a folder, with the place a person gave them kept: in a folder a person
     * made (not one of EXMENT_FOLDERS) that has an item of every day in it, the items of the
     * settings stay with it in the menu of every day. Moved out of such a folder, an item goes
     * by its address again. Nothing is stored: the menu as it is now decides.
     *
     * @param array<string, mixed> $folder
     * @return array<int, mixed>
     */
    public static function keepPlaces(array $folder): array
    {
        $children = is_array($folder['children'] ?? null) ? $folder['children'] : [];
        if (in_array(strval($folder['menu_name'] ?? ''), static::EXMENT_FOLDERS, true)) {
            return $children;
        }
        $hasSite = false;
        foreach ($children as $child) {
            if (is_array($child) && !isset($child['children']) && static::areaOfItem($child) === AreaMap::SITE) {
                $hasSite = true;
                break;
            }
        }
        if (!$hasSite) {
            return $children;
        }
        return array_map(function ($child) {
            if (is_array($child) && !isset($child['children'])) {
                $child['site_area'] = AreaMap::SITE;
            }
            return $child;
        }, $children);
    }

    /**
     * The area of one item of the menu.
     *
     * @param array<string, mixed> $item
     */
    public static function areaOfItem(array $item): string
    {
        // kept with a folder of every day (keepPlaces())
        if (strval($item['site_area'] ?? '') === AreaMap::SITE) {
            return AreaMap::SITE;
        }
        $uri = strval($item['uri'] ?? '');
        if ($uri === '' || preg_match('/\A[a-z][a-z0-9+.-]*:\/\//i', $uri)) {
            return AreaMap::SITE;
        }
        return AreaMap::areaOfPath($uri) === AreaMap::ADMIN ? AreaMap::ADMIN : AreaMap::SITE;
    }
}
