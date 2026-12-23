<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Enums\JoinedOrgFilterType;
use Exceedone\Exment\Enums\JoinedMultiUserFilterType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\CustomValueModelScope;
use Exceedone\Exment\Services\Notify\NotifyRunner;

/**
 * Role, user , organization helper
 */
class AuthUserOrgHelper
{
    /**
     * get organiztions who has roles.
     * this function is called from custom value role
     *
     * @param mixed $target_table
     * @param mixed $tablePermission
     * @param mixed $builder
     * @return \Illuminate\Database\Eloquent\Builder|null
     */
    // getRoleUserOrgQuery
    // @phpstan-ignore-next-line
    public static function getRoleOrganizationQueryTable($target_table, $tablePermission = null, $builder = null)
    {
        if (!System::organization_available()) {
            return null;
        }

        if (is_null($target_table)) {
            return null;
        }

        $target_table = CustomTable::getEloquent($target_table);
        if (is_null($target_table)) {
            return null;
        }

        $key = static::getUserScopedCacheKey(sprintf(Define::SYSTEM_KEY_SESSION_TABLE_ACCRSSIBLE_ORGS, $target_table->id));
        // @phpstan-ignore-next-line
        return static::_getRoleUserOrOrgQueryTable(SystemTableName::ORGANIZATION, $key, $target_table, $tablePermission, $builder);
    }


    /**
     * get users who has roles for target table.
     * this function is called from custom value display's role
     *
     * @param mixed $target_table
     * @param mixed $tablePermission
     * @param mixed $builder
     * @return \Illuminate\Database\Eloquent\Builder|null
     */
    // getRoleUserOrgQuery
    // @phpstan-ignore-next-line
    public static function getRoleUserQueryTable($target_table, $tablePermission = null, $builder = null)
    {
        $target_table = CustomTable::getEloquent($target_table);
        if (is_null($target_table)) {
            return null;
        }

        $key = static::getUserScopedCacheKey(sprintf(Define::SYSTEM_KEY_SESSION_TABLE_ACCRSSIBLE_USERS, $target_table->id));
        // @phpstan-ignore-next-line
        return static::_getRoleUserOrOrgQueryTable(SystemTableName::USER, $key, $target_table, $tablePermission, $builder);
    }


    /**
     * get users who has roles for target table.
     * and get users joined parent or children organizations
     * this function is called from custom value display's role
     *
     * @param mixed $target_table
     * @param mixed $tablePermission
     * @param mixed $builder
     * @return \Illuminate\Database\Eloquent\Builder|null
     */
    // getRoleUserOrgQuery
    // @phpstan-ignore-next-line
    public static function getRoleUserAndOrgBelongsUserQueryTable($target_table, $tablePermission = null, $builder = null)
    {
        if (is_null($target_table)) {
            return null;
        }
        $target_table = CustomTable::getEloquent($target_table);
        $key = static::getUserScopedCacheKey(sprintf(Define::SYSTEM_KEY_SESSION_TABLE_ACCRSSIBLE_USERS_ORGS, $target_table->id));

        // @phpstan-ignore-next-line
        return static::_getRoleUserOrOrgQueryTable(SystemTableName::USER, $key, $target_table, $tablePermission, $builder, function ($target_ids, $target_table) use ($tablePermission) {
            // joined organization belongs user ----------------------------------------------------
            if (!System::organization_available()) {
                return $target_ids;
            }

            // and get authoritiable organization
            $orgQuery = $organizations = static::getRoleOrganizationQueryTable($target_table, $tablePermission);
            $organizations = $orgQuery ? $orgQuery->get() : [];
            foreach ($organizations as $organization) {
                // get JoinedOrgFilterType. this method is for org_joined_type_role_group. get users for has role groups.
                $enum = JoinedOrgFilterType::getEnum(System::org_joined_type_role_group(), JoinedOrgFilterType::ONLY_JOIN);
                // @phpstan-ignore-next-line
                $relatedOrgs = CustomTable::getEloquent(SystemTableName::ORGANIZATION)->getValueModel()->with('users')->find($organization->getOrganizationIdsForQuery($enum));

                // @phpstan-ignore-next-line
                foreach ($relatedOrgs as $related_organization) {
                    foreach ($related_organization->users as $user) {
                        $target_ids[] = $user->getUserId();
                    }
                }
            }

            return $target_ids;
        });
    }

