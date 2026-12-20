<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\System;

/**
 * Which menus a user sees. The left menu, the editing of the menus
 * (auth/menu) and the template export all ask here.
 *
 * 1. The rows (rows()): the menus as the database has them, with their uri
 *    and icon, the same for every user. They are the only thing that may be
 *    cached (cacheRowsWith(); not cached unless a site sets it).
 * 2. Feature management and demo mode (nodes()), on every call: a menu of a
 *    feature not used, or that the user may not use, or of a plugin whose
 *    menu is off, is left out - or, for the editing and the templates, kept
 *    and marked "feature_hidden". Demo mode leaves out the menus of the pages
 *    it refuses, also from the editing.
 * 3. The user (isVisible(), tree()): the permissions, the organizations not
 *    used, a group only for some role groups (a system administrator always
 *    sees it; anyone else sees in it only the menus of the tables they have
 *    a permission on), a group of the feature map with nothing in it; a group
 *    shows when one of its children shows. The answers are kept for the request,
 *    for each user apart (cleared with System::clearRequestSession()).
 *
 * For the left menu: tree(). For the editing of the menus:
 * (new Menu())->withHidden() (everything, marked). For a template:
 * exportTree().
 */
class MenuVisibility
{
    /**
     * The key of the rows for a cache set with cacheRowsWith().
     */
    public const ROWS_CACHE_KEY = 'exment_menu_all_rows';

    /**
     * @var callable|null function (string $key, \Closure $load): array
     */
    protected static $rowsRemember;

    /**
     * @var callable|null function (string $key): void
     */
    protected static $rowsForget;

    /**
     * @var array<int, callable> function (array $item, LoginUser $user): bool, true hides the menu
     */
    protected static $hideRules = [];

    /**
     * @var LoginUser|null
     */
    protected $user;

    /**
     * @param LoginUser|null $user
     */
    public function __construct($user)
    {
        $this->user = $user;
    }

    /**
     * @param mixed $user a LoginUser; the login user when not given
     */
    public static function forUser($user = null): self
    {
        if (!isset($user)) {
            $user = \Exment::user();
        }
        return new self($user instanceof LoginUser ? $user : null);
    }

    // The rows -----------------------------------------------------------------

    /**
     * Keep the rows (only the rows, never what a user sees) in a cache, e.g.
     *
     *   MenuVisibility::cacheRowsWith(
     *       function ($key, $load) { return System::cache($key, $load); },
     *       function ($key) { System::clearCache($key); }
     *   );
     *
     * The rows are forgotten when a menu is saved or deleted (Menu::boot());
     * a change of a table, a view or a plugin must clear the cache too. Null
     * reads the database every time again (as without it).
     */
    public static function cacheRowsWith(?callable $remember, ?callable $forget = null): void
    {
        static::$rowsRemember = $remember;
        static::$rowsForget = isset($remember) ? $forget : null;
    }

    /**
     * Forget the cached rows (a menu was saved or deleted).
     */
    public static function forgetRows(): void
    {
        if (isset(static::$rowsForget)) {
            call_user_func(static::$rowsForget, static::ROWS_CACHE_KEY);
        }
    }

    /**
     * The rows of the menu, the same for every user.
     *
     * @param \Closure $load reads them from the database
     * @return array<int, array<string, mixed>>
     */
    public static function rows(\Closure $load): array
    {
        $rows = isset(static::$rowsRemember) ? call_user_func(static::$rowsRemember, static::ROWS_CACHE_KEY, $load) : $load();
        return is_array($rows) ? $rows : [];
    }

