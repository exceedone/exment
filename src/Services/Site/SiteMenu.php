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
                $children = static::filter($item['children'], $area);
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
        $admin = static::filter(is_array($tree) ? $tree : [], AreaMap::ADMIN);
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
     * The area of one item of the menu.
     *
     * @param array<string, mixed> $item
     */
    public static function areaOfItem(array $item): string
    {
        $uri = strval($item['uri'] ?? '');
        if ($uri === '' || preg_match('/\A[a-z][a-z0-9+.-]*:\/\//i', $uri)) {
            return AreaMap::SITE;
        }
        return AreaMap::areaOfPath($uri) === AreaMap::ADMIN ? AreaMap::ADMIN : AreaMap::SITE;
    }
}
