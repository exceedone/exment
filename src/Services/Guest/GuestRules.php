<?php

namespace Exceedone\Exment\Services\Guest;

use Carbon\Carbon;
use Exceedone\Exment\Model\GuestInvitation;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;

/**
 * The rules of the guests (ISS02980, part 4), set by the system administrators on the guests page
 * (System::guest_policy):
 * - the mail domains a guest may have (allowed: only those, when any; denied: never those)
 * - how many guests at most: the guests are not counted as users; at most as many as the users by
 *   default, a number when one is set, and never more than exment.guest_max (a plan of the SaaS)
 * - two factors required for a guest (on by default): a guest signs in with the code sent by mail
 *   even when the site does not ask it of the users
 * A guest signs in only with a password of Exment (not SSO nor LDAP: the people outside are not in
 * the directory of the company).
 */
class GuestRules
{
    /** the days without a sign-in after which a guest ends, by default (decided: 90) */
    public const IDLE_DAYS = 90;

    /**
     * @return array{allowed_domains: array<int, string>, denied_domains: array<int, string>, max_guests: int|null, require_2factor: bool, idle_days: int}
     */
    public static function get(): array
    {
        // a json setting comes back as an object
        $value = json_decode(strval(json_encode(System::guest_policy())), true);
        $value = is_array($value) ? $value : [];
        $max = $value['max_guests'] ?? null;
        return [
            'allowed_domains' => static::domains($value['allowed_domains'] ?? []),
            'denied_domains' => static::domains($value['denied_domains'] ?? []),
            'max_guests' => is_numeric($max) && intval($max) > 0 ? intval($max) : null,
            'require_2factor' => boolval($value['require_2factor'] ?? true),
            // the days without a sign-in after which a guest ends (0: never)
            'idle_days' => is_numeric($value['idle_days'] ?? null) ? max(0, intval($value['idle_days'])) : static::IDLE_DAYS,
        ];
    }

    /**
     * @param array<string, mixed> $values allowed_domains / denied_domains (text, one a line, or a list), max_guests, require_2factor
     */
    public static function save(array $values): void
    {
        // a key not given keeps what is stored (a form or an API that does not send it changes nothing)
        $current = static::get();
        $values += $current;
        $max = $values['max_guests'] ?? null;
        System::guest_policy([
            'allowed_domains' => static::domains($values['allowed_domains']),
            'denied_domains' => static::domains($values['denied_domains']),
            'max_guests' => is_numeric($max) && intval($max) > 0 ? intval($max) : null,
            'require_2factor' => boolval($values['require_2factor']),
            'idle_days' => is_numeric($values['idle_days'] ?? null) ? max(0, intval($values['idle_days'])) : static::IDLE_DAYS,
        ]);
        System::clearCache();
        System::clearRequestSession();
    }

    /**
     * The domains of a text (one a line, or separated by commas or spaces) or of a list, cleaned.
     *
     * @param mixed $value
     * @return array<int, string>
     */
    public static function domains($value): array
    {
        $parts = is_array($value) ? $value : (preg_split('/[\s,;]+/', strval($value)) ?: []);
        $out = [];
        foreach ($parts as $part) {
            $part = strtolower(trim(strval($part)));
            $part = ltrim($part, '@.');
            if ($part !== '' && preg_match('/^[a-z0-9.-]+$/', $part) === 1) {
                $out[$part] = $part;
            }
        }
        return array_values($out);
    }

    /**
     * Whether a domain is one of a list (the domain itself, or a domain under one: a.example.com under example.com).
     *
     * @param array<int, string> $list
     */
    protected static function inList(string $domain, array $list): bool
    {
        foreach ($list as $item) {
            if ($domain === $item || str_ends_with($domain, '.' . $item)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Why a mail address may not be a guest (null: it may).
     */
    public static function domainRefusal(string $email): ?string
    {
        $at = strrpos($email, '@');
        $domain = $at === false ? '' : strtolower(substr($email, $at + 1));
        $rules = static::get();
        if ($domain === '' || static::inList($domain, $rules['denied_domains'])
            || (count($rules['allowed_domains']) > 0 && !static::inList($domain, $rules['allowed_domains']))) {
            return strval(exmtrans('guest.rules.domain_refused', ['domain' => $domain]));
        }
        return null;
    }

    /** the guests who may sign in now (not ended) */
    public static function activeGuests(): int
    {
        if (!GuestPolicy::tableExists()) {
            return 0;
        }
        return GuestProfile::query()->where(function ($query) {
            $query->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now());
        })->distinct()->count('base_user_id');
    }

    /** the invitations still waiting (each may become a guest) */
    public static function waitingInvitations(): int
    {
        // not the links to choose a password: those are guests already
        return GuestInvitation::query()->whereNull('accepted_at')->whereNull('revoked_at')->whereNull('for_user_id')->where('expires_at', '>', Carbon::now())->count();
    }

    /** the users who are not guests (the number the guests are measured against by default) */
    public static function userCount(): int
    {
        $model = getModelName(\Exceedone\Exment\Enums\SystemTableName::USER);
        $guests = GuestPolicy::guestUserIds();
        $query = $model::query()->withoutGlobalScopes();
        if (count($guests) > 0) {
            $query->whereNotIn('id', $guests);
        }
        return intval($query->count());
    }

    /** how many guests at most now */
    public static function maxGuests(): int
    {
        $max = static::get()['max_guests'] ?? static::userCount();
        $plan = config('exment.guest_max');
        if (is_numeric($plan) && intval($plan) >= 0) {
            $max = min($max, intval($plan));
        }
        return max(0, intval($max));
    }

    /**
     * Why one more guest may not be added (null: it may). $waiting: the invitations waiting count
     * too (an invitation is a guest to come).
     */
    public static function limitRefusal(bool $waiting = true): ?string
    {
        $count = static::activeGuests() + ($waiting ? static::waitingInvitations() : 0);
        $max = static::maxGuests();
        if ($count >= $max) {
            return strval(exmtrans('guest.rules.limit_reached', ['max' => $max]));
        }
        return null;
    }

    /** whether the guest must pass two factors (the rule, and a guest) */
    public static function requires2factor(?LoginUser $login): bool
    {
        return isset($login) && GuestPolicy::is($login) && static::get()['require_2factor'];
    }

    /** a guest signs in only with a password of Exment */
    public static function loginAllowed(LoginUser $login): bool
    {
        return !GuestPolicy::is($login) || is_nullorempty($login->login_provider);
    }
}
