<?php

namespace Exceedone\Exment\Services\LogManagement;

use Carbon\Carbon;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DataAccessLog;
use Exceedone\Exment\Model\LogAlert;
use Exceedone\Exment\Model\LoginLog;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\PermissionChangeLog;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Notifications\MailSender;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Storage\ValueKey;

/**
 * The alerts of the logs (ISS00150, stage 1): every hour (exment:log-alerts), the logs of the hour
 * before are read, and the system administrators are told (the bell and one mail) of:
 * - many exports or reads by one person (data_access_logs)
 * - a sign-in or an export at night (and on the weekend, when chosen)
 * - a change of the permissions of the system (the role groups with the permission "system", their
 *   members: permission_change_logs)
 * - many failed sign-ins of one person or from one IP address, a lock (login_logs)
 * The same alert (the kind and the person or the address) is not told again within the quiet hours.
 * Each alert is kept (log_alerts). What a person is told is the least: the user code and name,
 * the address as the log keeps it (log_ip_mode). Off until it is turned on.
 */
class LogAlerts
{
    public const FEATURE = 'log_alerts';

    /** The alerts kept (the log retention, kind "log_alerts"): a year at first. */
    public const DEFAULT_DAYS = 365;

    public const DEFAULTS = [
        'export_times' => 10,
        'read_rows' => 500,
        'night_from' => 22,
        'night_to' => 6,
        'weekend' => false,
        'fail_user' => 5,
        'fail_ip' => 20,
        'quiet_hours' => 6,
    ];