    /**
     * @param mixed $table_name
     * @param string $key
     * @param mixed $target_table
     * @param mixed $tablePermission
     * @param mixed $builder
     * @param \Closure|null $target_ids_callback
     * @return \Illuminate\Database\Eloquent\Builder|array<int, mixed>
     */
    // @phpstan-ignore-next-line
    protected static function _getRoleUserOrOrgQueryTable($table_name, $key, $target_table, $tablePermission = null, $builder = null, ?\Closure $target_ids_callback = null)
    {
        if (is_null($target_table)) {
            return [];
        }
        $target_table = CustomTable::getEloquent($target_table);

        // get custom_value's users
        $target_ids = [];
        $all = false;
        $userId = \Exment::getUserId();

        if ($target_table->allUserAccessable()) {
            $all = true;
        } else {
            $resolver = function () use ($target_table, $table_name, $tablePermission, $target_ids_callback) {
                // get user ids
                // @phpstan-ignore-next-line
                $target_ids = static::getRoleUserOrgId($target_table ?? [], $table_name, $tablePermission);

                if ($target_ids_callback) {
                    $target_ids = $target_ids_callback($target_ids, $target_table);
                }

                return $target_ids;
            };

            // Explicit permission checks and unauthenticated contexts must not use persistent cache.
            // The notifications of one save ask the same for every record (NotifyRunner::keep).
            $target_ids = isset($tablePermission)
                ? NotifyRunner::keep('role.' . $key . '.' . json_encode($tablePermission), $resolver)
                : (!is_null($userId) ? System::cache($key, $resolver) : System::requestSession($key, $resolver));
        }

        $target_ids = array_unique($target_ids);
        // return target values
        if (!isset($builder)) {
            $builder = getModelName($table_name)::query();
        }
        if (!$all) {
            $builder->whereIn('id', $target_ids);
        } elseif ($table_name == SystemTableName::USER && \Exceedone\Exment\Services\Guest\GuestPolicy::hasGuests()) {
            // "all users" of a table is the users, not the guests (ISS02980)
            $builder->whereNotIn('id', \Exceedone\Exment\Services\Guest\GuestPolicy::guestUserIds());
        }

        return $builder;
    }

    /**
     * Scope a permission cache key to the current Exment user.
     *
     * @param string $key Base cache key for the target table and permission query.
     * @return string Cache key that cannot be shared by different users.
     */
    protected static function getUserScopedCacheKey(string $key): string
    {
        return $key . '.user.' . md5((string) (\Exment::getUserId() ?? 'guest'));
    }


    /**
     * get all users and organizations who can access custom_value.
     *
     * @param CustomValue|null $custom_value
     * @param string|null|array $tablePermission
     * @return array
     */
    // @phpstan-ignore-next-line
    public static function getRoleUserAndOrganizations($custom_value, $tablePermission = null, ?CustomTable $custom_table = null)
    {
        if (!$custom_table) {
            $custom_table = $custom_value->custom_table;
        }

        $results = [
            SystemTableName::USER => collect(),
            SystemTableName::ORGANIZATION => collect(),
        ];
        $ids = [
            SystemTableName::USER => [],
            SystemTableName::ORGANIZATION => [],
        ];

        // check request session
        $key = sprintf(Define::SYSTEM_KEY_SESSION_VALUE_ACCRSSIBLE_USERS, $custom_table->id, $custom_value->id ?? null);
        // if set $tablePermission, always call
        if (isset($tablePermission) || is_null($results = System::requestSession($key))) {
            // get ids contains value_authoritable table
            $ids[SystemTableName::USER] = $custom_value ? $custom_value->value_authoritable_users()->pluck('authoritable_target_id')->toArray() : [];

            // get custom_value's organizations
            if (System::organization_available()) {
                // get ids contains value_authoritable table
                $ids[SystemTableName::ORGANIZATION] = $custom_value ? $custom_value->value_authoritable_organizations()->pluck('authoritable_target_id')->toArray() : [];
            }

            foreach ($ids as $idkey => $idvalue) {
                // get custom table's user ids(contains all table and permission role group)
                $table_ids = NotifyRunner::keep('table.' . $idkey . '.' . $custom_table->id . '.' . json_encode($tablePermission), function () use ($idkey, $custom_table, $tablePermission) {
                    $func = $idkey == SystemTableName::USER ? 'getRoleUserAndOrgBelongsUserQueryTable' : 'getRoleOrganizationQueryTable';
                    $queryTable = static::{$func}($custom_table, $tablePermission);
                    if (is_nullorempty($queryTable)) {
                        return [];
                    }
                    $queryTable->withoutGlobalScope(CustomValueModelScope::class);
                    $tablename = getDBTableName($idkey);
                    return $queryTable->pluck("$tablename.id")->toArray();
                });
                $ids[$idkey] = array_merge($table_ids, $ids[$idkey]);

                // get real value
                $results[$idkey] = NotifyRunner::keep('models.' . $idkey . '.' . implode(',', $ids[$idkey]), function () use ($idkey, $ids) {
                    return getModelName($idkey)::query()
                        ->withoutGlobalScope(CustomValueModelScope::class)
                        ->whereIn('id', $ids[$idkey])
                        ->get();
                })->unique();
            }

            if (!isset($tablePermission)) {
                System::requestSession($key, $results);
            }
        }

        return $results;
    }

