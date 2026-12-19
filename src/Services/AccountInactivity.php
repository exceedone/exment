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
use Exceedone\Exment\Services\Storage\ValueKey;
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
        // the leaving date (ISS00151, stage 3): a date column of the users; what to do when it has
        // passed: none, list (shown on the page), stop
        'leave_column' => null,
        'leave_action' => 'list',
    ];

    public const LEAVE_ACTIONS = ['none', 'list', 'stop'];

    /**
     * The settings (System "account_inactivity").
     *
     * @return array{warn_days: int, stop_days: int, exclude_admins: bool, exclude_api: bool, excluded_users: array<int, int>, leave_column: string|null, leave_action: string}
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
            'leave_column' => static::leaveColumnOf($value['leave_column'] ?? null),
            'leave_action' => in_array($value['leave_action'] ?? null, static::LEAVE_ACTIONS, true) ? strval($value['leave_action']) : static::DEFAULTS['leave_action'],
        ];
    }

    /**
     * The date columns of the users (the leaving date is one of them): column name => its name.
     *
     * @return array<string, string>
     */
    public static function dateColumns(): array
    {
        $table = CustomTable::getEloquent(SystemTableName::USER);
        if (!isset($table)) {
            return [];
        }
        $out = [];
        foreach ($table->custom_columns as $column) {
            if (in_array(strval($column->column_type), [\Exceedone\Exment\Enums\ColumnType::DATE, \Exceedone\Exment\Enums\ColumnType::DATETIME], true)) {
                $out[strval($column->column_name)] = strval($column->column_view_name);
            }
        }
        return $out;
    }

    /**
     * A column name of the setting, when it is a date column of the users.
     *
     * @param mixed $name
     */
    protected static function leaveColumnOf($name): ?string
    {
        return is_string($name) && $name !== '' && array_key_exists($name, static::dateColumns()) ? $name : null;
    }

    /**
     * The people whose leaving date has passed and who may still sign in: base user id => the date.
     *
     * @return array<int, string>
     */
    public static function leavers(?Carbon $now = null, ?string $column = null): array
    {
        $column = $column ?? static::settings()['leave_column'];
        if (!isset($column) || !AccountSuspensions::columnsExist()) {
            return [];
        }
        $today = ($now ?? Carbon::now())->toDateString();
        $stopped = LoginUser::query()->whereNotNull('suspended_at')->pluck('base_user_id')->map(fn ($id) => intval($id))->all();
        $out = [];
        $users = getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->whereNotNull(ValueKey::of(SystemTableName::USER, (string)$column))->get();
        foreach ($users as $user) {
            // a date, whatever its form (2026-11-30, 2026/11/30...); the leaving day itself is not
            // past (the last day of work: not stopped in its morning)
            $date = static::dateOf($user->getValue($column));
            if (!isset($date) || $date >= $today || in_array(intval($user->id), $stopped, true)) {
                continue;
            }
            if (!LoginUser::query()->where('base_user_id', $user->id)->exists()) {
                continue;
            }
            $out[intval($user->id)] = $date;
        }
        return $out;
    }

    /**
     * A value of a date column as Y-m-d, or null when it is not a date.
     *
     * @param mixed $value
     */
    protected static function dateOf($value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->toDateString();
        }
        $text = trim(strval($value ?? ''));
        if ($text === '' || preg_match('/^\d{4}[-\/.]\d{1,2}[-\/.]\d{1,2}/', $text, $m) !== 1) {
            return null;
        }
        try {
            return Carbon::parse(str_replace(['/', '.'], '-', $m[0]))->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * How many people the night stops at most for the leaving dates: 5, or 5% of the people who
     * may sign in, the smaller (one at least). More than that, nobody is stopped and the system
     * administrators are told (a wrong column must not stop everyone).
     */
    public static function leaveLimit(): int
    {
        $people = LoginUser::query()->whereNull('suspended_at')->distinct()->count('base_user_id');
        return max(1, min(5, intval(floor($people * 0.05))));
    }

    /**
     * The users in no organization (while the organizations are used): to look at (a person who
     * left may have been taken out of the organizations only).
     *
     * @return array<int, int> base user ids
     */
    public static function withoutOrganization(): array
    {
        if (!boolval(System::organization_available())) {
            return [];
        }
        $pivot = strval(\Exceedone\Exment\Model\CustomRelation::getRelationNameByTables(SystemTableName::ORGANIZATION, SystemTableName::USER));
        $inOrgs = \DB::table($pivot)->distinct()->pluck('child_id')->map(fn ($id) => intval($id))->all();
        // the guests, and the users of the AI agents (ISS03067: in no organization by design)
        $guests = array_merge(GuestPolicy::guestUserIds(), \Exceedone\Exment\Services\AiAgent\AiAgentUsers::userIds());
        return LoginUser::query()->whereNull('suspended_at')->pluck('base_user_id')->map(fn ($id) => intval($id))->unique()
            ->reject(fn ($id) => in_array($id, $inOrgs, true) || in_array($id, $guests, true))->values()->all();
    }

    /**
     * The leaving dates passed (the nightly care): stopped when the setting says so (the last
     * system administrator never).
     */
    public static function runLeaving(?Carbon $now = null): int
    {
        $settings = static::settings();
        if ($settings['leave_action'] !== 'stop') {
            return 0;
        }
        $count = 0;
        $leavers = static::leavers($now);
        $limit = static::leaveLimit();
        if (count($leavers) > $limit) {
            // too many at once: a wrong column? nobody is stopped, the administrators are told
            static::tellHeld(count($leavers), $limit);
            return 0;
        }
        foreach ($leavers as $userId => $date) {
            /** @var LoginUser|null $login */
            $login = LoginUser::query()->where('base_user_id', $userId)->orderBy('id')->first();
            if (!isset($login)) {
                continue;
            }
            try {
                AccountSuspensions::suspend($login, strval(exmtrans('account_inactivity.reason_left', ['date' => $date])), null);
                $count++;
            } catch (\InvalidArgumentException $e) {
                \Log::warning('[AccountInactivity] not stopped at the leaving date (user ' . $userId . '): ' . $e->getMessage());
            }
        }
        return $count;
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function save(array $values): void
    {
        $now = static::settings();
        $leaveColumn = array_key_exists('leave_column', $values) ? static::leaveColumnOf($values['leave_column']) : $now['leave_column'];
        $leaveAction = in_array($values['leave_action'] ?? null, static::LEAVE_ACTIONS, true) ? strval($values['leave_action']) : $now['leave_action'];
        System::account_inactivity([
            'leave_column' => $leaveColumn,
            'leave_action' => $leaveAction,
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
     * @return array{warned: int, suspended: int, back: int, left: int}
     */
    public static function run(?Carbon $now = null): array
    {
        $result = ['warned' => 0, 'suspended' => 0, 'back' => 0, 'left' => 0];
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
        // the guests, and the users of the AI agents (ISS03067): they never sign in
        $guests = array_merge(GuestPolicy::guestUserIds(), \Exceedone\Exment\Services\AiAgent\AiAgentUsers::userIds());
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
            $warnedAt = $personLogins->pluck('inactivity_warned_at')->filter()->map(fn ($at) => Features::dateOf($at))->sort()->first();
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
        // the leaving dates passed (stage 3)
        $result['left'] = static::runLeaving($now);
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
            // the date itself, never its text: the text of a Carbon follows the date-time format
            // of the system setting, which may not be read back (#3146)
            $dates[] = Features::dateOf($user->created_at);
        }
        if ($api && Schema::hasTable('user_api_keys')) {
            $at = \DB::table('user_api_keys')->where('user_id', $userId)->max('last_used_at');
            if (isset($at)) {
                $dates[] = Features::dateOf($at);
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

    /** The administrators are told that the night stopped nobody for the leaving dates (too many). */
    protected static function tellHeld(int $count, int $limit): void
    {
        \Log::warning("[AccountInactivity] {$count} people past their leaving date, more than {$limit}: nobody stopped");
        $model = getModelName(SystemTableName::USER);
        try {
            static::ensureMailTemplates();
            foreach ($model::query()->withoutGlobalScopes()->whereIn('id', AccountSuspensions::administratorIds())->get() as $admin) {
                $email = strval($admin->getValue('email'));
                if ($email === '') {
                    continue;
                }
                MailSender::make(MailKeyName::ACCOUNT_LEAVE_HELD, $email)
                    ->prms(['leave_count' => strval($count), 'leave_limit' => strval($limit), 'page_url' => admin_url('account_inactivity')])
                    ->send();
            }
        } catch (\Throwable $e) {
            \Log::error($e);
        }
    }

    public static function ensureMailTemplates(): void
    {
        $model = getModelName(SystemTableName::MAIL_TEMPLATE);
        foreach ([MailKeyName::ACCOUNT_INACTIVE => 'mail', MailKeyName::ACCOUNT_INACTIVE_ADMIN => 'mail_admin', MailKeyName::ACCOUNT_LEAVE_HELD => 'mail_held'] as $key => $words) {
            if ($model::withoutGlobalScopes()->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), $key)->exists()) {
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
