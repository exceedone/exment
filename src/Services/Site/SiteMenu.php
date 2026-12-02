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
    public const EXMENT_FOLDERS = ['groupware', 'master', 'admin_data', 'admin_user', 'admin'];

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
        // the place a person gave it (an item of the settings put in a folder of every day)
        $kept = strval($item['site_area'] ?? '');
        if (in_array($kept, [AreaMap::ADMIN, AreaMap::SITE], true)) {
            return $kept;
        }
        $uri = strval($item['uri'] ?? '');
        if ($uri === '' || preg_match('/\A[a-z][a-z0-9+.-]*:\/\//i', $uri)) {
            return AreaMap::SITE;
        }
        return AreaMap::areaOfPath($uri) === AreaMap::ADMIN ? AreaMap::ADMIN : AreaMap::SITE;
    }

    // The place a person gave an item ------------------------------------------------------

    /**
     * The mark to keep on a menu row put under $parentId: "site" when it is an item of the
     * settings in a folder of every day (a folder with an item of every day in it), else null
     * (its address decides).
     *
     * @param array<string, mixed> $row a row of the menu table (menu_type, uri, id)
     */
    public static function markFor(array $row, int $parentId): ?string
    {
        if ($parentId === 0 || static::rowArea($row) !== AreaMap::ADMIN) {
            return null;
        }
        // the folders Exment makes hold the settings and some tables together: not a place a
        // person gave
        $parent = \DB::table(config('admin.database.menu_table', 'admin_menu'))->where('id', $parentId)->first();
        if (!is_null($parent) && in_array(strval(((array) $parent)['menu_name'] ?? ''), static::EXMENT_FOLDERS, true)) {
            return null;
        }
        $siblings = \DB::table(config('admin.database.menu_table', 'admin_menu'))
            ->where('parent_id', $parentId)
            ->where('id', '<>', intval($row['id'] ?? 0))
            ->get();
        foreach ($siblings as $sibling) {
            $sibling = (array) $sibling;
            if (strval($sibling['menu_type'] ?? '') === \Exceedone\Exment\Enums\MenuType::PARENT_NODE) {
                continue;
            }
            if (static::rowArea($sibling) === AreaMap::SITE) {
                return AreaMap::SITE;
            }
        }
        return null;
    }

    /**
     * Mark the items of the settings that are in a folder of every day now (the migration of
     * the column; again when it is asked). Returns how many were marked.
     */
    public static function markHandPlaced(): int
    {
        $table = config('admin.database.menu_table', 'admin_menu');
        $count = 0;
        foreach (\DB::table($table)->where('parent_id', '<>', 0)->whereNull('site_area')->get() as $row) {
            $row = (array) $row;
            if (static::markFor($row, intval($row['parent_id'])) === AreaMap::SITE) {
                \DB::table($table)->where('id', $row['id'])->update(['site_area' => AreaMap::SITE]);
                $count++;
            }
        }
        return $count;
    }

    /**
     * The area of a row of the menu table by its address (a table's data and a plugin are of
     * the site; a system item by its uri).
     *
     * @param array<string, mixed> $row
     */
    protected static function rowArea(array $row): string
    {
        $type = strval($row['menu_type'] ?? '');
        if (in_array($type, [\Exceedone\Exment\Enums\MenuType::TABLE, \Exceedone\Exment\Enums\MenuType::PLUGIN], true)) {
            return AreaMap::SITE;
        }
        $uri = strval($row['uri'] ?? '');
        if ($type === \Exceedone\Exment\Enums\MenuType::SYSTEM) {
            // a system item has its address by its name
            $definition = \Exceedone\Exment\Services\CoreExtensions::systemMenus()[strval($row['menu_name'] ?? '')] ?? null;
            if (is_array($definition) && isset($definition['uri'])) {
                $uri = strval($definition['uri']);
            }
        }
        return static::areaOfItem(['uri' => $uri]);
    }
}
