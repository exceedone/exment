<?php

namespace Exceedone\Exment\Services\Guest;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\FileShareLink;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\GuestSwitch;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\UserApiKey;
use Exceedone\Exment\Services\LogManagement\PermissionChanges;
use Exceedone\Exment\Services\UserApiKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A user becomes a guest, or a guest a user (ISS02980, part 3), by a system administrator, with a
 * reason. Each switch is written in guest_switches (who, when, which way, why, what was taken off
 * or kept), and the role groups changed in the history of the permissions.
 *
 * A user becomes a guest (a person who left and now works on contract):
 * - what the user has is listed first (inventory()): role groups, organizations, API keys and app
 *   passwords, share links of the file server, and, to look at, their dashboards
 * - role groups, organizations and share links: taken off by default, or kept (a guest is still
 *   kept out of "everyone" and of every system permission by GuestPolicy)
 * - always: every API key and app password stopped, every session ended, a guest profile with an
 *   end date
 *
 * A guest becomes a user (a partner who joined the company):
 * - the end date and the limits of a guest are gone; the places they were given stay
 * - the role groups and organizations chosen are given
 * - by default, a new password is asked at the next sign-in
 * - their sessions end too (signed in again, they are a user)
 */
class GuestSwitches
{
    public const TAKE_OFF = 'take_off';
    public const KEEP = 'keep';

    /** the kinds of what a user has that may be kept or taken off */
    public const CHOICES = ['role_groups', 'organizations', 'share_links'];

    /**
     * What a user has, to look at before they become a guest.
     *
     * @return array{role_groups: array<int, string>, organizations: array<int, string>, api_keys: array<int, string>, share_links: int, dashboards: int}
     */
    public static function inventory(LoginUser $login): array
    {
        $userId = intval($login->base_user_id);
        $roleGroups = [];
        foreach (static::roleGroupIds($userId) as $id) {
            /** @var RoleGroup|null $group */
            $group = RoleGroup::query()->find($id);
            $roleGroups[$id] = isset($group) ? strval($group->role_group_view_name ?? $group->role_group_name) : '#' . $id;
        }
        $organizations = [];
        $orgIds = static::organizationIds($userId);
        if (count($orgIds) > 0) {
            $model = getModelName(SystemTableName::ORGANIZATION);
            foreach ($model::query()->withoutGlobalScopes()->whereIn('id', $orgIds)->get() as $org) {
                $organizations[intval($org->id)] = strval($org->getValue('organization_name'));
            }
        }
        $keys = UserApiKey::query()->where('user_id', $userId)->whereNull('revoked_at')->where('expires_at', '>', Carbon::now())
            ->orderBy('id')->get()->mapWithKeys(fn (UserApiKey $key) => [intval($key->id) => strval($key->name)])->all();
        return [
            'role_groups' => $roleGroups,
            'organizations' => $organizations,
            'api_keys' => $keys,
            'share_links' => static::shareLinksQuery($userId)->count(),
            'dashboards' => static::dashboardCount($userId),
        ];
    }

