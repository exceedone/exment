<?php

namespace Exceedone\Exment\Services\Guest;

use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Illuminate\Support\Facades\Schema;

/**
 * Guests (ISS02980): people from outside who see only what is given to them by name.
 *
 * The policy, in one place (the guards call it; they do not decide by themselves):
 * - "everyone" does not reach a guest: the options "all users may view / edit / access" of a
 *   table, "all users" of a plugin, the system dashboards
 * - a guest never has a system permission and is never a system administrator
 * - a guest sees, of the users, only those in the same place (themselves, who invited them, and
 *   what an application adds for its places: a project, a room, a workspace, visibleUsersFor())
 * - the users who may see "everything of a table" (a table for all users) are the users, not the
 *   guests
 * - a guest cannot sign in while the feature is off or after the guest's end date
 *
 * A guest is a login with login_users.user_type = guest (part 1 makes no guest by itself: the
 * invitations come in part 2, the switch between a guest and a user in part 3).
 */
class GuestPolicy
{
    public const FEATURE = 'guest';

    public const USER = 'user';
    public const GUEST = 'guest';

    /** @var array<string, \Closure> the users an application lets a guest see (key => fn(LoginUser): int[]) */
    protected static $visibleUsers = [];

    /**
     * Whether the login (default: the one of the request) is a guest.
     *
     * @param LoginUser|null $user
     */
    public static function is($user = null): bool
    {
        $user = $user ?? \Exment::user();
        if (!($user instanceof LoginUser)) {
            return false;
        }
        if (strval($user->getAttribute('user_type') ?? static::USER) === static::GUEST) {
            return true;
        }
        // a guest is a person: any login of the person (a login made later by SSO, LDAP or OAuth
        // is a guest too, AccountGate refuses it as the rules say)
        return static::columnExists() && isset($user->base_user_id)
            && in_array(intval($user->base_user_id), static::guestUserIds(), true);
    }

    /**
     * A login made for a person (by SSO, LDAP, OAuth): it takes what the person is (a guest).
     */
    public static function inheritPerson(LoginUser $login): void
    {
        if (!static::columnExists() || !isset($login->base_user_id)) {
            return;
        }
        if (LoginUser::query()->where('base_user_id', $login->base_user_id)->where('user_type', static::GUEST)->exists()) {
            $login->user_type = static::GUEST;
        }
    }

    /**
     * Whether the guests are on (Feature management).
     */
    public static function enabled(): bool
    {
        return Features::allowed(static::FEATURE);
    }

    public static function profileOf(LoginUser $user): ?GuestProfile
    {
        if (!static::tableExists()) {
            return null;
        }
        // the profile of the login, else of the person (a login made later by SSO or LDAP)
        return GuestProfile::query()->where('login_user_id', $user->id)->first()
            ?? GuestProfile::query()->where('base_user_id', $user->base_user_id)->orderBy('id')->first();
    }

    /**
     * Whether a guest may use Exment now: the feature is on and the guest's end date has not come.
     * A user (not a guest) always may.
     */
    public static function mayEnter(LoginUser $user): bool
    {
        if (!static::is($user)) {
            return true;
        }
        if (!static::enabled()) {
            return false;
        }
        // a password of Exment only, not SSO nor LDAP (ISS02980, part 4)
        if (!GuestRules::loginAllowed($user)) {
            return false;
        }
        $profile = static::profileOf($user);
        return !isset($profile) || !$profile->isExpired();
    }

    /**
     * The rows of the users who are guests (to keep them out of "all users").
     *
     * @return array<int, int>
     */
    public static function guestUserIds(): array
    {
        if (!static::columnExists()) {
            return [];
        }
        return System::requestSession('guest_user_ids', function () {
            return LoginUser::query()->where('user_type', static::GUEST)->pluck('base_user_id')
                ->filter()->map(function ($id) {
                    return intval($id);
                })->unique()->values()->all();
        });
    }

    public static function hasGuests(): bool
    {
        return count(static::guestUserIds()) > 0;
    }

