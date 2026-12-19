<?php

namespace Exceedone\Exment\Services\Guest;

use Carbon\Carbon;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\LoginLog;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Notifications\MailSender;
use Exceedone\Exment\Services\Storage\ValueKey;

/**
 * The daily care of the guests (ISS02980, part 5), from exment:guest-daily:
 * - WARN_DAYS before a guest's end date, the user who invited them is told by mail (the system
 *   administrators when nobody invited them or that user is gone); once a guest
 * - a guest who has not signed in for the idle days of the rules (90 by default; 0: never) ends
 *   now (their end date becomes today). The days count from the last sign-in, or from when they
 *   became a guest when they never signed in.
 * Nothing while the feature is off.
 */
class GuestDaily
{
    public const WARN_DAYS = 7;

    /**
     * @return array{warned: int, stopped: int}
     */
    public static function run(?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now();
        if (!GuestPolicy::enabled() || !GuestPolicy::tableExists()) {
            return ['warned' => 0, 'stopped' => 0];
        }
        $stopped = static::stopIdle($now);
        $warned = static::warnEnding($now);
        return ['warned' => $warned, 'stopped' => $stopped];
    }

    /** the guests who have not signed in for the idle days: their end is now */
    public static function stopIdle(Carbon $now): int
    {
        $days = GuestRules::get()['idle_days'];
        if ($days <= 0) {
            return 0;
        }
        $limit = $now->copy()->subDays($days);
        $count = 0;
        $profiles = GuestProfile::query()->where('created_at', '<', $limit)->where(function ($query) use ($now) {
            $query->whereNull('expires_at')->orWhere('expires_at', '>', $now);
        })->get();
        foreach ($profiles as $profile) {
            /** @var GuestProfile $profile */
            $last = static::lastSignIn(intval($profile->base_user_id));
            if (isset($last) && $last->greaterThanOrEqualTo($limit)) {
                continue;
            }
            // brought back or given a later end date since: counted from then
            $extended = GuestSwitches::lastExtended(intval($profile->base_user_id));
            if (isset($extended) && $extended->greaterThanOrEqualTo($limit)) {
                continue;
            }
            $profile->expires_at = $now;
            $profile->save();
            GuestInvitations::revokeLinksOf(intval($profile->base_user_id));
            // in the records, done by nobody (automatic)
            $login = \Exceedone\Exment\Model\LoginUser::query()->find($profile->login_user_id);
            if (isset($login)) {
                GuestSwitches::recordEnd($login, null, null);
            }
            // its OAuth tokens too: a token got before stops
            GuestPolicy::revokeOAuthTokens(intval($profile->base_user_id));
            \Log::info('[Guest] ended: no sign-in for ' . $days . ' days (user ' . $profile->base_user_id . ')');
            $count++;
        }
        return $count;
    }

    public static function lastSignIn(int $userId): ?Carbon
    {
        try {
            $at = LoginLog::query()->where('base_user_id', $userId)->where('result', 'success')->max('created_at');
        } catch (\Throwable $e) {
            return null;
        }
        return isset($at) ? Carbon::parse(strval($at)) : null;
    }

    /** the guests whose end is within WARN_DAYS: the user who invited them is told, once */
    public static function warnEnding(Carbon $now): int
    {
        $count = 0;
        $profiles = GuestProfile::query()->whereNull('expiry_warned_at')->whereNotNull('expires_at')
            ->where('expires_at', '>', $now)->where('expires_at', '<=', $now->copy()->addDays(static::WARN_DAYS))->get();
        foreach ($profiles as $profile) {
            /** @var GuestProfile $profile */
            $guest = getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->find($profile->base_user_id);
            $to = static::recipients($profile);
            if (count($to) > 0) {
                static::ensureMailTemplate();
                foreach ($to as $email) {
                    MailSender::make(MailKeyName::GUEST_EXPIRING, $email)
                        ->prms([
                            'guest_name' => isset($guest) ? strval($guest->getValue('user_name')) : '',
                            'guest_email' => isset($guest) ? strval($guest->getValue('email')) : '',
                            'guest_company' => strval($profile->company ?? ''),
                            'guest_until' => isset($profile->expires_at) ? $profile->expires_at->format('Y-m-d') : '',
                        ])
                        ->send();
                }
            }
            $profile->expiry_warned_at = $now;
            $profile->save();
            $count++;
        }
        return $count;
    }

    /**
     * Who is told: the user who invited the guest (not a guest), or the system administrators.
     *
     * @return array<int, string> mail addresses
     */
    protected static function recipients(GuestProfile $profile): array
    {
        $model = getModelName(SystemTableName::USER);
        $guests = GuestPolicy::guestUserIds();
        if (isset($profile->invited_by) && !in_array(intval($profile->invited_by), $guests, true)) {
            $inviter = $model::query()->withoutGlobalScopes()->find($profile->invited_by);
            $email = isset($inviter) ? strval($inviter->getValue('email')) : '';
            if ($email !== '') {
                return [$email];
            }
        }
        $ids = array_diff(array_map('intval', (array)(System::system_admin_users() ?? [])), $guests);
        if (count($ids) === 0) {
            return [];
        }
        return $model::query()->withoutGlobalScopes()->whereIn('id', $ids)->get()
            ->map(fn ($user) => strval($user->getValue('email')))->filter()->unique()->values()->all();
    }

    public static function ensureMailTemplate(): void
    {
        $model = getModelName(SystemTableName::MAIL_TEMPLATE);
        if ($model::withoutGlobalScopes()->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::GUEST_EXPIRING)->exists()) {
            return;
        }
        CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->getValueModel()->setValue([
            'mail_key_name' => MailKeyName::GUEST_EXPIRING,
            'mail_view_name' => exmtrans('guest.daily.mail_view_name'),
            'mail_template_type' => 'body',
            'mail_subject' => exmtrans('guest.daily.mail_subject'),
            'mail_body' => exmtrans('guest.daily.mail_body'),
        ])->save();
    }
}