    /**
     * Make a user a guest.
     *
     * @param array<string, string> $choices kind (CHOICES) => TAKE_OFF or KEEP (TAKE_OFF when not given)
     */
    public static function toGuest(LoginUser $login, string $reason, ?Carbon $until, array $choices, ?string $company = null, ?int $byUserId = null): GuestSwitch
    {
        static::assertReason($reason);
        if (GuestPolicy::is($login)) {
            throw new \InvalidArgumentException(strval(exmtrans('guest.switch.already_guest')));
        }
        if (isset($byUserId) && intval($login->base_user_id) === $byUserId) {
            throw new \InvalidArgumentException(strval(exmtrans('guest.switch.not_yourself')));
        }
        // a system administrator is not made a guest: take them out of the system administrators
        // first (some places read that setting, not the type of the login)
        if (static::isSystemAdministrator(intval($login->base_user_id))) {
            throw new \InvalidArgumentException(strval(exmtrans('guest.switch.admin_first')));
        }
        $userId = intval($login->base_user_id);
        $choice = fn (string $kind) => ($choices[$kind] ?? self::TAKE_OFF) === self::KEEP ? self::KEEP : self::TAKE_OFF;

        return DB::transaction(function () use ($login, $reason, $until, $company, $byUserId, $userId, $choice) {
            $changes = ['choices' => []];
            foreach (static::CHOICES as $kind) {
                $changes['choices'][$kind] = $choice($kind);
            }

            $groupIds = static::roleGroupIds($userId);
            $changes['role_groups'] = $groupIds;
            if ($choice('role_groups') === self::TAKE_OFF && count($groupIds) > 0) {
                PermissionChanges::around($groupIds, function () use ($userId) {
                    RoleGroupUserOrganization::query()->where('role_group_user_org_type', SystemTableName::USER)
                        ->where('role_group_target_id', $userId)->delete();
                }, 'guest_switch');
            }

            $orgIds = static::organizationIds($userId);
            $changes['organizations'] = $orgIds;
            if ($choice('organizations') === self::TAKE_OFF && count($orgIds) > 0) {
                DB::table(static::organizationPivot())->where('child_id', $userId)->delete();
            }

            $changes['share_links'] = static::shareLinksQuery($userId)->count();
            if ($choice('share_links') === self::TAKE_OFF && $changes['share_links'] > 0) {
                static::shareLinksQuery($userId)->update(['revoked_at' => Carbon::now(), 'revoked_user_id' => $byUserId]);
            }

            // always: the keys and app passwords stopped, the sessions ended
            $changes['api_keys'] = UserApiKeys::revokeAllOfUser($userId, $byUserId);
            // the OAuth tokens (access, refresh) too: a token got as a user stops
            $changes['oauth_tokens'] = GuestPolicy::revokeOAuthTokens($userId);

            // every login of the person (the password, SSO, LDAP): a guest, signed out
            $changes['logins'] = [];
            foreach (static::loginsOf($userId) as $each) {
                $each->user_type = GuestPolicy::GUEST;
                $each->save();
                static::endSessions($each);
                GuestProfile::query()->updateOrCreate(['login_user_id' => $each->id], [
                    'base_user_id' => $userId,
                    'expires_at' => $until,
                    'invited_by' => $byUserId,
                    'company' => isset($company) && trim($company) !== '' ? mb_substr(trim($company), 0, 256) : null,
                    'purpose' => $reason,
                ]);
                $changes['logins'][] = intval($each->id);
            }
            $login->refresh();
            GuestPolicy::forgetVisibleUsers();
            // the permissions kept for the requests (role groups, organizations) read again
            \Exceedone\Exment\Model\System::clearCache();
            return static::write($login, GuestSwitch::TO_GUEST, $reason, $changes, $byUserId);
        });
    }

    /**
     * Make a guest a user.
     *
     * @param array<int, int> $roleGroupIds the role groups to give
     * @param array<int, int> $organizationIds the organizations to join
     */
    public static function toUser(LoginUser $login, string $reason, array $roleGroupIds, array $organizationIds, bool $newPassword = true, ?int $byUserId = null): GuestSwitch
    {
        static::assertReason($reason);
        if (!GuestPolicy::is($login)) {
            throw new \InvalidArgumentException(strval(exmtrans('guest.switch.not_guest')));
        }
        $userId = intval($login->base_user_id);
        $roleGroupIds = array_values(array_unique(array_map('intval', array_filter($roleGroupIds))));
        $organizationIds = array_values(array_unique(array_map('intval', array_filter($organizationIds))));

        return DB::transaction(function () use ($login, $reason, $roleGroupIds, $organizationIds, $newPassword, $byUserId, $userId) {
            $profile = GuestPolicy::profileOf($login);
            $changes = [
                'guest' => isset($profile) ? [
                    'expires_at' => isset($profile->expires_at) ? $profile->expires_at->toDateTimeString() : null,
                    'invited_by' => $profile->invited_by,
                    'company' => $profile->company,
                ] : null,
                'role_groups' => [],
                'organizations' => [],
                'new_password' => $newPassword,
            ];

            $groups = RoleGroup::query()->whereIn('id', $roleGroupIds)->pluck('id')->map(fn ($id) => intval($id))->all();
            if (count($groups) > 0) {
                PermissionChanges::around($groups, function () use ($groups, $userId) {
                    foreach ($groups as $groupId) {
                        $exists = RoleGroupUserOrganization::query()->where('role_group_id', $groupId)
                            ->where('role_group_user_org_type', SystemTableName::USER)->where('role_group_target_id', $userId)->exists();
                        if (!$exists) {
                            $member = new RoleGroupUserOrganization();
                            $member->role_group_id = $groupId;
                            $member->role_group_user_org_type = SystemTableName::USER;
                            $member->role_group_target_id = $userId;
                            $member->save();
                        }
                    }
                }, 'guest_switch');
            }
            $changes['role_groups'] = $groups;

            if (count($organizationIds) > 0) {
                $model = getModelName(SystemTableName::ORGANIZATION);
                $orgs = $model::query()->withoutGlobalScopes()->whereIn('id', $organizationIds)->pluck('id')->map(fn ($id) => intval($id))->all();
                $pivot = static::organizationPivot();
                $already = DB::table($pivot)->where('child_id', $userId)->pluck('parent_id')->map(fn ($id) => intval($id))->all();
                foreach (array_diff($orgs, $already) as $orgId) {
                    DB::table($pivot)->insert(['parent_id' => $orgId, 'child_id' => $userId]);
                }
                $changes['organizations'] = $orgs;
            }

            // every login of the person: a user, signed out (signed in again, a user)
            $changes['logins'] = [];
            foreach (static::loginsOf($userId) as $each) {
                GuestProfile::query()->where('login_user_id', $each->id)->delete();
                $each->user_type = GuestPolicy::USER;
                // a new password at the next sign-in (only the logins with a password of Exment)
                if ($newPassword && !isset($each->login_provider)) {
                    $each->password_reset_flg = 1;
                }
                $each->save();
                static::endSessions($each);
                $changes['logins'][] = intval($each->id);
            }
            $login->refresh();
            GuestPolicy::forgetVisibleUsers();
            // the permissions kept for the requests (role groups, organizations) read again
            \Exceedone\Exment\Model\System::clearCache();
            return static::write($login, GuestSwitch::TO_USER, $reason, $changes, $byUserId);
        });
    }