    /**
     * get users or organizaitons who can access table.
     *
     * @param CustomTable $target_table access table.
     * @param string $related_type "user" or "organization"
     * @param string|array|null $tablePermission target permission
     */
    // @phpstan-ignore-next-line
    protected static function getRoleUserOrgId($target_table, $related_type, $tablePermission = null)
    {
        $target_table = CustomTable::getEloquent($target_table);

        // Get role group contains target_table's
        $roleGroups = RoleGroup::whereHas('role_group_permissions', function ($query) use ($target_table) {
            $query->where(function ($query) use ($target_table) {
                $query->orWhere(function ($query) {
                    $query->where('role_group_permission_type', RoleType::SYSTEM);
                });
                $query->orWhere(function ($query) use ($target_table) {
                    $query->where('role_group_permission_type', RoleType::TABLE)
                        ->where('role_group_target_id', $target_table->id);
                });
            });
        })->with(['role_group_user_organizations', 'role_group_permissions'])->get();

        $target_ids = collect();
        foreach ($roleGroups as $roleGroup) {
            // check permission
            if (!$roleGroup->role_group_permissions->contains(function ($role_group_permission) use ($target_table, $tablePermission) {
                // check as system
                /** @var RoleGroupPermission $role_group_permission */
                if ($role_group_permission->role_group_permission_type == RoleType::SYSTEM) {
                    $tablePermission = [Permission::SYSTEM, Permission::CUSTOM_TABLE, Permission::CUSTOM_VALUE_EDIT_ALL];
                }
                // check as table
                else {
                    // not match table, return false
                    if ($target_table->id != $role_group_permission->role_group_target_id) {
                        return false;
                    }
                }

                // check as table
                if (!isset($tablePermission)) {
                    $tablePermission = Permission::AVAILABLE_ACCESS_CUSTOM_VALUE;
                }

                // check contains $tablePermission in $role_group_permission
                return collect($tablePermission)->contains(function ($p) use ($role_group_permission) {
                    return in_array($p, $role_group_permission->permissions);
                });
            })) {
                continue;
            }

            /** @var RoleGroupUserOrganization $role_group_user_organization */
            foreach ($roleGroup->role_group_user_organizations as $role_group_user_organization) {
                // merge users from $role_group_user_organization
                if ($role_group_user_organization->role_group_user_org_type != $related_type) {
                    continue;
                }
                $target_ids = $target_ids->merge($role_group_user_organization->role_group_target_id);
            }
        }

        // set system user if $related_type is USER
        if ($related_type == SystemTableName::USER) {
            $target_ids = $target_ids->merge(System::system_admin_users() ?? []);
        }

        return $target_ids->filter()->unique()->toArray();
    }