    /**
     * The rows the login user has in the menu: Feature management and demo
     * mode. With $withHidden, the menus of the features are kept, marked
     * "feature_hidden" (the editing of the menus, the templates).
     *
     * @param array<int, array<string, mixed>> $rows from rows()
     * @return array<int, array<string, mixed>>
     */
    public static function nodes(array $rows, bool $withHidden = false): array
    {
        $results = [];
        foreach ($rows as $row) {
            unset($row['feature_hidden']);
            if (static::refusedByDemoMode($row)) {
                continue;
            }
            if (static::hiddenByFeatures($row)) {
                if (!$withHidden) {
                    continue;
                }
                $row['feature_hidden'] = true;
            }
            $results[] = $row;
        }
        return $results;
    }

    /**
     * Demo mode: the menu of a page it refuses.
     *
     * @param array<string, mixed> $row
     */
    public static function refusedByDemoMode(array $row): bool
    {
        return array_get($row, 'menu_type') == MenuType::SYSTEM && DemoMode::hidesMenuUri(array_get($row, 'uri'));
    }

    /**
     * Feature management: a system menu of a feature not used, or that the
     * login user may not use, or whose menu is off; the menu of a plugin
     * turned off; a menu of any kind to a page of a feature the user may not
     * use.
     *
     * @param array<string, mixed> $row
     */
    public static function hiddenByFeatures(array $row): bool
    {
        switch (array_get($row, 'menu_type')) {
            case MenuType::PLUGIN:
                if (Features::hidesPluginMenu(isset($row['plugin_name']) ? strval($row['plugin_name']) : null)) {
                    return true;
                }
                break;
            case MenuType::SYSTEM:
                if (Features::hidesSystemMenu(strval(array_get($row, 'menu_target')))) {
                    return true;
                }
                break;
        }
        return Features::hidesMenuUri(isset($row['uri']) ? strval($row['uri']) : null);
    }

    // The user -----------------------------------------------------------------

    /**
     * Hide more menus, e.g. a menu only for the system administrators:
     *
     *   MenuVisibility::addHideRule(function (array $item, LoginUser $user) {
     *       return array_get($item, 'menu_name') === 'my_menu' && !$user->isAdministrator();
     *   });
     *
     * A group with only hidden menus in it is hidden too.
     */
    public static function addHideRule(callable $rule): void
    {
        static::$hideRules[] = $rule;
        // the answers kept for the request and the left menus: the rule hides from now on
        System::clearRequestSessionPrefix(static::ANSWERS_MEMO_KEY);
        static::forgetTrees();
    }

    /**
     * The key (a prefix) of the answers of the users kept for the request (isVisibleIn()).
     */
    public const ANSWERS_MEMO_KEY = 'menu_visibility_';

    /**
     * The key (a prefix) of the left menus kept for the request (tree()).
     */
    public const TREE_MEMO_KEY = 'menu_visibility_tree_';

    /**
     * Forget the left menus kept for the request (a menu saved or deleted, a rule added).
     * System::clearRequestSession() forgets them too, with the answers of the users.
     */
    public static function forgetTrees(): void
    {
        System::clearRequestSessionPrefix(static::TREE_MEMO_KEY);
    }

    /**
     * For the tests.
     */
    public static function reset(): void
    {
        static::$rowsRemember = null;
        static::$rowsForget = null;
        static::$hideRules = [];
        static::$groupPermissions = true;
        static::forgetTrees();
    }

    /**
     * Whether the permissions of a user are asked in groups for a menu (Auth\MenuPermissionIndex);
     * false asks every permission for every menu, as before (the tests compare the two).
     *
     * @var bool
     */
    protected static $groupPermissions = true;

    /**
     * For the tests: false asks every permission for every menu, as before.
     */
    public static function groupPermissions(bool $on): void
    {
        static::$groupPermissions = $on;
        System::clearRequestSessionPrefix(static::ANSWERS_MEMO_KEY);
        static::forgetTrees();
    }

