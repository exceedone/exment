<?php

namespace Exceedone\Exment\Services;

use Carbon\Carbon;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AccountStatusLog;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Guest\GuestDaily;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Notifications\MailSender;
use Illuminate\Support\Facades\Schema;

/**
 * The accounts not used (ISS00151, stage 1), every night (exment:account-inactivity): a person who
 * has not signed in for the days of the setting is told by mail (and the system administrators get
 * the list, in one mail); still not signed in the days after, the account is stopped
 * (AccountSuspensions). The first time a person is found, they are only told: an account is never
 * stopped without being told first. Signing in again counts again from then.
 *
 * Not counted: the guests (their own rules), the system administrators (by default; they are
 * stopped by hand, and the last one never), the users chosen, and (by default) the accounts that
 * use the API (an API key used within the days counts as used).
 */
class AccountInactivity
{
    public const FEATURE = 'account_inactivity';

    public const DEFAULTS = [
        'warn_days' => 90,
        // 0: never stopped (only told)
        'stop_days' => 30,
        'exclude_admins' => true,
        'exclude_api' => true,
        'excluded_users' => [],
    ];

    /**
     * The settings (System "account_inactivity").
     *
     * @return array{warn_days: int, stop_days: int, exclude_admins: bool, exclude_api: bool, excluded_users: array<int, int>}
     */
    public static function settings(): array
    {
        $value = System::account_inactivity();
        $value = is_string($value) ? json_decode($value, true) : json_decode(json_encode($value) ?: '[]', true);
        $value = is_array($value) ? $value : [];
        return [
            'warn_days' => max(1, min(3650, intval($value['warn_days'] ?? static::DEFAULTS['warn_days']))),
            'stop_days' => max(0, min(3650, intval($value['stop_days'] ?? static::DEFAULTS['stop_days']))),
            'exclude_admins' => boolval($value['exclude_admins'] ?? static::DEFAULTS['exclude_admins']),
            'exclude_api' => boolval($value['exclude_api'] ?? static::DEFAULTS['exclude_api']),
            'excluded_users' => array_values(array_unique(array_map('intval', array_filter((array)($value['excluded_users'] ?? []), 'is_numeric')))),
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function save(array $values): void
    {
        $now = static::settings();
        System::account_inactivity([
            'warn_days' => max(1, min(3650, intval($values['warn_days'] ?? $now['warn_days']))),
            'stop_days' => max(0, min(3650, intval($values['stop_days'] ?? $now['stop_days']))),
            'exclude_admins' => boolval($values['exclude_admins'] ?? $now['exclude_admins']),
            'exclude_api' => boolval($values['exclude_api'] ?? $now['exclude_api']),
            'excluded_users' => array_values(array_unique(array_map('intval', array_filter((array)($values['excluded_users'] ?? $now['excluded_users']), 'is_numeric')))),
        ]);
    }

    public static function enabled(): bool
    {
        return Features::enabled(static::FEATURE) && AccountSuspensions::columnsExist();
    }

    /**
     * The nightly care.
     *
     * @return array{warned: int, suspended: int, back: int}
     */
    public static function run(?Carbon $now = null): array
    {
        $result = ['warned' => 0, 'suspended' => 0, 'back' => 0];
        if (!static::enabled()) {
            return $result;
        }
        $now = $now ?? Carbon::now();
        $settings = static::settings();
        $limit = $now->copy()->subDays($settings['warn_days']);
        // counted from the first night the care ran (the sign-ins are logged from 7.3.0 only: a site
        // updated from 7.2 would tell everybody on the first night): nobody is told before
        // warn_days after it
        $since = static::since($now);
        $admins = AccountSuspensions::administratorIds();
        $guests = GuestPolicy::guestUserIds();
        $warnedNow = [];

        $logins = LoginUser::query()->whereNull('suspended_at')->orderBy('id')->get()->groupBy('base_user_id');
        foreach ($logins as $userId => $personLogins) {
            $userId = intval($userId);
            /** @var LoginUser $first */
            $first = $personLogins->first();
            if (in_array($userId, $guests, true) || in_array($userId, $settings['excluded_users'], true)
                || ($settings['exclude_admins'] && in_array($userId, $admins, true))) {
                continue;
            }
            $last = static::lastUsed($userId, $settings['exclude_api']);
            $last = (!is_null($last) && $last->greaterThan($since)) ? $last : $since;
            $warnedAt = $personLogins->pluck('inactivity_warned_at')->filter()->map(fn ($at) => Carbon::parse(strval($at)))->sort()->first();
            if ($last->greaterThanOrEqualTo($limit)) {
                // used: counted again
                if (isset($warnedAt)) {
                    LoginUser::query()->where('base_user_id', $userId)->update(['inactivity_warned_at' => null]);
                    $result['back']++;
                }
                continue;
            }
            if (!isset($warnedAt)) {
                LoginUser::query()->where('base_user_id', $userId)->update(['inactivity_warned_at' => $now]);
                AccountSuspensions::write($first, AccountStatusLog::WARNED, null, null);
                static::tell($userId, $settings);
                $warnedNow[] = $userId;
                $result['warned']++;
                continue;
            }
            if ($settings['stop_days'] > 0 && $warnedAt->lessThanOrEqualTo($now->copy()->subDays($settings['stop_days']))) {
                try {
                    AccountSuspensions::suspend($first, strval(exmtrans('account_inactivity.reason_auto', ['days' => $settings['warn_days'] + $settings['stop_days']])), null);
                    $result['suspended']++;
                } catch (\InvalidArgumentException $e) {
                    // the last system administrator: never stopped
                    \Log::warning('[AccountInactivity] not stopped (user ' . $userId . '): ' . $e->getMessage());
                }
            }
        }
        if (count($warnedNow) > 0) {
            static::tellAdministrators($warnedNow, $settings);
        }
        return $result;
    }

    /** The days without a run after which the counting starts again (the feature off, or no cron). */
    public const RESTART_AFTER_DAYS = 7;

    /**
     * The first night the care ran (kept the first time), or the first after it did not run for
     * RESTART_AFTER_DAYS (turned off and on again: nobody is told for the time it was off).
     */
    public static function since(Carbon $now): Carbon
    {
        $ran = System::account_inactivity_ran();
        System::account_inactivity_ran($now->format('Y-m-d H:i:s'));
        if (is_string($ran) && $ran !== '') {
            try {
                if (Carbon::parse($ran)->lessThan($now->copy()->subDays(static::RESTART_AFTER_DAYS))) {
                    System::account_inactivity_since($now->format('Y-m-d H:i:s'));
                    return $now->copy();
                }
            } catch (\Throwable $e) {
                // read as not known
            }
        }
        $kept = System::account_inactivity_since();
        if (is_string($kept) && $kept !== '') {
            try {
                return Carbon::parse($kept);
            } catch (\Throwable $e) {
                // kept again below
            }
        }
        System::account_inactivity_since($now->format('Y-m-d H:i:s'));
        return $now->copy();
    }

    /**
     * When a person last used Exment: signed in (the login log), was made (the user), or (when the
     * API counts) used an API key. Null: not known.
     */
    public static function lastUsed(int $userId, bool $api): ?Carbon
    {
        $dates = [GuestDaily::lastSignIn($userId)];
        $user = getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->find($userId);
        if (isset($user) && isset($user->created_at)) {
            $dates[] = Carbon::parse(strval($user->created_at));
        }
        if ($api && Schema::hasTable('user_api_keys')) {
            $at = \DB::table('user_api_keys')->where('user_id', $userId)->max('last_used_at');
            if (isset($at)) {
                $dates[] = Carbon::parse(strval($at));
            }
        }
        $dates = array_filter($dates);
        if (count($dates) === 0) {
            return null;
        }
        usort($dates, fn (Carbon $a, Carbon $b) => $b <=> $a);
        return $dates[0];
    }

    /**
     * @param array{warn_days: int, stop_days: int} $settings
     */
    protected static function tell(int $userId, array $settings): void
    {
        $user = getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->find($userId);
        $email = isset($user) ? strval($user->getValue('email')) : '';
        if ($email === '') {
            return;
        }
        try {
            static::ensureMailTemplates();
            MailSender::make(MailKeyName::ACCOUNT_INACTIVE, $email)
                ->prms([
                    'user_name' => strval($user->getValue('user_name')),
                    'inactive_days' => strval($settings['warn_days']),
                    'stop_days' => strval($settings['stop_days']),
                    'login_url' => admin_url('auth/login'),
                ])
                ->send();
        } catch (\Throwable $e) {
            \Log::error($e);
        }
    }

    /**
     * @param array<int, int> $userIds
     * @param array{warn_days: int, stop_days: int} $settings
     */
    protected static function tellAdministrators(array $userIds, array $settings): void
    {
        $model = getModelName(SystemTableName::USER);
        $names = $model::query()->withoutGlobalScopes()->whereIn('id', $userIds)->get()
            ->map(fn ($user) => '- ' . strval($user->getValue('user_name')) . ' (' . strval($user->getValue('user_code')) . ')')->implode("\n");
        // the same people as the other mails to the administrators: the setting of the system
        // administrators and the role groups with the permission "system"
        $admins = $model::query()->withoutGlobalScopes()->whereIn('id', AccountSuspensions::administratorIds())->get();
        try {
            static::ensureMailTemplates();
            foreach ($admins as $admin) {
                $email = strval($admin->getValue('email'));
                if ($email === '') {
                    continue;
                }
                MailSender::make(MailKeyName::ACCOUNT_INACTIVE_ADMIN, $email)
                    ->prms([
                        'inactive_users' => $names,
                        'inactive_days' => strval($settings['warn_days']),
                        'stop_days' => strval($settings['stop_days']),
                        'page_url' => admin_url('account_inactivity'),
                    ])
                    ->send();
            }
        } catch (\Throwable $e) {
            \Log::error($e);
        }
    }

    public static function ensureMailTemplates(): void
    {
        $model = getModelName(SystemTableName::MAIL_TEMPLATE);
        foreach ([MailKeyName::ACCOUNT_INACTIVE => 'mail', MailKeyName::ACCOUNT_INACTIVE_ADMIN => 'mail_admin'] as $key => $words) {
            if ($model::withoutGlobalScopes()->where('value->mail_key_name', $key)->exists()) {
                continue;
            }
            CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->getValueModel()->setValue([
                'mail_key_name' => $key,
                'mail_view_name' => exmtrans("account_inactivity.{$words}.view_name"),
                'mail_template_type' => 'body',
                'mail_subject' => exmtrans("account_inactivity.{$words}.subject"),
                'mail_body' => exmtrans("account_inactivity.{$words}.body"),
            ])->save();
        }
    }
}