    /**
     * get organization ids for query.
     *
     * IMPORTANT: Please look this topic.
     * https://exment.net/docs/#/ja/developing_memo
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    public static function getOrganizationIdsForQuery($filterType = JoinedOrgFilterType::ALL, $targetUserId = null)
    {
        // if system doesn't use organization, return empty array.
        if (!System::organization_available()) {
            return [];
        }

        if (!isset($targetUserId)) {
            $targetUserId = \Exment::getUserId();
        }
        if (is_nullorempty($targetUserId)) {
            return [];
        }

        // asked for each check of a permission: once for a request (ISS02880)
        $key = Define::SYSTEM_KEY_SESSION_ORGANIZATION_TREE . '_ids_' . strval(JoinedOrgFilterType::getEnum($filterType, JoinedOrgFilterType::ALL)) . '_' . strval($targetUserId);
        return System::requestSession($key, function () use ($filterType, $targetUserId) {
            return static::organizationIdsOf($filterType, $targetUserId);
        });
    }

    /**
     * The ids of the organizations of a user, and of the ones above or below them: the same
     * ids in the same order as the tree of all the organizations (getOrganizationTreeArray and
     * setJoinedOrganization), from the links of the organizations (id and parent) and the
     * organizations of this user only. The whole tree copies every parent and child, with their
     * users, into each organization: a third of a small API call (ISS02880).
     *
     * @param mixed $filterType
     * @param mixed $targetUserId
     * @return array<int, int>
     */
    protected static function organizationIdsOf($filterType, $targetUserId): array
    {
        [$orgs, $idIndex, $childrenIndex] = static::getOrganizationLinks();
        if (count($orgs) === 0) {
            return [];
        }

        // the organizations of the user (a user that is not deleted, as the "users" of the tree)
        $userModelname = getModelName(SystemTableName::USER);
        $userTable = getDBTableName(SystemTableName::USER);
        $pivot = CustomRelation::getRelationNameByTables(SystemTableName::ORGANIZATION, SystemTableName::USER);
        /** @var array<int, true> $joined */
        $joined = [];
        foreach ($userModelname::withoutGlobalScope(CustomValueModelScope::class)
            ->join($pivot, "$pivot.child_id", '=', "$userTable.id")
            ->where("$userTable.id", $targetUserId)
            ->toBase()
            ->pluck("$pivot.parent_id") as $orgId) {
            $joined[(int)$orgId] = true;
        }
        if (count($joined) === 0) {
            return [];
        }

        $downer = JoinedOrgFilterType::isGetDowner($filterType);
        $upper = JoinedOrgFilterType::isGetUpper($filterType);
        $results = [];
        foreach ($orgs as $position => $org) {
            if (!isset($joined[$org['id']])) {
                continue;
            }
            $results[] = $org['id'];
            // (as setJoinedOrganization: "downer" adds the parents, "upper" the children)
            if ($downer) {
                $target = $org;
                $visited = [];
                while (isset($target['parent']) && $org['id'] != $target['parent']) {
                    $parentPosition = $idIndex[(int)$target['parent']] ?? null;
                    if (is_null($parentPosition) || isset($visited[$parentPosition])) {
                        break;
                    }
                    $visited[$parentPosition] = true;
                    $target = $orgs[$parentPosition];
                    $results[] = $target['id'];
                }
            }
            if ($upper) {
                $visited = [];
                static::childIds($results, $org['id'], $org['id'], $orgs, $childrenIndex, $visited);
            }
        }
        return $results;
    }

    /**
     * The children of an organization and their children, in the order of children().
     *
     * @param array<int, int> $results
     * @param int $rootId
     * @param int $targetId
     * @param array<int, array{id: int, parent: string|null}> $orgs
     * @param array<int, array<int>> $childrenIndex
     * @param array<int, bool> $visited
     */
    protected static function childIds(array &$results, $rootId, $targetId, array $orgs, array $childrenIndex, array &$visited): void
    {
        foreach ($childrenIndex[(int)$targetId] ?? [] as $position) {
            $child = $orgs[$position];
            if ($rootId == $child['id'] || isset($visited[$position])) {
                continue;
            }
            $visited[$position] = true;
            $results[] = $child['id'];
            static::childIds($results, $rootId, $child['id'], $orgs, $childrenIndex, $visited);
        }
    }

    /**
     * The organizations as [id, parent] in the order of the tree, with the indexes: id => first
     * position, parent id => the positions of the children. Once for a request.
     *
     * @return array{0: array<int, array{id: int, parent: string|null}>, 1: array<int, int>, 2: array<int, array<int>>}
     */
    protected static function getOrganizationLinks(): array
    {
        return System::requestSession(Define::SYSTEM_KEY_SESSION_ORGANIZATION_TREE . '_links', function () {
            $modelname = getModelName(SystemTableName::ORGANIZATION);
            $indexName = $modelname::getParentOrgIndexName();

            $orgs = [];
            foreach ($modelname::withoutGlobalScopes([CustomValueModelScope::class])->toBase()->get(['id', $indexName]) as $row) {
                $row = (array)$row;
                $parent = $row[$indexName] ?? null;
                $orgs[] = ['id' => (int)$row['id'], 'parent' => is_scalar($parent) ? (string)$parent : null];
            }
            $idIndex = [];
            $childrenIndex = [];
            foreach ($orgs as $i => $o) {
                if (!array_key_exists($o['id'], $idIndex)) {
                    $idIndex[$o['id']] = $i;
                }
                if (isset($o['parent'])) {
                    $childrenIndex[(int)$o['parent']][] = $i;
                }
            }
            return [$orgs, $idIndex, $childrenIndex];
        });
    }