    /**
     * The left menu of the user: the menus the user sees, and in a group the
     * ones in it the user sees.
     *
     * @param array<int, array<string, mixed>>|null $tree (new Menu())->toTree() when not given
     * @return array<int, array<string, mixed>>
     */
    public function tree(?array $tree = null): array
    {
        if (isset($tree)) {
            return $this->filterTree($tree);
        }
        // the left menu is asked several times on a page (the sidebar, the favorites, the menu of
        // the site design...): read, put in a tree and gone through once in the request, for each
        // user. Again when what it is made from may differ: the features, demo mode, the language
        // and the page (the names of the menus), a menu saved (forgetTrees()), anything that
        // clears the request session (a table, a view, a plugin, a role group or a setting saved)
        $memoKey = $this->memoKey();
        if (!isset($memoKey)) {
            return $this->filterTree((new Menu())->toTree());
        }
        $key = static::TREE_MEMO_KEY . md5(strval(json_encode([
            $memoKey,
            // the features are for the login user (Feature management, nodes())
            \Exment::getUserId(),
            Features::settings(),
            config('exment.features_locked'),
            boolval(config('exment.demo_mode', false)),
            app()->getLocale(),
            request()->path(),
        ])));
        $kept = System::requestSession($key);
        if (is_array($kept)) {
            return $kept;
        }
        $result = $this->filterTree((new Menu())->toTree());
        System::setRequestSession($key, $result);
        return $result;
    }

    /**
     * The left menu as it is drawn: a group with one menu the user sees (after
     * the permissions and everything else that hides a menu) is drawn as that
     * menu, with its icon, title and link, at the place of the group - e.g. a
     * group "Project" with only "Project management" in it for the user. Also
     * for groups in groups: a group whose one menu is a group of one is drawn
     * as the menu at the end. A group with nothing in it, or with two menus or
     * more, stays as it is. Only the drawing: the menus are not changed.
     *
     * The link "More settings in the admin screens" of the site
     * (site_more_settings) is not drawn alone in the place of its folder.
     *
     * @param array<int, mixed> $tree the tree of tree() (the menus the user sees)
     * @return array<int, mixed>
     */
    public static function withoutGroupsOfOne(array $tree): array
    {
        $results = [];
        foreach ($tree as $node) {
            if (is_array($node) && isset($node['children']) && is_array($node['children']) && count($node['children']) > 0) {
                $node['children'] = static::withoutGroupsOfOne($node['children']);
                $children = array_values(array_filter($node['children'], 'is_array'));
                if (count($node['children']) === 1 && count($children) === 1 && empty($children[0]['site_more_settings'])) {
                    $node = $children[0];
                }
            }
            $results[] = $node;
        }
        return $results;
    }

