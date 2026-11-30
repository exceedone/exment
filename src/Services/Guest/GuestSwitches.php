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
    public const TRANSFER = 'transfer';

    /**
     * What a user has that is taken off, kept or given to another user, with the ways each may
     * take (the first one is the default: the safer side).
     * - workflows: the steps of the workflows waiting for the user (taken off: nobody of them; given:
     *   the user chosen does them)
     * - own_items: their own dashboards and views (kept, or given to the user chosen)
     */
    public const CHOICES = [
        'role_groups' => [self::TAKE_OFF, self::KEEP],
        'organizations' => [self::TAKE_OFF, self::KEEP],
        'share_links' => [self::TAKE_OFF, self::KEEP],
        'workflows' => [self::TAKE_OFF, self::KEEP, self::TRANSFER],
        'own_items' => [self::KEEP, self::TRANSFER],
        // the notifications that name the user as a target (taken off: not told any more)
        'notify_targets' => [self::TAKE_OFF, self::KEEP, self::TRANSFER],
        // the data in charge: the records whose user columns name the user (kept, or given)
        'assigned_data' => [self::KEEP, self::TRANSFER],
    ];

    /**
     * What a user has, to look at before they become a guest.
     *
     * @return array{role_groups: array<int, string>, organizations: array<int, string>, api_keys: array<int, string>, share_links: int, workflows: int, own_items: int, notify_targets: int, assigned_data: int}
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
            'workflows' => static::workflowsQuery($userId)->count(),
            'own_items' => static::ownDashboardsQuery($userId)->count() + static::ownViewsQuery($userId)->count(),
            'notify_targets' => count(static::notifiesNaming($userId)),
            'assigned_data' => GuestAssignments::count($userId),
        ];
    }

    /**
     * Make a user a guest.
     *
     * @param array<string, string> $choices kind (CHOICES) => one of its ways (the first when not given or not one of them)
     * @param int|null $transferTo the user (a row of the users) given what is TRANSFER
     */
    public static function toGuest(LoginUser $login, string $reason, ?Carbon $until, array $choices, ?string $company = null, ?int $byUserId = null, ?int $transferTo = null): GuestSwitch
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
        // the rules of the guests: the domain, how many (ISS02980, part 4)
        $email = strval(optional($login->base_user)->getValue('email'));
        // signed in only by SSO or LDAP: a link to choose a password is sent, so a mail address is needed
        $withoutPassword = static::withoutPassword($userId);
        if ($withoutPassword && !str_contains($email, '@')) {
            throw new \InvalidArgumentException(strval(exmtrans('guest.switch.no_mail_for_password')));
        }
        $refusal = GuestRules::domainRefusal($email) ?? GuestRules::limitRefusal();
        if (isset($refusal)) {
            throw new \InvalidArgumentException($refusal);
        }
        $choice = function (string $kind) use ($choices) {
            $ways = static::CHOICES[$kind];
            return in_array($choices[$kind] ?? null, $ways, true) ? strval($choices[$kind]) : $ways[0];
        };
        $transfer = count(array_filter(array_keys(static::CHOICES), fn ($kind) => $choice(strval($kind)) === self::TRANSFER)) > 0;
        if ($transfer) {
            static::assertTransferTo($transferTo, $userId);
        }
        // the end date decided by default: 90 days
        $until = $until ?? Carbon::now()->addDays(GuestInvitations::GUEST_DAYS)->endOfDay();

        $switch = DB::transaction(function () use ($login, $reason, $until, $company, $byUserId, $userId, $choice, $transferTo, $withoutPassword) {
            $changes = ['choices' => [], 'transfer_to' => $transferTo, 'password_link' => $withoutPassword];
            foreach (array_keys(static::CHOICES) as $kind) {
                $changes['choices'][$kind] = $choice(strval($kind));
            }

            // the steps of the workflows waiting for the user
            $changes['workflows'] = static::workflowsQuery($userId)->count();
            if ($changes['workflows'] > 0 && $choice('workflows') === self::TAKE_OFF) {
                static::workflowsQuery($userId)->delete();
            } elseif ($changes['workflows'] > 0 && $choice('workflows') === self::TRANSFER) {
                static::workflowsQuery($userId)->update(['related_id' => strval($transferTo)]);
            }
            // the notifications that name the user
            $notifies = static::notifiesNaming($userId);
            $changes['notify_targets'] = count($notifies);
            if (count($notifies) > 0 && $choice('notify_targets') !== self::KEEP) {
                foreach ($notifies as $notify) {
                    static::replaceNotifyTarget($notify, $userId, $choice('notify_targets') === self::TRANSFER ? $transferTo : null);
                }
            }
            // the data in charge
            $changes['assigned_data'] = $choice('assigned_data') === self::TRANSFER && isset($transferTo)
                ? GuestAssignments::transfer($userId, $transferTo)
                : GuestAssignments::count($userId);
            // their own dashboards and views
            $changes['own_items'] = static::ownDashboardsQuery($userId)->count() + static::ownViewsQuery($userId)->count();
            if ($changes['own_items'] > 0 && $choice('own_items') === self::TRANSFER) {
                static::ownDashboardsQuery($userId)->update(['created_user_id' => $transferTo]);
                static::ownViewsQuery($userId)->update(['created_user_id' => $transferTo]);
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
        // after the switch is kept: the link to choose a password (a mail that fails does not undo it)
        if ($withoutPassword) {
            try {
                GuestInvitations::invitePassword($userId, $email, $byUserId);
            } catch (\Throwable $e) {
                \Log::error($e);
                throw new \InvalidArgumentException(strval(exmtrans('guest.switch.password_mail_failed')));
            }
        }
        return $switch;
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
            // the links to choose a password as a guest stop
            GuestInvitations::revokeLinksOf($userId);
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

    /**
     * The steps of the workflows waiting for the user by name (the latest state of each record).
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Exceedone\Exment\Model\WorkflowValueAuthority>
     */
    protected static function workflowsQuery(int $userId)
    {
        return \Exceedone\Exment\Model\WorkflowValueAuthority::query()->where('related_type', SystemTableName::USER)
            ->where('related_id', strval($userId))
            ->whereIn('workflow_value_id', \Exceedone\Exment\Model\WorkflowValue::query()->where('latest_flg', 1)->select('id'));
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<\Exceedone\Exment\Model\Dashboard>
     */
    protected static function ownDashboardsQuery(int $userId)
    {
        return \Exceedone\Exment\Model\Dashboard::query()->where('dashboard_type', \Exceedone\Exment\Enums\DashboardType::USER)
            ->where('created_user_id', $userId);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<\Exceedone\Exment\Model\CustomView>
     */
    protected static function ownViewsQuery(int $userId)
    {
        return \Exceedone\Exment\Model\CustomView::query()->withoutGlobalScopes()->where('view_type', \Exceedone\Exment\Enums\ViewType::USER)
            ->where('created_user_id', $userId);
    }

    /**
     * The notifications that name the user among their fixed users (target_users of a setting).
     *
     * @return array<int, \Exceedone\Exment\Model\Notify>
     */
    protected static function notifiesNaming(int $userId): array
    {
        $found = [];
        foreach (\Exceedone\Exment\Model\Notify::query()->get() as $notify) {
            foreach (static::settingsOf($notify) as $setting) {
                if (in_array(strval($userId), array_map('strval', (array)($setting['target_users'] ?? [])), true)) {
                    $found[] = $notify;
                    break;
                }
            }
        }
        return $found;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function settingsOf(\Exceedone\Exment\Model\Notify $notify): array
    {
        $settings = $notify->action_settings;
        $settings = is_string($settings) ? json_decode($settings, true) : json_decode(strval(json_encode($settings)), true);
        return is_array($settings) ? array_values(array_filter($settings, 'is_array')) : [];
    }

    /**
     * The user taken off the fixed users of a notification, or replaced by another one.
     */
    protected static function replaceNotifyTarget(\Exceedone\Exment\Model\Notify $notify, int $userId, ?int $to): void
    {
        $settings = static::settingsOf($notify);
        foreach ($settings as &$setting) {
            $users = array_map('strval', (array)($setting['target_users'] ?? []));
            if (!in_array(strval($userId), $users, true)) {
                continue;
            }
            $users = array_values(array_filter($users, fn ($id) => $id !== strval($userId)));
            if (isset($to) && !in_array(strval($to), $users, true)) {
                $users[] = strval($to);
            }
            $setting['target_users'] = $users;
        }
        unset($setting);
        $notify->action_settings = $settings;
        $notify->save();
    }

    /**
     * The user given what is transferred: a user (not a guest, not the one switched).
     */
    protected static function assertTransferTo(?int $transferTo, int $userId): void
    {
        $model = getModelName(SystemTableName::USER);
        $ok = isset($transferTo) && $transferTo !== $userId
            && $model::query()->withoutGlobalScopes()->whereKey($transferTo)->exists()
            && !in_array($transferTo, GuestPolicy::guestUserIds(), true);
        if (!$ok) {
            throw new \InvalidArgumentException(strval(exmtrans('guest.switch.transfer_to_required')));
        }
    }

    protected static function assertReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException(strval(exmtrans('guest.switch.reason_required')));
        }
    }

    /**
     * A later end date for a guest (ISS02980): one that has ended is brought back. The reason is
     * required; it is kept with the old and the new end date. The rules of the guests are checked
     * when a guest comes back (the domain, how many). The mail "the end is near" may be sent again.
     */
    public static function extend(LoginUser $login, Carbon $until, string $reason, ?int $byUserId = null): GuestSwitch
    {
        static::assertReason($reason);
        if (!GuestPolicy::is($login)) {
            throw new \InvalidArgumentException(strval(exmtrans('guest.switch.not_guest')));
        }
        $until = $until->copy()->endOfDay();
        if ($until->lessThanOrEqualTo(Carbon::now())) {
            throw new \InvalidArgumentException(strval(exmtrans('guest.extend.past')));
        }
        $userId = intval($login->base_user_id);
        $profile = GuestPolicy::profileOf($login);
        $before = isset($profile) ? $profile->expires_at : null;
        $back = isset($profile) && $profile->isExpired();
        // the rules of now: the domain always, how many when one comes back
        $email = strval(optional($login->base_user)->getValue('email'));
        $refusal = GuestRules::domainRefusal($email) ?? ($back ? GuestRules::limitRefusal(false) : null);
        if (isset($refusal)) {
            throw new \InvalidArgumentException($refusal);
        }
        return DB::transaction(function () use ($login, $until, $reason, $byUserId, $userId, $before, $back) {
            GuestProfile::query()->where('base_user_id', $userId)->update([
                'expires_at' => $until,
                'expiry_warned_at' => null,
            ]);
            return static::write($login, GuestSwitch::EXTEND, $reason, [
                'from' => isset($before) ? $before->toDateTimeString() : null,
                'to' => $until->toDateTimeString(),
                'back' => $back,
            ], $byUserId);
        });
    }

    /**
     * The link to choose a password sent again (a person of SSO or LDAP only: the mail failed, or
     * the link ended): a new link, the old ones stopped. Kept in the records.
     */
    public static function resendPasswordLink(LoginUser $login, ?int $byUserId = null): GuestSwitch
    {
        $userId = intval($login->base_user_id);
        $profile = GuestPolicy::profileOf($login);
        if (!GuestPolicy::is($login) || !isset($profile) || $profile->isExpired() || !static::withoutPassword($userId)) {
            throw new \InvalidArgumentException(strval(exmtrans('guest.password.not_needed')));
        }
        $email = strval(optional($login->base_user)->getValue('email'));
        if (!str_contains($email, '@')) {
            throw new \InvalidArgumentException(strval(exmtrans('guest.switch.no_mail_for_password')));
        }
        try {
            GuestInvitations::invitePassword($userId, $email, $byUserId);
        } catch (\Throwable $e) {
            \Log::error($e);
            throw new \InvalidArgumentException(strval(exmtrans('guest.password.mail_failed')));
        }
        return static::write($login, GuestSwitch::PASSWORD_LINK, '', [], $byUserId);
    }

    /** A guest ended now, kept in the records (GuestInvitations::end). */
    public static function recordEnd(LoginUser $login, ?Carbon $before, ?int $byUserId): GuestSwitch
    {
        return static::write($login, GuestSwitch::END, '', ['from' => isset($before) ? $before->toDateTimeString() : null], $byUserId);
    }

    /** When the end date of a person was last made later (a guest brought back counts from then). */
    public static function lastExtended(int $userId): ?Carbon
    {
        $at = GuestSwitch::query()->where('base_user_id', $userId)->whereIn('direction', [GuestSwitch::EXTEND, GuestSwitch::TO_GUEST])->max('created_at');
        return isset($at) ? Carbon::parse(strval($at)) : null;
    }

    /**
     * Whether a person signs in only by SSO or LDAP (no password of Exment): as a guest they get a
     * link to choose one (a guest signs in only with a password of Exment).
     */
    public static function withoutPassword(int $userId): bool
    {
        return !LoginUser::query()->where('base_user_id', $userId)->whereNull('login_provider')->exists();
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