    /** whether the user is one of the system administrators (the setting system_admin_users) */
    public static function isSystemAdministrator(int $userId): bool
    {
        $admins = \Exceedone\Exment\Model\System::system_admin_users();
        return in_array($userId, array_map('intval', (array)($admins ?? [])), true);
    }

    /**
     * The sessions signed in before now end at their next request (Middleware\Authenticate), and
     * a "remember me" cookie no longer signs in.
     */
    public static function endSessions(LoginUser $login): void
    {
        $login->sessions_valid_from = Carbon::now();
        $login->setRememberToken(Str::random(60));
        $login->save();
    }

    /**
     * Whether a session signed in at $signedInAt (a Unix time, null: not known) may go on.
     */
    public static function sessionValid(LoginUser $login, ?int $signedInAt): bool
    {
        $from = $login->sessions_valid_from ?? null;
        if (!isset($from)) {
            return true;
        }
        $from = $from instanceof Carbon ? $from : Carbon::parse(strval($from));
        return isset($signedInAt) && $signedInAt >= $from->getTimestamp();
    }

    /**
     * The logins of a person (a user may sign in with a password and with SSO).
     *
     * @return \Illuminate\Support\Collection<int, LoginUser>
     */
    protected static function loginsOf(int $userId)
    {
        return LoginUser::query()->where('base_user_id', $userId)->orderBy('id')->get();
    }

    /**
     * @return array<int, int>
     */
    protected static function roleGroupIds(int $userId): array
    {
        return RoleGroupUserOrganization::query()->where('role_group_user_org_type', SystemTableName::USER)
            ->where('role_group_target_id', $userId)->distinct()->pluck('role_group_id')->map(fn ($id) => intval($id))->all();
    }

    /**
     * @return array<int, int>
     */
    protected static function organizationIds(int $userId): array
    {
        return DB::table(static::organizationPivot())->where('child_id', $userId)->pluck('parent_id')->map(fn ($id) => intval($id))->all();
    }

    protected static function organizationPivot(): string
    {
        return strval(CustomRelation::getRelationNameByTables(SystemTableName::ORGANIZATION, SystemTableName::USER));
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<FileShareLink>
     */
    protected static function shareLinksQuery(int $userId)
    {
        return FileShareLink::query()->where('created_user_id', $userId)->whereNull('revoked_at')
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now());
            });
    }

    protected static function dashboardCount(int $userId): int
    {
        try {
            return \Exceedone\Exment\Model\Dashboard::query()->where('dashboard_type', \Exceedone\Exment\Enums\DashboardType::USER)
                ->where('created_user_id', $userId)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    protected static function assertReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException(strval(exmtrans('guest.switch.reason_required')));
        }
    }

    /**
     * @param array<string, mixed> $changes
     */
    protected static function write(LoginUser $login, string $direction, string $reason, array $changes, ?int $byUserId): GuestSwitch
    {
        /** @var GuestSwitch $switch */
        $switch = GuestSwitch::query()->create([
            'login_user_id' => $login->id,
            'base_user_id' => intval($login->base_user_id),
            'direction' => $direction,
            'reason' => mb_substr(trim($reason), 0, 2000),
            'changes' => $changes,
            'switched_user_id' => $byUserId,
        ]);
        return $switch;
    }
}
