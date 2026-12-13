<?php

namespace Exceedone\Exment\Services;

use Carbon\Carbon;
use Exceedone\Exment\Enums\JoinedOrgFilterType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AccountStatusLog;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Services\Guest\GuestSwitches;
use Illuminate\Support\Facades\DB;

/**
 * Stopping an account and bringing it back (ISS00151, stage 1). A person is stopped with all their
 * logins (the password, SSO, LDAP): they cannot sign in nor use the API (AccountGate), their
 * sessions end, their API keys and app passwords stop, their OAuth tokens are revoked. Brought back,
 * they may sign in again (the keys are not brought back: they make new ones).
 *
 * The last system administrator who is not stopped is never stopped (a site is never locked out).
 */
class AccountSuspensions
{
    /** @var bool|null whether login_users has the columns (the migration ran) */
    protected static $columns = null;

    /**
     * Forget whether the columns are there: the database was replaced (a restore) or is being
     * migrated in this process.
     */
    public static function forgetColumns(): void
    {
        static::$columns = null;
    }

    public static function columnsExist(): bool
    {
        if (static::$columns === null) {
            try {
                // the columns of login_users are read once for the request (GuestPolicy asks too)
                static::$columns = hasColumn('login_users', 'suspended_at');
            } catch (\Throwable $e) {
                static::$columns = false;
            }
        }
        return static::$columns;
    }

    /**
     * Whether the person of a login is stopped: any of their logins (a login made later by SSO,
     * LDAP or OAuth takes it too: inheritPerson).
     */
    public static function isSuspended(LoginUser $login): bool
    {
        if (!static::columnsExist()) {
            return false;
        }
        if (isset($login->suspended_at)) {
            return true;
        }
        return isset($login->base_user_id)
            && LoginUser::query()->where('base_user_id', $login->base_user_id)->whereNotNull('suspended_at')->exists();
    }

    /**
     * A login made for a person who is stopped: stopped too.
     */
    public static function inheritPerson(LoginUser $login): void
    {
        if (!static::columnsExist() || !isset($login->base_user_id)) {
            return;
        }
        /** @var LoginUser|null $stopped */
        $stopped = LoginUser::query()->where('base_user_id', $login->base_user_id)->whereNotNull('suspended_at')->orderBy('id')->first();
        if (isset($stopped)) {
            $login->suspended_at = $stopped->suspended_at;
            $login->suspended_reason = $stopped->suspended_reason;
            $login->suspended_by = $stopped->suspended_by;
        }
    }

    /**
     * Whether a login is a system administrator for the pages: in the setting of the system
     * administrators, or given the permission "system" by a role group (the pages of the
     * settings open to both: Auth\Permission). Both may bring a stopped account back, so both
     * count for the last one (administratorIds).
     */
    public static function isAdministratorLogin(LoginUser $login): bool
    {
        if ($login->isAdministrator()) {
            return true;
        }
        if (GuestPolicy::is($login)) {
            return false;
        }
        // the permissions of a request are those of the login user: another login is looked up
        $current = \Exment::user();
        if (!($current instanceof LoginUser) || intval($current->id) !== intval($login->id)) {
            return in_array(intval($login->base_user_id), static::administratorIds(), true);
        }
        foreach ($login->allPermissions() as $permission) {
            if (strval($permission->getRoleType()) === RoleType::SYSTEM && array_key_exists(Permission::SYSTEM, (array)$permission->getPermissionDetails())) {
                return true;
            }
        }
        return false;
    }