    public static function enabled(): bool
    {
        try {
            return Features::enabled(static::FEATURE) && LogConnection::schema()->hasTable('log_alerts');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The settings (System "log_alerts"); a number 0 turns that alert off.
     *
     * @return array{export_times: int, read_rows: int, night_from: int, night_to: int, weekend: bool, fail_user: int, fail_ip: int, quiet_hours: int}
     */
    public static function settings(): array
    {
        $value = System::log_alerts();
        $value = is_string($value) ? json_decode($value, true) : json_decode(json_encode($value) ?: '[]', true);
        $value = is_array($value) ? $value : [];
        $int = fn (string $key, int $min, int $max) => max($min, min($max, intval($value[$key] ?? static::DEFAULTS[$key])));
        return [
            'export_times' => $int('export_times', 0, 100000),
            'read_rows' => $int('read_rows', 0, 1000000),
            'night_from' => $int('night_from', 0, 23),
            'night_to' => $int('night_to', 0, 23),
            'weekend' => boolval($value['weekend'] ?? static::DEFAULTS['weekend']),
            'fail_user' => $int('fail_user', 0, 10000),
            'fail_ip' => $int('fail_ip', 0, 100000),
            'quiet_hours' => $int('quiet_hours', 1, 168),
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function save(array $values): void
    {
        $now = static::settings();
        $out = [];
        foreach ($now as $key => $value) {
            $out[$key] = array_key_exists($key, $values) ? (is_bool($value) ? boolval($values[$key]) : intval($values[$key])) : $value;
        }
        System::log_alerts($out);
    }

    /** The hours read at most when the job was stopped (the hours before are not read). */
    public const CATCH_UP_HOURS = 24;

    /** An alert within the quiet hours is told all the same when its count is this many times the last one told. */
    public const SURGE = 5;

    /** The alerts in one bell or mail at most; the others: "and N more". */
    public const TELL_MAX = 10;

    /**
     * The alerts of the hours not read yet (from the last hour read, CATCH_UP_HOURS at most), up
     * to the hour of $now.
     *
     * @return array<int, LogAlert> the alerts told
     */
    public static function run(?Carbon $now = null): array
    {
        if (!static::enabled()) {
            return [];
        }
        $end = ($now ?? Carbon::now())->copy()->startOfHour();
        $last = System::log_alerts_until();
        // System gives a Carbon (a setting of the type datetime): the date itself, never its text,
        // which follows the date-time format of the site and may not be read back (#3146)
        $start = !empty($last) ? Features::dateOf($last)->startOfHour() : $end->copy()->subHour();
        $start = $start->max($end->copy()->subHours(static::CATCH_UP_HOURS));
        $settings = static::settings();
        $told = [];
        for ($from = $start->copy(); $from->lessThan($end); $from->addHour()) {
            $until = $from->copy()->addHour();
            $found = array_merge(
                static::many($from, $until, $settings),
                static::night($from, $until, $settings),
                static::permissions($from, $until),
                static::failures($from, $until, $settings)
            );
            foreach ($found as $alert) {
                $alert['ip'] = static::maskIp($alert['ip'] ?? null);
                $notify = !static::quiet($alert, $until, $settings['quiet_hours']);
                // kept also when quiet: the page shows every alert
                /** @var LogAlert $row */
                $row = LogAlert::query()->create($alert + ['from_at' => $from->copy(), 'until_at' => $until, 'created_at' => $until, 'notified' => $notify]);
                if ($notify) {
                    $told[] = $row;
                }
            }
        }
        System::log_alerts_until($end->format('Y-m-d H:i:s'));
        if (count($told) > 0) {
            static::tell($told);
        }
        return $told;
    }

    /**
     * Many exports or reads by one person.
     *
     * @param array<string, mixed> $settings
     * @return array<int, array<string, mixed>>
     */
    protected static function many(Carbon $from, Carbon $until, array $settings): array
    {
        if (!DataAccessLog::tableExists()) {
            return [];
        }
        $out = [];
        foreach ([[DataAccessLog::KIND_EXPORT, 'export_times', LogAlert::EXPORT], [DataAccessLog::KIND_READ, 'read_rows', LogAlert::READ]] as [$kind, $setting, $alert]) {
            $limit = intval($settings[$setting]);
            if ($limit <= 0) {
                continue;
            }
            $counts = DataAccessLog::query()->where('kind', $kind)->where('created_at', '>=', $from)->where('created_at', '<', $until)
                ->whereNotNull('base_user_id')->groupBy('base_user_id')->selectRaw('base_user_id, count(*) as c')->pluck('c', 'base_user_id');
            foreach ($counts as $userId => $count) {
                if (intval($count) >= $limit) {
                    $out[] = ['kind' => $alert, 'base_user_id' => intval($userId), 'count' => intval($count)];
                }
            }
        }
        return $out;
    }

    /**
     * Whether a time is at night (or on the weekend, when chosen).
     *
     * @param array<string, mixed> $settings
     */
    public static function isNight(Carbon $at, array $settings): bool
    {
        if ($settings['weekend'] && $at->isWeekend()) {
            return true;
        }
        $hour = intval($at->format('G'));
        $from = intval($settings['night_from']);
        $to = intval($settings['night_to']);
        if ($from === $to) {
            return false;
        }
        return $from < $to ? ($hour >= $from && $hour < $to) : ($hour >= $from || $hour < $to);
    }

    /**
     * A sign-in or an export at night.
     *
     * @param array<string, mixed> $settings
     * @return array<int, array<string, mixed>>
     */
    protected static function night(Carbon $from, Carbon $until, array $settings): array
    {
        if (!static::isNight($from, $settings)) {
            return [];
        }
        // counted by the database (not read row by row)
        $people = [];
        if (LoginLog::tableExists()) {
            foreach (LoginLog::query()->where('result', LoginLog::RESULT_SUCCESS)->where('created_at', '>=', $from)->where('created_at', '<', $until)
                ->whereNotNull('base_user_id')->groupBy('base_user_id')->selectRaw('base_user_id, count(*) as c')->pluck('c', 'base_user_id') as $id => $count) {
                $people[intval($id)] = ($people[intval($id)] ?? 0) + intval($count);
            }
        }
        if (DataAccessLog::tableExists()) {
            foreach (DataAccessLog::query()->where('kind', DataAccessLog::KIND_EXPORT)->where('created_at', '>=', $from)->where('created_at', '<', $until)
                ->whereNotNull('base_user_id')->groupBy('base_user_id')->selectRaw('base_user_id, count(*) as c')->pluck('c', 'base_user_id') as $id => $count) {
                $people[intval($id)] = ($people[intval($id)] ?? 0) + intval($count);
            }
        }
        $out = [];
        foreach ($people as $userId => $count) {
            $out[] = ['kind' => LogAlert::NIGHT, 'base_user_id' => $userId, 'count' => $count];
        }
        return $out;
    }

    /**
     * A change of the permissions of the system: the permission of a role group of the system, or
     * the members of a role group with it (as the IT audit report's administrator changes).
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function permissions(Carbon $from, Carbon $until): array
    {
        if (!PermissionChangeLog::tableExists()) {
            return [];
        }
        $systemGroups = RoleGroupPermission::query()->where('role_group_permission_type', RoleType::SYSTEM)->pluck('role_group_id')->unique()->all();
        $logs = PermissionChangeLog::query()->where('created_at', '>=', $from)->where('created_at', '<', $until)
            ->where(function ($query) use ($systemGroups) {
                $query->where(function ($q) {
                    $q->where('kind', PermissionChangeLog::KIND_PERMISSION)->where('role_type', strval(RoleType::SYSTEM));
                })->orWhere(function ($q) use ($systemGroups) {
                    $q->where('kind', PermissionChangeLog::KIND_MEMBER)->whereIn('role_group_id', $systemGroups);
                });
            })->get();
        if ($logs->isEmpty()) {
            return [];
        }
        $out = [];
        foreach ($logs->groupBy('changed_user_id') as $by => $rows) {
            $out[] = ['kind' => LogAlert::PERMISSION, 'base_user_id' => is_numeric($by) ? intval($by) : null, 'count' => $rows->count(),
                'detail' => ['role_groups' => $rows->pluck('role_group_name')->filter()->unique()->values()->all()]];
        }
        return $out;
    }

    /**
     * Failed sign-ins of one person, from one address, and locks.
     *
     * @param array<string, mixed> $settings
     * @return array<int, array<string, mixed>>
     */
    protected static function failures(Carbon $from, Carbon $until, array $settings): array
    {
        if (!LoginLog::tableExists()) {
            return [];
        }
        $out = [];
        $base = fn () => LoginLog::query()->where('created_at', '>=', $from)->where('created_at', '<', $until);
        if ($settings['fail_user'] > 0) {
            foreach ($base()->where('result', LoginLog::RESULT_FAILURE)->whereNotNull('base_user_id')->groupBy('base_user_id')
                ->selectRaw('base_user_id, count(*) as c')->pluck('c', 'base_user_id') as $userId => $count) {
                if (intval($count) >= $settings['fail_user']) {
                    $out[] = ['kind' => LogAlert::LOGIN_FAILURE, 'base_user_id' => intval($userId), 'count' => intval($count)];
                }
            }
        }
        if ($settings['fail_ip'] > 0) {
            foreach ($base()->where('result', LoginLog::RESULT_FAILURE)->whereNotNull('ip')->groupBy('ip')
                ->selectRaw('ip, count(*) as c')->pluck('c', 'ip') as $ip => $count) {
                if (intval($count) >= $settings['fail_ip']) {
                    $out[] = ['kind' => LogAlert::IP_FAILURE, 'ip' => mb_substr(strval($ip), 0, 64), 'count' => intval($count)];
                }
            }
        }
        foreach ($base()->where('result', LoginLog::RESULT_LOCKOUT)->get()->groupBy(fn ($log) => strval($log->base_user_id ?? '') . '|' . strval($log->ip ?? '')) as $rows) {
            $first = $rows->first();
            $out[] = ['kind' => LogAlert::LOCKOUT, 'base_user_id' => isset($first->base_user_id) ? intval($first->base_user_id) : null,
                'ip' => isset($first->ip) ? mb_substr(strval($first->ip), 0, 64) : null, 'count' => $rows->count()];
        }
        return $out;
    }

    /**
     * Whether the same alert was told within the quiet hours: never for a change of the
     * permissions or a lock; and told all the same when its count is SURGE times the last one told.
     *
     * @param array<string, mixed> $alert
     */
    protected static function quiet(array $alert, Carbon $until, int $hours): bool
    {
        if (in_array($alert['kind'], LogAlert::ALWAYS, true)) {
            return false;
        }
        /** @var LogAlert|null $last */
        $last = LogAlert::query()->where('kind', $alert['kind'])
            ->where('base_user_id', $alert['base_user_id'] ?? null)
            ->where('ip', $alert['ip'] ?? null)
            ->where('notified', true)
            ->where('created_at', '>=', $until->copy()->subHours($hours))
            ->orderByDesc('id')->first();
        if (!isset($last)) {
            return false;
        }
        return intval($alert['count'] ?? 0) < max(1, intval($last->count)) * static::SURGE;
    }

    /**
     * An address as the log management keeps them (log_ip_mode), also when the log kept it whole
     * (written before the mode was chosen); one already masked stays as it is.
     */
    public static function maskIp(?string $ip): ?string
    {
        if (is_null($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return $ip;
        }
        return LogPrivacy::ip($ip);
    }

    /**
     * One line of an alert, for the bell, the mail and the page.
     *
     * @param \Exceedone\Exment\Model\CustomValue|null $user the user of the alert
     */
    public static function text(LogAlert $alert, $user = null): string
    {
        $who = isset($user) ? strval($user->getValue('user_name')) . ' (' . strval($user->getValue('user_code')) . ')' : (isset($alert->base_user_id) ? '#' . $alert->base_user_id : '');
        return strval(exmtrans('log_alerts.kinds.' . $alert->kind, [
            'user' => $who,
            // as the log management keeps the addresses (log_ip_mode), also when it was kept whole
            'ip' => strval(static::maskIp($alert->ip) ?? ''),
            'count' => $alert->count,
            'time' => $alert->from_at->format('Y-m-d H:i') . '〜' . $alert->until_at->format('H:i'),
        ]));
    }

    /**
     * The system administrators are told: the bell (each alert) and one mail.
     *
     * @param array<int, LogAlert> $alerts
     */
    protected static function tell(array $alerts): void
    {
        $model = getModelName(SystemTableName::USER);
        $userIds = array_values(array_unique(array_filter(array_map(fn ($a) => $a->base_user_id, $alerts))));
        $users = $model::query()->withoutGlobalScopes()->whereIn('id', $userIds)->get()->keyBy('id');
        $lines = array_map(fn (LogAlert $a) => static::text($a, isset($a->base_user_id) ? ($users[$a->base_user_id] ?? null) : null), array_slice($alerts, 0, static::TELL_MAX));
        if (count($alerts) > static::TELL_MAX) {
            $lines[] = strval(exmtrans('log_alerts.more', ['count' => count($alerts) - static::TELL_MAX]));
        }
        $admins = $model::query()->withoutGlobalScopes()->whereIn('id', array_map('intval', (array)(System::system_admin_users() ?? [])))->get();
        foreach ($admins as $admin) {
            foreach ($lines as $line) {
                $navbar = new NotifyNavbar();
                $navbar->fill([
                    'notify_id' => 0,
                    'target_user_id' => $admin->id,
                    'notify_subject' => mb_substr(strval(exmtrans('log_alerts.bell_subject')), 0, 200),
                    'notify_body' => mb_substr($line, 0, 2000),
                    'trigger_user_id' => null,
                ]);
                $navbar->save();
            }
        }
        try {
            static::ensureMailTemplate();
            foreach ($admins as $admin) {
                $email = strval($admin->getValue('email'));
                if ($email === '') {
                    continue;
                }
                MailSender::make(MailKeyName::LOG_ALERTS, $email)
                    ->prms(['alerts' => implode("\n", array_map(fn ($l) => '- ' . $l, $lines)), 'page_url' => admin_url('log_alerts')])
                    ->send();
            }
        } catch (\Throwable $e) {
            \Log::error($e);
        }
    }

    public static function ensureMailTemplate(): void
    {
        $model = getModelName(SystemTableName::MAIL_TEMPLATE);
        if ($model::withoutGlobalScopes()->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::LOG_ALERTS)->exists()) {
            return;
        }
        CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->getValueModel()->setValue([
            'mail_key_name' => MailKeyName::LOG_ALERTS,
            'mail_view_name' => exmtrans('log_alerts.mail.view_name'),
            'mail_template_type' => 'body',
            'mail_subject' => exmtrans('log_alerts.mail.subject'),
            'mail_body' => exmtrans('log_alerts.mail.body'),
        ])->save();
    }
}
