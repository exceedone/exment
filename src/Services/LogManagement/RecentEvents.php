<?php

namespace Exceedone\Exment\Services\LogManagement;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DataAccessLog;
use Exceedone\Exment\Model\LogAlert;
use Exceedone\Exment\Model\LoginLog;
use Exceedone\Exment\Model\PermissionChangeLog;

/**
 * The important operations of the last days, for the log management page (ISS00150, stage 4):
 * the data deleted or exported, the permissions changed, the failed sign-ins and the locks, and
 * the alerts, the newest first, each with a level (danger, warning, info). Read from the logs the
 * site keeps already; nothing new is written. Shown while the alerts of the logs are used.
 */
class RecentEvents
{
    /** The days looked back. */
    public const DAYS = 7;

    /** The rows read from each log, and shown. */
    public const LIMIT = 30;

    /** The kinds of the reads and writes of the data that are shown. */
    public const DATA_KINDS = [DataAccessLog::KIND_DELETE, DataAccessLog::KIND_FORCE_DELETE, DataAccessLog::KIND_EXPORT];

    /**
     * @return array<int, array{at: Carbon, kind: string, level: string, text: string}>
     */
    public static function events(?Carbon $now = null): array
    {
        $since = ($now ?? Carbon::now())->copy()->subDays(static::DAYS);
        $rows = [];
        $userIds = [];
        $tableIds = [];
        $read = function (callable $query) {
            try {
                return $query();
            } catch (\Throwable $e) {
                // a log table not there (not migrated, another connection): left out
                return collect();
            }
        };

        $data = $read(fn () => DataAccessLog::query()->whereIn('kind', static::DATA_KINDS)->where('created_at', '>=', $since)->orderByDesc('id')->limit(static::LIMIT)->get());
        $permissions = $read(fn () => PermissionChangeLog::query()->where('created_at', '>=', $since)->orderByDesc('id')->limit(static::LIMIT)->get());
        $logins = $read(fn () => LoginLog::query()->whereIn('result', [LoginLog::RESULT_FAILURE, LoginLog::RESULT_LOCKOUT])->where('created_at', '>=', $since)->orderByDesc('id')->limit(static::LIMIT)->get());
        $alerts = $read(fn () => LogAlert::query()->where('created_at', '>=', $since)->orderByDesc('id')->limit(static::LIMIT)->get());

        foreach ($data as $row) {
            $userIds[] = $row->base_user_id;
            $tableIds[] = $row->custom_table_id;
        }
        foreach ($permissions as $row) {
            $userIds[] = $row->changed_user_id;
        }
        foreach ($alerts as $row) {
            $userIds[] = $row->base_user_id;
        }
        $users = getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->whereIn('id', array_values(array_unique(array_filter($userIds))))->get()->keyBy('id');
        $tables = CustomTable::query()->whereIn('id', array_values(array_unique(array_filter($tableIds))))->get()->keyBy('id');
        $who = function ($id) use ($users) {
            if (!isset($id)) {
                return strval(exmtrans('log_recent.system'));
            }
            $user = $users[$id] ?? null;
            return isset($user) ? strval($user->getValue('user_name')) . ' (' . strval($user->getValue('user_code')) . ')' : '#' . $id;
        };

        foreach ($data as $row) {
            $table = $tables[$row->custom_table_id] ?? null;
            $rows[] = [
                'at' => Carbon::parse($row->created_at),
                'kind' => 'data_' . $row->kind,
                'level' => $row->kind === DataAccessLog::KIND_EXPORT ? 'warning' : 'danger',
                'text' => strval(exmtrans('log_recent.kinds.data_' . $row->kind, [
                    'user' => $who($row->base_user_id),
                    'table' => isset($table) ? strval($table->table_view_name) : '#' . $row->custom_table_id,
                    'id' => strval($row->record_id ?? ''),
                ])),
            ];
        }
        foreach ($permissions as $row) {
            $rows[] = [
                'at' => Carbon::parse($row->created_at),
                'kind' => 'permission',
                'level' => 'warning',
                'text' => strval(exmtrans('log_recent.kinds.permission_' . ($row->change === PermissionChangeLog::CHANGE_REMOVED ? 'removed' : 'added'), [
                    'user' => $who($row->changed_user_id),
                    'group' => strval($row->role_group_name ?? ('#' . $row->role_group_id)),
                    'what' => strval($row->permission ?? $row->kind),
                ])),
            ];
        }
        foreach ($logins as $row) {
            $rows[] = [
                'at' => Carbon::parse($row->created_at),
                'kind' => 'login_' . $row->result,
                'level' => $row->result === LoginLog::RESULT_LOCKOUT ? 'danger' : 'info',
                'text' => strval(exmtrans('log_recent.kinds.login_' . $row->result, [
                    'name' => strval($row->login_name ?? ''),
                    'ip' => strval(LogAlerts::maskIp($row->ip) ?? ''),
                ])),
            ];
        }
        foreach ($alerts as $row) {
            $rows[] = [
                'at' => Carbon::parse($row->created_at),
                'kind' => 'alert',
                'level' => 'danger',
                'text' => LogAlerts::text($row, isset($row->base_user_id) ? ($users[$row->base_user_id] ?? null) : null),
            ];
        }

        usort($rows, fn ($a, $b) => $b['at']->getTimestamp() <=> $a['at']->getTimestamp());
        return array_slice($rows, 0, static::LIMIT);
    }
}