    /**
     * The people with the permission of the system administrators: the setting of the system
     * administrators, and the members of the role groups with the permission "system" (the users,
     * and the users of the organizations in them).
     *
     * @return array<int, int> base user ids
     */
    public static function administratorIds(): array
    {
        $ids = array_map('intval', (array)(System::system_admin_users() ?? []));
        // the same rule as the permissions of a request (and the IT audit report): the role groups
        // of the user and of the organizations around the user's (the site's setting of how the
        // organizations join, so a group given to an upper organization reaches the ones under it)
        $permissionOn = boolval(System::permission_available());
        $enum = JoinedOrgFilterType::getEnum(System::org_joined_type_role_group(), JoinedOrgFilterType::ALL);
        $people = LoginUser::query()->distinct()->pluck('base_user_id')->map(fn ($id) => intval($id))->filter()->all();
        foreach ($people as $userId) {
            if (in_array($userId, $ids, true)) {
                continue;
            }
            if (!$permissionOn) {
                // without the permissions, every user may do everything
                $ids[] = $userId;
                continue;
            }
            $orgIds = AuthUserOrgHelper::getOrganizationIdsForQuery($enum, $userId);
            foreach (RoleGroup::getHasPermissionRoleGroup($userId, $orgIds) as $group) {
                foreach ($group->role_group_permissions as $permission) {
                    if (strval($permission->role_group_permission_type) === RoleType::SYSTEM
                        && in_array(Permission::SYSTEM, (array)($permission->permissions ?? []), true)) {
                        $ids[] = $userId;
                        continue 3;
                    }
                }
            }
        }
        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Stop a person (all their logins). $byUserId null: the nightly job.
     *
     * @throws \InvalidArgumentException the last system administrator, oneself, or no reason
     */
    public static function suspend(LoginUser $login, string $reason, ?int $byUserId = null): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \InvalidArgumentException(strval(exmtrans('account_inactivity.reason_required')));
        }
        $userId = intval($login->base_user_id);
        if (isset($byUserId) && $byUserId === $userId) {
            throw new \InvalidArgumentException(strval(exmtrans('account_inactivity.not_yourself')));
        }
        if (static::isLastAdministrator($userId)) {
            throw new \InvalidArgumentException(strval(exmtrans('account_inactivity.last_administrator')));
        }
        DB::transaction(function () use ($login, $reason, $byUserId, $userId) {
            foreach (LoginUser::query()->where('base_user_id', $userId)->get() as $each) {
                /** @var LoginUser $each */
                $each->suspended_at = Carbon::now();
                $each->suspended_reason = mb_substr($reason, 0, 500);
                $each->suspended_by = $byUserId;
                $each->save();
                GuestSwitches::endSessions($each);
                // the browsers remembered for the 2-step verification
                \Exceedone\Exment\Services\Auth2factor\RememberedDevices::forgetLogin(intval($each->id));
            }
            UserApiKeys::revokeAllOfUser($userId, $byUserId);
            GuestPolicy::revokeOAuthTokens($userId);
            static::write($login, AccountStatusLog::SUSPENDED, $reason, $byUserId);
        });
    }

    /**
     * Bring a person back: they may sign in again.
     *
     * @throws \InvalidArgumentException no reason
     */
    public static function restore(LoginUser $login, string $reason, ?int $byUserId = null): void
    {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException(strval(exmtrans('account_inactivity.reason_required')));
        }
        $userId = intval($login->base_user_id);
        DB::transaction(function () use ($login, $reason, $byUserId, $userId) {
            LoginUser::query()->where('base_user_id', $userId)->update([
                'suspended_at' => null,
                'suspended_reason' => null,
                'suspended_by' => null,
                // counted again from now
                'inactivity_warned_at' => null,
            ]);
            static::write($login, AccountStatusLog::RESTORED, trim($reason), $byUserId);
        });
    }

    /** Whether the person is a system administrator and no other one may come in. */
    public static function isLastAdministrator(int $userId): bool
    {
        // by the permission of the system (the setting and the role groups), not the setting only
        $admins = static::administratorIds();
        if (!in_array($userId, $admins, true)) {
            return false;
        }
        $others = array_values(array_diff($admins, [$userId]));
        if (count($others) === 0) {
            return true;
        }
        // another one who may come in: not stopped (a person is stopped by any of their logins)
        $stopped = LoginUser::query()->whereIn('base_user_id', $others)->whereNotNull('suspended_at')->pluck('base_user_id')->map(fn ($id) => intval($id))->all();
        $active = LoginUser::query()->whereIn('base_user_id', array_values(array_diff($others, $stopped)))->exists();
        return !$active;
    }

    /** A record of what was done. */
    public static function write(LoginUser $login, string $action, ?string $reason, ?int $byUserId): AccountStatusLog
    {
        /** @var AccountStatusLog $log */
        $log = AccountStatusLog::query()->create([
            'login_user_id' => $login->id,
            'base_user_id' => intval($login->base_user_id),
            'action' => $action,
            'reason' => isset($reason) && $reason !== '' ? mb_substr($reason, 0, 500) : null,
            'by_user_id' => $byUserId,
            'created_at' => Carbon::now(),
        ]);
        return $log;
    }

    /** For the tests: the columns read again. */
    public static function reset(): void
    {
        static::$columns = null;
    }
}
