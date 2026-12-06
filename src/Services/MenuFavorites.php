<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Enums\UserSetting as UserSettingKey;

/**
 * The favorites of the left menu (ISS00357, stage 1): a user marks items of the menu with a star,
 * and they are shown first, under "Favorites", in the order they were marked. Kept in the user's
 * settings (the same on every computer). An item the user no longer sees (a permission, a feature
 * turned off, a menu removed) is not shown; its id stays until the star is taken off.
 *
 * With it, the menu can be searched by name, and the groups the user opened ("open below") are
 * kept in the browser (vendor/exment/js/menu-favorites.js). Off until it is turned on in Feature
 * management.
 */
class MenuFavorites
{
    public const FEATURE = 'menu_favorites';

    /** The ids of the menus, in the user's settings. */
    public const SETTING_KEY = UserSettingKey::USER_SETTING . '.menu_favorites';

    /** How many favorites at most. */
    public const MAX = 10;

    /** How many items used last are shown under the favorites (kept in the browser, stage 5). */
    public const RECENT_MAX = 5;

    /** Whether the login user uses them (the feature is on and allowed). */
    public static function on(): bool
    {
        return Features::allowed(static::FEATURE);
    }

    /**
     * The ids the user marked, in order.
     *
     * @param mixed $user a login user (null: the login user)
     * @return array<int, int>
     */
    public static function ids($user = null): array
    {
        $user = $user ?? \Exment::user();
        if (!isset($user)) {
            return [];
        }
        $value = $user->getSettingValue(static::SETTING_KEY);
        $value = is_string($value) ? json_decode($value, true) : $value;
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map('intval', array_filter($value, 'is_numeric')), fn ($id) => $id > 0)));
    }

    /**
     * The items of the menu the user sees and may mark: those without items under them (a group
     * is not a favorite), by id.
     *
     * @param array<int, mixed> $tree the menu of the user (\Exment::menu())
     * @return array<int, array<string, mixed>>
     */
    public static function leaves(array $tree): array
    {
        $user = \Admin::user();
        $out = [];
        $walk = function (array $items) use (&$walk, &$out, $user) {
            foreach ($items as $item) {
                if (!is_array($item) || (isset($user) && !$user->visible($item))) {
                    continue;
                }
                if (isset($item['children']) && is_array($item['children'])) {
                    $walk($item['children']);
                    continue;
                }
                if (isset($item['id'])) {
                    $out[intval($item['id'])] = $item;
                }
            }
        };
        $walk($tree);
        return $out;
    }

    /**
     * The favorites to show: the items the user marked and still sees, in the order marked.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function items(): array
    {
        $ids = static::ids();
        if (count($ids) === 0) {
            return [];
        }
        $leaves = static::leaves(\Exment::menu());
        $out = [];
        foreach ($ids as $id) {
            if (isset($leaves[$id])) {
                $out[] = $leaves[$id];
            }
        }
        return array_slice($out, 0, static::MAX);
    }

    /**
     * Put the star on an item, or take it off. Only an item the user sees; at most MAX.
     *
     * @return bool whether it is a favorite now
     * @throws \InvalidArgumentException an item the user does not see, or too many
     */
    public static function toggle(int $menuId): bool
    {
        $user = \Exment::user();
        if (!isset($user)) {
            throw new \InvalidArgumentException('no user');
        }
        $ids = static::ids($user);
        if (in_array($menuId, $ids, true)) {
            $ids = array_values(array_diff($ids, [$menuId]));
            $user->setSettingValue(static::SETTING_KEY, $ids);
            return false;
        }
        if (!array_key_exists($menuId, static::leaves(\Exment::menu()))) {
            throw new \InvalidArgumentException(strval(exmtrans('menu_favorites.not_found')));
        }
        // the ones no longer seen do not count
        $leaves = static::leaves(\Exment::menu());
        $ids = array_values(array_filter($ids, fn ($id) => isset($leaves[$id])));
        if (count($ids) >= static::MAX) {
            throw new \InvalidArgumentException(strval(exmtrans('menu_favorites.too_many', ['max' => static::MAX])));
        }
        $ids[] = $menuId;
        $user->setSettingValue(static::SETTING_KEY, $ids);
        return true;
    }
}