    /**
     * The users (rows of the users) a guest may see: themselves, who invited them, and what the
     * applications add. For a user (not a guest): null, no limit.
     *
     * @param LoginUser|null $user
     * @return array<int, int>|null
     */
    public static function visibleUserIds($user = null): ?array
    {
        $user = $user ?? \Exment::user();
        if (!static::is($user)) {
            return null;
        }
        /** @var LoginUser $user */
        $ids = [intval($user->base_user_id)];
        $profile = static::profileOf($user);
        if (isset($profile, $profile->invited_by)) {
            $ids[] = intval($profile->invited_by);
        }
        foreach (static::$visibleUsers as $key => $callback) {
            try {
                foreach ((array)$callback($user) as $id) {
                    $ids[] = intval($id);
                }
            } catch (\Throwable $e) {
                \Log::warning('[Exment] the users a guest sees, from ' . $key . ': ' . $e->getMessage());
            }
        }
        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * The organizations a guest may see: those the guest belongs to (none, as a rule). For a user
     * (not a guest): null, no limit. Without it a guest could list every organization, and the
     * structure of the company with them.
     *
     * @param LoginUser|null $user
     * @return array<int, int>|null
     */
    public static function visibleOrganizationIds($user = null): ?array
    {
        $user = $user ?? \Exment::user();
        if (!static::is($user)) {
            return null;
        }
        /** @var LoginUser $user */
        $pivot = \Exceedone\Exment\Model\CustomRelation::getRelationNameByTables(\Exceedone\Exment\Enums\SystemTableName::ORGANIZATION, \Exceedone\Exment\Enums\SystemTableName::USER);
        if (!is_string($pivot) || !Schema::hasTable($pivot)) {
            return [];
        }
        return \DB::table($pivot)->where('child_id', $user->base_user_id)->pluck('parent_id')->map(fn ($id) => intval($id))->all();
    }

    /**
     * Whether the API (an OAuth access token, an API key, a plugin's API, the web API of the
     * pages) refuses the user now: a guest who may not enter (the guests off, the end date passed,
     * a login of SSO or LDAP). A token got while the guest could enter stops working.
     *
     * @param mixed $user
     */
    public static function refusesApi($user = null): bool
    {
        // every door asks Services\AccountGate (a stopped account too, ISS00151)
        return \Exceedone\Exment\Services\AccountGate::refusesApi($user);
    }

    /**
     * Revoke the OAuth tokens (access and refresh) of the logins of a person: a guest who ends, a
     * user who becomes a guest. Returns how many access tokens were revoked.
     */
    public static function revokeOAuthTokens(int $baseUserId): int
    {
        if (!Schema::hasTable('oauth_access_tokens')) {
            return 0;
        }
        $logins = LoginUser::query()->where('base_user_id', $baseUserId)->pluck('id')->map(fn ($id) => strval($id))->all();
        if (count($logins) === 0) {
            return 0;
        }
        $tokens = \DB::table('oauth_access_tokens')->whereIn('user_id', $logins)->where('revoked', false)->pluck('id')->all();
        if (count($tokens) === 0) {
            return 0;
        }
        \DB::table('oauth_access_tokens')->whereIn('id', $tokens)->update(['revoked' => true]);
        if (Schema::hasTable('oauth_refresh_tokens')) {
            \DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokens)->update(['revoked' => true]);
        }
        return count($tokens);
    }

    /**
     * An application (a plugin) adds the users a guest sees in its places: the members of the
     * guest's projects, rooms, workspaces...
     *
     * @param \Closure $callback fn(LoginUser $guest): int[] the rows of the users
     */
    public static function visibleUsersFor(string $key, \Closure $callback): void
    {
        static::$visibleUsers[$key] = $callback;
    }

    public static function forgetVisibleUsers(?string $key = null): void
    {
        if (isset($key)) {
            unset(static::$visibleUsers[$key]);
            return;
        }
        static::$visibleUsers = [];
    }

    public static function columnExists(): bool
    {
        return System::requestSession('guest_column_exists', function () {
            // the tables and the columns of login_users read once for the request (the boot and
            // AccountSuspensions ask too)
            return hasTable('login_users') && hasColumn('login_users', 'user_type');
        });
    }

    public static function tableExists(): bool
    {
        return System::requestSession('guest_table_exists', function () {
            return Schema::hasTable('guest_profiles');
        });
    }
}