    /**
     * Get all organization tree array
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    protected static function getOrganizationTreeArray(): array
    {
        return System::requestSession(Define::SYSTEM_KEY_SESSION_ORGANIZATION_TREE, function () {
            $modelname = getModelName(SystemTableName::ORGANIZATION);
            $indexName = $modelname::getParentOrgIndexName();

            // get query
            // only the id and the parent are used, so do not make the models
            $orgs = $modelname::withoutGlobalScopes([CustomValueModelScope::class])
                ->toBase()
                ->get(['id', $indexName])
                ->map(function ($org) {
                    $org = (array)$org;
                    // same type as the model (the key is cast to int)
                    $org['id'] = (int)$org['id'];
                    return $org;
                })->all();

            if (is_nullorempty($orgs)) {
                return [];
            }

            // set the users of each organization. Only the user id is used (setJoinedOrganization),
            // so read the ids from the pivot table instead of loading all the user models.
            $usersByOrg = static::getOrganizationUserIds(array_column($orgs, 'id'));
            foreach ($orgs as &$org) {
                $org['users'] = $usersByOrg[$org['id']] ?? [];
            }
            unset($org);

            $baseOrgs = $orgs;

            // index: id => first position, parent id => positions of the children (in the order of $orgs)
            $idIndex = [];
            $childrenIndex = [];
            foreach ($baseOrgs as $i => $o) {
                $idKey = (string)$o['id'];
                if (!array_key_exists($idKey, $idIndex)) {
                    $idIndex[$idKey] = $i;
                }
                if (isset($o[$indexName]) && is_scalar($o[$indexName])) {
                    $childrenIndex[(string)$o[$indexName]][] = $i;
                }
            }

            $results = [];
            foreach ($baseOrgs as $i => $org) {
                static::parents($org, $baseOrgs, $org, $indexName, $idIndex);
                static::children($org, $baseOrgs, $org, $indexName, $childrenIndex);
                $results[$i] = $org;
            }

            return $results;
        });
    }

    /**
     * Get the user ids of the organizations, as [organization id => [['id' => user id], ...]].
     * Same users as the "users" relation of the organization (deleted users are not contained).
     *
     * @param array<int|string> $orgIds
     * @return array<int|string, array<int, array{id: int|string}>>
     */
    protected static function getOrganizationUserIds(array $orgIds): array
    {
        $userModelname = getModelName(SystemTableName::USER);
        $userTable = getDBTableName(SystemTableName::USER);
        $pivot = CustomRelation::getRelationNameByTables(SystemTableName::ORGANIZATION, SystemTableName::USER);

        $result = [];
        foreach (array_chunk($orgIds, 1000) as $chunk) {
            $rows = $userModelname::withoutGlobalScope(CustomValueModelScope::class)
                ->join($pivot, "$pivot.child_id", '=', "$userTable.id")
                ->whereIn("$pivot.parent_id", $chunk)
                ->toBase()
                ->get(["$pivot.parent_id as pivot_parent_id", "$userTable.id as user_id"]);
            foreach ($rows as $row) {
                $result[$row->pivot_parent_id][] = ['id' => $row->user_id];
            }
        }
        return $result;
    }

    /**
     * Set all the parents of the target to $org['parents'] (the nearest first).
     *
     * @param array<string, mixed> $org
     * @param array<int, array<string, mixed>> $orgs
     * @param array<string, mixed> $target
     * @param string $indexName
     * @param array<string, int>|null $idIndex id => position in $orgs. if null, made from $orgs.
     * @return void
     */
    protected static function parents(&$org, $orgs, $target, $indexName, ?array $idIndex = null)
    {
        if (is_null($idIndex)) {
            $idIndex = [];
            foreach ($orgs as $i => $o) {
                if (!array_key_exists((string)$o['id'], $idIndex)) {
                    $idIndex[(string)$o['id']] = $i;
                }
            }
        }

        $visited = [];
        while (true) {
            if (!isset($target[$indexName]) || !is_scalar($target[$indexName])) {
                return;
            }

            // if same id, return
            if ($org['id'] == $target[$indexName]) {
                return;
            }

            $position = $idIndex[(string)$target[$indexName]] ?? null;
            if (is_null($position) || isset($visited[$position])) {
                // not found, or a loop of parents that does not contain $org
                return;
            }
            $visited[$position] = true;
            $newTarget = $orgs[$position];

            // set parent
            $org['parents'][] = $newTarget;
            $target = $newTarget;
        }
    }

