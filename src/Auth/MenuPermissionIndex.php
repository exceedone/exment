<?php

namespace Exceedone\Exment\Auth;

use Exceedone\Exment\Model\CustomTable;

/**
 * The permissions of a user for the left menu, put in groups once: whether a menu shows is
 * whether one permission of the user lets the endpoint of its uri through
 * (Permission::shouldPassMenuEndpoint()), and before this every permission was asked for every
 * menu (a user of 3 organizations and 6 role groups: 79 menus times 20 and more permissions).
 *
 * A permission decides an endpoint from its role type, its plugin, its details and, for the
 * pages of a table (Permission::TABLE_MATCHED_ENDPOINTS), whether its table is the table of the
 * endpoint (Permission::matchEndPointTable()), nothing else of it. Two permissions the same in these give the same answer, so one of each is
 * asked: the first of each group, in the order of the permissions (e.g. the 17 tables of a user,
 * with two or three kinds of details, are two or three questions, not 17).
 *
 * Every permission is asked, as before:
 * - when one is not a Permission of this class exactly (of() gives null);
 * - for an endpoint, when a callback of Permission::bootingShouldPass() is set, or an application
 *   added a rule for the endpoint (Permission::extendEndpoint(): the rule is given the permission
 *   itself, it may read anything of it).
 */
class MenuPermissionIndex
{
    /**
     * @var array<int, Permission>
     */
    protected $permissions;

    /**
     * The key of a group (role type, plugin, details) => the positions of its permissions, in order.
     *
     * @var array<string, array<int, int>>
     */
    protected $groups;

    /**
     * @param array<int, Permission> $permissions
     * @param array<string, array<int, int>> $groups
     */
    protected function __construct(array $permissions, array $groups)
    {
        $this->permissions = $permissions;
        $this->groups = $groups;
    }

    /**
     * The permissions in groups; null when they can not be (each permission is asked then).
     *
     * @param iterable<mixed> $permissions allPermissions() of the user
     */
    public static function of(iterable $permissions): ?self
    {
        $list = [];
        foreach ($permissions as $permission) {
            if (!is_object($permission) || get_class($permission) !== Permission::class) {
                return null;
            }
            $list[] = $permission;
        }
        if (count($list) === 0) {
            return null;
        }

        $groups = [];
        foreach ($list as $index => $permission) {
            try {
                $key = serialize([$permission->getRoleType(), $permission->getPluginId(), $permission->getPermissionDetails()]);
            } catch (\Throwable $e) {
                return null;
            }
            $groups[$key][] = $index;
        }
        return new self($list, $groups);
    }

    /**
     * Whether the user sees the menu of the uri: one of the permissions lets its endpoint through.
     */
    public function passesMenu(?string $uri): bool
    {
        // the endpoint of the uri does not depend on the permission (Permission::menuEndpoint())
        $endpoint = $this->permissions[0]->menuEndpoint($uri);
        foreach ($this->toAsk($endpoint) as $permission) {
            if ($permission->shouldPassMenuEndpoint($endpoint)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The permissions to ask for an endpoint, in their order: the first of each group (and of
     * each table answer in the group), or all of them.
     *
     * @return array<int, Permission>
     */
    public function toAsk(?string $endpoint): array
    {
        if (!isset($endpoint) || Permission::hasBootingShouldPasses() || Permission::hasEndpointRule($endpoint)) {
            return $this->permissions;
        }

        // the tables a permission may be matched with (Permission::matchEndPointTable()), only
        // where a rule reads it (Permission::TABLE_MATCHED_ENDPOINTS): the endpoint itself when it
        // is such a rule ("form", "view"... read as a table key), and the part after "data/",
        // "view/"... (hasPermissionByEndpoint() reads that part with the rule of the first part).
        // Not looked up for the other menus: a table not found is read from the database again.
        $tables = [];
        if (in_array($endpoint, Permission::TABLE_MATCHED_ENDPOINTS, true)) {
            $tables[] = static::tableOf($endpoint);
        }
        if (preg_match(Permission::tableEndpointPattern(), $endpoint, $matched)) {
            if (Permission::hasEndpointRule($matched[1])) {
                return $this->permissions;
            }
            if (in_array($matched[1], Permission::TABLE_MATCHED_ENDPOINTS, true)) {
                $tables[] = static::tableOf($matched[2]);
            }
        }

        $picked = [];
        foreach ($this->groups as $positions) {
            $seen = [];
            foreach ($positions as $index) {
                $tableName = $this->permissions[$index]->getTableName();
                // as matchEndPointTable(): false without a table, else the table names compared with ==
                $answer = '';
                foreach ($tables as [$found, $name]) {
                    $answer .= ($found && $tableName == $name) ? '1' : '0';
                }
                if (!isset($seen[$answer])) {
                    $seen[$answer] = true;
                    $picked[$index] = $this->permissions[$index];
                }
            }
        }
        ksort($picked);
        return array_values($picked);
    }

    /**
     * The table of an endpoint, as matchEndPointTable() finds it.
     *
     * @return array{0: bool, 1: mixed} whether there is one, its name
     */
    protected static function tableOf(string $endpoint): array
    {
        $table = CustomTable::findByEndpoint($endpoint);
        if (!isset($table)) {
            return [false, null];
        }
        return [true, $table->table_name];
    }
}