    /**
     * The menus a template takes: all of them, with the ones of the features
     * not used. With target tables, the menus of those tables the user sees,
     * and the groups they are in.
     *
     * @param array<int, string> $targetTables
     * @return array<int, array<string, mixed>>
     */
    public function exportTree(array $targetTables = []): array
    {
        $tree = (new Menu())->withHidden()->toTree();
        if (count($targetTables) === 0) {
            return $tree;
        }
        return $this->filterTree($tree, $targetTables);
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, string> $targetTables
     * @return array<int, array<string, mixed>>
     */
    protected function filterTree(array $nodes, array $targetTables = [], bool $tablesOnly = false): array
    {
        // the keys of the answers, worked out once for the whole tree (not again for each node
        // and each of its parents)
        return $this->filterSigned(static::signTree($nodes), $targetTables, $tablesOnly);
    }

    /**
     * @param array<int, mixed> $nodes with their keys (signTree())
     * @param array<int, string> $targetTables
     * @return array<int, array<string, mixed>>
     */
    protected function filterSigned(array $nodes, array $targetTables, bool $tablesOnly): array
    {
        $results = [];
        foreach ($nodes as $node) {
            if (!$this->isVisibleIn($node, $targetTables, $tablesOnly)) {
                continue;
            }
            if (is_array($node)) {
                unset($node[static::SIGNATURE_KEY]);
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $node['children'] = $this->filterSigned($node['children'], $targetTables, $tablesOnly || $this->outsideGroup($node));
            }
            $results[] = $node;
        }
        return $results;
    }

    /**
     * The key of the answer of each node of the tree (signatureOf()), put in the node while the
     * tree is gone through, from the leaves up: each node is hashed once.
     *
     * @param array<int, mixed> $nodes
     * @return array<int, mixed>
     */
    protected static function signTree(array $nodes): array
    {
        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $node['children'] = static::signTree($node['children']);
            }
            unset($node[static::SIGNATURE_KEY]);
            $node[static::SIGNATURE_KEY] = static::signatureOf($node);
            $nodes[$index] = $node;
        }
        return $nodes;
    }

    /**
     * Whether the user sees a menu (a node of the tree, with its children) or
     * a page (its uri).
     *
     * @param mixed $item
     * @param array<int, string> $targetTables for a template: only the menus of these tables
     */
    public function isVisible($item, array $targetTables = []): bool
    {
        return $this->isVisibleIn($item, $targetTables, false);
    }

    /**
     * isVisible(), inside a group only for some role groups the user is not
     * in ($tablesOnly): there only the menus of the tables the user has a
     * permission on show.
     *
     * @param mixed $item
     * @param array<int, string> $targetTables
     */
    protected function isVisibleIn($item, array $targetTables, bool $tablesOnly): bool
    {
        if (is_string($item)) {
            $item = ['uri' => $item];
        } elseif (is_object($item) && method_exists($item, 'toArray')) {
            $item = $item->toArray();
        }
        if (empty($item) || !is_array($item)) {
            return false;
        }
        if (!isset($this->user)) {
            return false;
        }

        $memoKey = $this->memoKey();
        if (!isset($memoKey)) {
            return $this->compute($item, $targetTables, $tablesOnly);
        }
        $key = static::signatureOf($item) . '|' . implode(',', array_map('strval', $targetTables)) . '|' . ($tablesOnly ? '1' : '0');
        // one object for the answers of the user in the request: read once, written into
        // without copying the answers again (cleared with the request session)
        $memo = System::requestSession($memoKey);
        if (!($memo instanceof \ArrayObject)) {
            $memo = new \ArrayObject();
            System::setRequestSession($memoKey, $memo);
        }
        if ($memo->offsetExists($key)) {
            return boolval($memo[$key]);
        }
        $result = $this->compute($item, $targetTables, $tablesOnly);
        $memo[$key] = $result;
        return $result;
    }

    /**
     * The permissions of the user, read once for this object (asked for each menu).
     *
     * @var \Illuminate\Support\Collection<int, mixed>|null
     */
    protected $permissions;

    /**
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    protected function permissions(): \Illuminate\Support\Collection
    {
        /** @var LoginUser $user */
        $user = $this->user;
        return $this->permissions ??= $user->allPermissions();
    }

    /**
     * The permissions of the user in groups, made once for this object (false: they can not be).
     *
     * @var \Exceedone\Exment\Auth\MenuPermissionIndex|false|null
     */
    protected $permissionIndex;

    protected function permissionIndex(): ?\Exceedone\Exment\Auth\MenuPermissionIndex
    {
        if (!isset($this->permissionIndex)) {
            // kept for the request too (the left menu asks a new object for each menu it draws),
            // with the permissions it was made of: made again when they are other objects
            $permissions = $this->permissions()->all();
            $memoKey = $this->memoKey();
            $key = isset($memoKey) ? $memoKey . '_index' : null;
            $kept = isset($key) ? System::requestSession($key) : null;
            if (is_array($kept) && ($kept[0] ?? null) === $permissions) {
                $this->permissionIndex = $kept[1];
            } else {
                $this->permissionIndex = \Exceedone\Exment\Auth\MenuPermissionIndex::of($permissions) ?? false;
                if (isset($key)) {
                    System::setRequestSession($key, [$permissions, $this->permissionIndex]);
                }
            }
        }
        return $this->permissionIndex === false ? null : $this->permissionIndex;
    }

    /**
     * The key of the answers of this user for the request (none for a user
     * not saved).
     */
    protected function memoKey(): ?string
    {
        $id = isset($this->user) ? $this->user->getKey() : null;
        if (!isset($id) || $id === '') {
            return null;
        }
        return static::ANSWERS_MEMO_KEY . strval($id);
    }

    /**
     * The key in a node of the hash of its signature (signTree()); taken out of the nodes returned.
     */
    protected const SIGNATURE_KEY = '__menu_visibility_signature';

    /**
     * The hash of the signature of a menu: the one put in it by signTree(), else worked out (the
     * hashes of its children in it, so the same menu has the same hash either way).
     *
     * @param array<string, mixed> $item
     */
    protected static function signatureOf(array $item): string
    {
        if (isset($item[static::SIGNATURE_KEY]) && is_string($item[static::SIGNATURE_KEY])) {
            return $item[static::SIGNATURE_KEY];
        }
        $children = null;
        if (array_key_exists('children', $item)) {
            $children = [];
            foreach (static::children($item) as $child) {
                $children[] = is_array($child) ? static::signatureOf($child) : $child;
            }
        }
        return md5(strval(json_encode([
            array_get($item, 'id'),
            array_get($item, 'uri'),
            array_get($item, 'menu_type'),
            array_get($item, 'menu_name'),
            array_get($item, 'table_name'),
            array_get($item, 'options'),
            $children,
        ])));
    }

    /**
     * What tells two menus apart for the answer: a group has no uri or table,
     * its name, its options (the role groups) and its children do.
     *
     * @param array<string, mixed> $item
     * @return array<int, mixed>
     */
    protected static function signature(array $item): array
    {
        $children = null;
        if (array_key_exists('children', $item)) {
            $children = [];
            foreach (static::children($item) as $child) {
                $children[] = is_array($child) ? static::signature($child) : $child;
            }
        }
        return [
            array_get($item, 'id'),
            array_get($item, 'uri'),
            array_get($item, 'menu_type'),
            array_get($item, 'menu_name'),
            array_get($item, 'table_name'),
            array_get($item, 'options'),
            $children,
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<int|string, mixed>
     */
    protected static function children(array $item): array
    {
        $children = $item['children'] ?? [];
        if ($children instanceof \Illuminate\Support\Collection) {
            return $children->all();
        }
        return is_array($children) ? $children : [];
    }

    /**
     * @param array<string, mixed> $item
     * @param array<int, string> $targetTables
     */
    protected function compute(array $item, array $targetTables, bool $tablesOnly = false): bool
    {
        /** @var LoginUser $user */
        $user = $this->user;

        foreach (static::$hideRules as $rule) {
            if (call_user_func($rule, $item, $user) === true) {
                return false;
            }
        }

        // the page of the storage conversion: only where the conversion is offered (the permission, the system
        // administrator only, is checked below like any page; the page and its actions check both again)
        if (array_get($item, 'menu_type') == MenuType::SYSTEM
            && array_get($item, 'menu_name') === 'storage_conversion'
            && !app(\Exceedone\Exment\Services\Storage\PhysicalTableInitializer::class)->isOffered()) {
            return false;
        }

        // if organization and not use org setting, return false
        if (array_get($item, 'menu_type') == MenuType::TABLE
            && array_get($item, 'table_name') == SystemTableName::ORGANIZATION
            && !System::organization_available()) {
            return false;
        }

        // a parent menu (a group of the menu) with role groups: for the
        // members of one of them (the system administrators always see it).
        // Anyone else sees in it only the menus of the tables they have a
        // permission on (e.g. a pack's group for its role groups, and a user
        // given the tables by another role group), and the group with them.
        if ($this->outsideGroup($item)) {
            $tablesOnly = true;
        }

        // a group of the feature map (Define::MENU_GROUP_DEFINITION) with nothing
        // in it to show: the menus of the features turned off are taken out of
        // the tree before this, and a template or a plugin may make the group
        // before anything goes in it. A parent an administrator made empty
        // still shows, as before. The same for the groups of the admin screens of the menu of 8.0.0
        // (MenuArranger::GROUPS_SINCE_740), e.g. when every feature of one is off.
        if (array_get($item, 'menu_type') == MenuType::PARENT_NODE
            && empty(array_get($item, 'children'))
            && (array_key_exists(strval(array_get($item, 'menu_name')), Define::MENU_GROUP_DEFINITION)
                || in_array(strval(array_get($item, 'menu_name')), MenuArranger::GROUPS_SINCE_740, true))) {
            return false;
        }

        // if $item has children, get children's visible result.
        // if children have true result, return true;
        if (array_key_exists('children', $item)) {
            foreach (static::children($item) as $child) {
                if ($this->isVisibleIn($child, $targetTables, $tablesOnly)) {
                    return true;
                }
            }
            return false;
        }

        // in a group the user is not one of the role groups of: only a table
        if ($tablesOnly && array_get($item, 'menu_type') != MenuType::TABLE) {
            return false;
        }

        // if has target tables.
        if (count($targetTables) > 0) {
            // if $item->menu_name is not contains $target_tables, return false
            if (!collect($targetTables)->first(function ($target_table) use ($item) {
                return array_get($item, 'table_name') == $target_table;
            })) {
                return false;
            }
        }

        $uri = array_get($item, 'uri');

        // the permissions in groups: one of each kind is asked, not every permission (the same
        // answer, Auth\MenuPermissionIndex)
        if (static::$groupPermissions) {
            $index = $this->permissionIndex();
            if (isset($index)) {
                return $index->passesMenu($uri);
            }
        }

        // get permission for target endpoint. The endpoint of the uri is the same for every
        // permission: worked out once for the menu, not once for each permission (each admin_url())
        $permissons = $this->permissions();
        $endpoint = null;
        $first = $permissons->first(function ($permission) {
            return $permission instanceof \Exceedone\Exment\Auth\Permission;
        });
        if (isset($first)) {
            $endpoint = $first->menuEndpoint($uri);
        }

        if (!$permissons->first(function ($permission) use ($uri, $endpoint, $first) {
            if (isset($first) && $permission instanceof \Exceedone\Exment\Auth\Permission) {
                return $permission->shouldPassMenuEndpoint($endpoint);
            }
            return $permission->shouldPassEndpoint($uri);
        })) {
            return false;
        }
        return true;
    }

    /**
     * A parent menu with role groups the user is not in (and not a system
     * administrator): only the menus of their tables show in it.
     *
     * @param mixed $item
     */
    protected function outsideGroup($item): bool
    {
        return is_array($item) && array_get($item, 'menu_type') == MenuType::PARENT_NODE && !$this->canSeeGroup($item);
    }

    /**
     * Whether the user may see a parent menu: it has no role groups, or the
     * user is a system administrator or a member of one of them.
     *
     * @param array<string, mixed> $item
     */
    public function canSeeGroup(array $item): bool
    {
        if (!isset($this->user)) {
            return false;
        }
        $user = $this->user;
        $options = array_get($item, 'options');
        if (is_string($options)) {
            $options = json_decode_ex($options, true);
        }
        $ids = Menu::roleGroupIds(array_get($options, 'visible_role_groups'));
        if (count($ids) === 0 || $user->isAdministrator()) {
            return true;
        }
        $mine = System::requestSession('menu_group_role_group_ids_' . $user->getUserId(), function () use ($user) {
            $base = $user->base_user;
            if (!isset($base)) {
                return [];
            }
            return $base->belong_role_groups_all()->pluck('id')->map(function ($id) {
                return intval($id);
            })->all();
        });
        return count(array_intersect($ids, (array) $mine)) > 0;
    }
}