    /**
     * Set all the children (and their children) of the target to $org['children'].
     *
     * @param array<string, mixed> $org
     * @param array<int, array<string, mixed>> $orgs
     * @param array<string, mixed> $target
     * @param string $indexName
     * @param array<string, array<int>>|null $childrenIndex parent id => positions of the children in $orgs. if null, made from $orgs.
     * @param array<int, bool> $visited
     * @return void
     */
    protected static function children(&$org, $orgs, $target, $indexName, ?array $childrenIndex = null, array &$visited = [])
    {
        if (is_null($childrenIndex)) {
            $childrenIndex = [];
            foreach ($orgs as $i => $o) {
                if (isset($o[$indexName]) && is_scalar($o[$indexName])) {
                    $childrenIndex[(string)$o[$indexName]][] = $i;
                }
            }
        }

        foreach ($childrenIndex[(string)$target['id']] ?? [] as $position) {
            $child = $orgs[$position];
            if ($org['id'] == $child['id']) {
                continue;
            }
            // a loop of children that does not contain $org
            if (isset($visited[$position])) {
                continue;
            }
            $visited[$position] = true;

            // set children
            $org['children'][] = $child;
            static::children($org, $orgs, $child, $indexName, $childrenIndex, $visited);
        }
    }

    // @phpstan-ignore-next-line
    protected static function setJoinedOrganization(&$results, $org, $filterType, $targetUserId)
    {
        // set $org id only $targetUserId
        if (!array_has($org, 'users') || !collect($org['users'])->contains(function ($user) use ($targetUserId) {
            return $user['id'] == $targetUserId;
        })) {
            return;
        }

        $results[] = $org;
        if (JoinedOrgFilterType::isGetDowner($filterType) && array_has($org, 'parents')) {
            foreach ($org['parents'] as $parent) {
                $results[] = $parent;
            }
        }

        if (JoinedOrgFilterType::isGetUpper($filterType) && array_has($org, 'children')) {
            foreach ($org['children'] as $child) {
                $results[] = $child;
            }
        }
    }

    /**
     * Filtering user. Only join. set by filter_multi_user.
     *
     * @param \Illuminate\Database\Eloquent\Builder $builder
     * @param CustomValue|LoginUser $user
     * @param string $db_table_name
     * @return void
     */
    // @phpstan-ignore-next-line
    public static function filterUserOnlyJoin($builder, $user, $db_table_name)
    {
        $setting = System::filter_multi_user();
        if ($setting == JoinedMultiUserFilterType::NOT_FILTER) {
            return;
        }

        // if login user have FILTER_MULTIUSER_ALL, no filter
        if (\Exment::user()->hasPermission(Permission::FILTER_MULTIUSER_ALL)) {
            return;
        }

        $joinedOrgFilterType = JoinedOrgFilterType::getEnum($setting);

        // First, get users org joined
        $db_table_name_pivot = CustomRelation::getRelationNameByTables(SystemTableName::ORGANIZATION, SystemTableName::USER);
        // @phpstan-ignore-next-line
        $target_users = \DB::table($db_table_name_pivot)->whereIn('parent_id', $user->getOrganizationIdsForQuery($joinedOrgFilterType))
            ->pluck('child_id');

        $target_users = $target_users->merge($user->getUserId())->unique();

        // get only login user's organization user
        $builder->whereIn("$db_table_name.id", $target_users->toArray());
    }

    /**
     * Filtering user. Only join. set by filter_multi_user.
     *
     * @param \Illuminate\Database\Eloquent\Builder $builder
     * @param CustomValue|LoginUser $user
     * @param string $db_table_name
     * @return void
     */
    // @phpstan-ignore-next-line
    public static function filterOrganizationOnlyJoin($builder, $user, $db_table_name)
    {
        $setting = System::filter_multi_user();
        if ($setting == JoinedMultiUserFilterType::NOT_FILTER) {
            return;
        }

        // if login user have FILTER_MULTIUSER_ALL, no filter
        if (\Exment::user()->hasPermission(Permission::FILTER_MULTIUSER_ALL)) {
            return;
        }

        $joinedOrgFilterType = JoinedOrgFilterType::getEnum($setting);

        // get only login user's organization
        // @phpstan-ignore-next-line
        $builder->whereIn("$db_table_name.id", $user->getOrganizationIdsForQuery($joinedOrgFilterType));
    }
}
