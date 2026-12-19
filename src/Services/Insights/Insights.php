<?php

namespace Exceedone\Exment\Services\Insights;

use Carbon\Carbon;
use Exceedone\Exment\Enums\GroupCondition;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\BrowserLog;
use Exceedone\Exment\Model\DataAccessDaily;
use Exceedone\Exment\Model\DataAccessLog;
use Exceedone\Exment\Model\InsightDaily;
use Exceedone\Exment\Model\LoginLog;
use Exceedone\Exment\Model\McpLog;
use Exceedone\Exment\Model\PermissionChangeLog;
use Exceedone\Exment\Model\ScheduledJobRun;
use Exceedone\Exment\Model\UserApiKey;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\LogManagement\DataAccessLogs;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Services\SystemRequire\Tuning\DataStats;
use ExmentAdminCore\Admin\Auth\Database\OperationLog;

/**
 * The insights from the logs (ISS02964): the numbers of each day, counted every night from the
 * logs (exment:insights) into the small table insight_daily, which the page reads. A few are
 * counted when they happen (hit()): what no log keeps (a webhook not sent, a refused API key).
 *
 * The metrics (and their keys):
 * - active_day, active_week, active_month: the users who read or wrote data or signed in, in the
 *   day, the 7 days and the 30 days ending that day
 * - view_use (view id): the lists shown with a view
 * - table_rows (table name): the rows of each table that night; storage (attachments, file_server): bytes
 * - login (success, failure, lockout): the sign-ins
 * - permission_change, admin_change (the page: role_group, system...): the changes of the settings
 * - api_key_use: the calls with the users' API keys; api_key_refused (reason)
 * - mcp (ok, error...), mcp_tool (tool): the calls of the AI
 * - mail (sent, failed), webhook_failed (host)
 * - browser (error, request, page), browser_error (path), slow_page (path)
 * - job (success, failed, skipped), job_failed (the job)
 * - plugin_use (the plugin): the pages of the plugins opened
 */
class Insights
{
    public const FEATURE = 'insights';

    /** "My insights": the numbers of the user who looks, only (ISS02964). */
    public const MY_FEATURE = 'my_insights';

    /**
     * The metrics of one user (key "user id|..."): read only by that user, never on the page of the
     * site. (The sign-ins by the hour are read from login_logs by the page: not kept.)
     */
    public const USER_METRICS = ['user_view', 'user_file', self::USER_COUNTED];

    /** A row of each day counted for "My insights" (the nightly run without the page of the site). */
    public const USER_COUNTED = 'user_counted';

    /** A page shown in more time than this is slow (milliseconds). */
    public const SLOW_PAGE_MS = 3000;

    /** The paths kept a day for the errors and the slow pages (the most frequent first). */
    public const TOP_PATHS = 20;

    /** The days counted again by the nightly run when no day was counted yet. */
    public const FIRST_DAYS = 30;

    /** The pages whose changes count as changes of the settings (the first part of the path). */
    public const ADMIN_PAGES = [
        'system', 'role_group', 'loginuser', 'login_setting', 'api_setting', 'api_keys', 'plugin', 'feature',
        'table', 'column', 'form', 'view', 'relation', 'copy', 'operation', 'notify', 'workflow', 'backup',
        'maintenance', 'log_management', 'auth/menu',
    ];

    /** The metrics counted for today when the page is opened (cheap: indexed by the time). */
    public const LIVE = ['active_day', 'login', 'mcp', 'mcp_tool', 'browser', 'browser_error', 'slow_page', 'job', 'job_failed', 'permission_change', 'view_use'];

    /** @var Carbon|null "now" in the tests */
    public static $now;

    public static function now(): Carbon
    {
        return isset(static::$now) ? static::$now->copy() : Carbon::now();
    }

    public static function enabled(): bool
    {
        return Features::enabled(static::FEATURE) && InsightDaily::tableExists();
    }

    /** Whether the nightly count runs: the page of the site or "My insights" is used. */
    public static function counted(): bool
    {
        return (Features::enabled(static::FEATURE) || Features::enabled(static::MY_FEATURE)) && InsightDaily::tableExists();
    }

    /** Only "My insights" is used: the night counts the numbers of the users only, not those of the site. */
    public static function onlyMine(): bool
    {
        return !Features::enabled(static::FEATURE) && Features::enabled(static::MY_FEATURE);
    }

    // ============================================================ the nightly count

    /**
     * Count the days not counted yet, up to yesterday (at most FIRST_DAYS back the first time),
     * or the days asked.
     *
     * @return array<int, string> the days counted
     */
    public static function collectUntilYesterday(?Carbon $from = null, ?Carbon $to = null): array
    {
        $yesterday = static::now()->startOfDay()->subDay();
        $to = isset($to) ? $to->copy()->startOfDay() : $yesterday;
        $onlyMine = static::onlyMine();
        if (!isset($from)) {
            $last = InsightDaily::query()->where('metric', $onlyMine ? static::USER_COUNTED : 'active_day')->max('date');
            $from = isset($last) ? Carbon::parse($last)->startOfDay()->addDay() : $to->copy()->subDays(static::FIRST_DAYS - 1);
        }
        $days = [];
        $operations = [];
        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
            // the operation log of several days read at once (one query, not two for each day)
            if (!$onlyMine && !array_key_exists($day->format('Y-m-d'), $operations)) {
                $until = $day->copy()->addDays(static::OPERATION_DAYS)->min($to->copy()->addDay());
                try {
                    $operations = static::operations($day, $until);
                } catch (\Throwable $e) {
                    // read again by each day (a day that fails still keeps its other numbers)
                    \Log::warning('[Exment] insights: the operation log: ' . $e->getMessage());
                    $operations = [];
                    for ($each = $day->copy(); $each->lt($until); $each->addDay()) {
                        $operations[$each->format('Y-m-d')] = null;
                    }
                }
            }
            static::collect($day, $operations[$day->format('Y-m-d')] ?? null);
            $days[] = $day->format('Y-m-d');
        }
        return $days;
    }

    /** The days of the operation log read by one query in the nightly run (the first run: FIRST_DAYS). */
    public const OPERATION_DAYS = 31;

    /**
     * Count a day and keep it (the rows of the day are replaced; the counters of hit() stay).
     *
     * @param array<string, array<string, int>>|null $operations the day of operations(), when read already
     */
    public static function collect(Carbon $day, ?array $operations = null): void
    {
        $day = $day->copy()->startOfDay();
        $rows = static::day($day, false, $operations);
        $onlyMine = static::onlyMine();
        \DB::transaction(function () use ($day, $rows, $onlyMine) {
            $keep = static::HIT_METRICS;
            if (!$day->eq(static::now()->startOfDay()->subDay())) {
                // a day counted again later: its rows and bytes stay as they were that night
                $keep = array_merge($keep, ['table_rows', 'storage']);
            }
            $delete = InsightDaily::query()->where('date', $day->format('Y-m-d'));
            // only "My insights": its rows only (the numbers of the site, kept before, stay)
            if ($onlyMine) {
                $delete->whereIn('metric', static::USER_METRICS)->delete();
            } else {
                $delete->whereNotIn('metric', $keep)->delete();
            }
            $insert = [];
            foreach ($rows as $metric => $values) {
                foreach (static::keptKeys($values) as $key => $value) {
                    $insert[] = ['date' => $day->format('Y-m-d'), 'metric' => $metric, 'key' => strval($key), 'value' => $value];
                }
            }
            foreach (array_chunk($insert, 500) as $chunk) {
                InsightDaily::query()->insert($chunk);
            }
        });
        if (!$onlyMine) {
            static::keepApiKeyUse($day);
        }
    }

    /**
     * The numbers of a day, not kept: metric => key => value. $live: only the cheap ones (today).
     *
     * @param array<string, array<string, int>>|null $operations the day of operations(), when read already
     * @return array<string, array<string, int>>
     */
    public static function day(Carbon $day, bool $live, ?array $operations = null): array
    {
        $from = $day->copy()->startOfDay();
        $to = $from->copy()->addDay();
        $rows = [];
        // only "My insights" (at night): the numbers of the users, not those of the site
        $onlyMine = !$live && static::onlyMine();
        $add = function (string $metric, callable $count) use (&$rows, $live, $onlyMine) {
            if ($live && !in_array($metric, static::LIVE, true)) {
                return;
            }
            if ($onlyMine && !in_array($metric, static::USER_METRICS, true)) {
                return;
            }
            try {
                $values = $count();
            } catch (\Throwable $e) {
                \Log::warning('[Exment] insights: ' . $metric . ': ' . $e->getMessage());
                return;
            }
            $values = array_filter(array_map('intval', $values), function ($value) {
                return $value !== 0;
            });
            if (count($values) > 0) {
                $rows[$metric] = $values;
            }
        };

        $add('active_day', function () use ($from, $to) {
            return ['' => count(static::activeUsers($from, $to))];
        });
        $add('active_week', function () use ($from, $to) {
            return ['' => count(static::activeUsers($from->copy()->subDays(6), $to))];
        });
        $add('active_month', function () use ($from, $to) {
            return ['' => count(static::activeUsers($from->copy()->subDays(29), $to))];
        });
        $add('view_use', function () use ($from, $to) {
            if (!DataAccessLog::tableExists()) {
                return [];
            }
            return DataAccessLog::query()->whereNotNull('custom_view_id')->where('created_at', '>=', $from)->where('created_at', '<', $to)
                ->selectRaw('custom_view_id, count(*) as total')->groupBy('custom_view_id')->pluck('total', 'custom_view_id')->all();
        });
        // the rows and the bytes are of now: kept only with yesterday (a day counted again later keeps what it had)
        $lastNight = $from->eq(static::now()->startOfDay()->subDay());
        if ($lastNight || $live) {
            $add('table_rows', function () {
                return static::tableRows();
            });
            $add('storage', function () {
                return static::storage();
            });
        }
        $add('login', function () use ($from, $to) {
            if (!LoginLog::tableExists()) {
                return [];
            }
            return LoginLog::query()->where('created_at', '>=', $from)->where('created_at', '<', $to)
                ->whereIn('result', [LoginLog::RESULT_SUCCESS, LoginLog::RESULT_FAILURE, LoginLog::RESULT_LOCKOUT])
                ->selectRaw('result, count(*) as total')->groupBy('result')->pluck('total', 'result')->all();
        });
        $add('permission_change', function () use ($from, $to) {
            if (!PermissionChangeLog::tableExists()) {
                return [];
            }
            return ['' => PermissionChangeLog::query()->where('created_at', '>=', $from)->where('created_at', '<', $to)->count()];
        });
        // the operation log: one query for the two (none when read already)
        $operation = function (string $metric) use (&$operations, $from, $to) {
            if (!isset($operations)) {
                $operations = static::operations($from, $to)[$from->format('Y-m-d')];
            }
            return $operations[$metric] ?? [];
        };
        $add('admin_change', function () use ($operation) {
            return $operation('admin_change');
        });
        $add('plugin_use', function () use ($operation) {
            return $operation('plugin_use');
        });
        $add('mcp', function () use ($from, $to) {
            if (!McpLog::tableExists()) {
                return [];
            }
            return McpLog::query()->where('created_at', '>=', $from)->where('created_at', '<', $to)
                ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
        });
        $add('mcp_tool', function () use ($from, $to) {
            if (!McpLog::tableExists()) {
                return [];
            }
            return McpLog::query()->whereNotNull('tool')->where('created_at', '>=', $from)->where('created_at', '<', $to)
                ->selectRaw('tool, count(*) as total')->groupBy('tool')->pluck('total', 'tool')->all();
        });
        $add('mail', function () use ($from, $to) {
            return static::mails($from, $to);
        });
        $add('browser', function () use ($from, $to) {
            if (!BrowserLog::tableExists()) {
                return [];
            }
            return BrowserLog::query()->where('created_at', '>=', $from)->where('created_at', '<', $to)
                ->selectRaw('kind, sum(count) as total')->groupBy('kind')->pluck('total', 'kind')->all();
        });
        $add('browser_error', function () use ($from, $to) {
            if (!BrowserLog::tableExists()) {
                return [];
            }
            return BrowserLog::query()->whereIn('kind', [BrowserLog::KIND_ERROR, BrowserLog::KIND_REQUEST])
                ->where('created_at', '>=', $from)->where('created_at', '<', $to)
                ->selectRaw('path, sum(count) as total')->groupBy('path')->orderByDesc('total')->limit(static::TOP_PATHS)->pluck('total', 'path')->all();
        });
        $add('slow_page', function () use ($from, $to) {
            if (!BrowserLog::tableExists()) {
                return [];
            }
            return BrowserLog::query()->where('kind', BrowserLog::KIND_PAGE)->where('duration_ms', '>=', static::SLOW_PAGE_MS)
                ->where('created_at', '>=', $from)->where('created_at', '<', $to)
                ->selectRaw('path, sum(count) as total')->groupBy('path')->orderByDesc('total')->limit(static::TOP_PATHS)->pluck('total', 'path')->all();
        });
        // the numbers of each user, for "My insights" only, while it is used
        if (!$live && Features::enabled(static::MY_FEATURE)) {
            $add('user_view', function () use ($from, $to) {
                if (!DataAccessLog::tableExists()) {
                    return [];
                }
                $counts = [];
                DataAccessLog::query()->whereNotNull('custom_view_id')->whereNotNull('base_user_id')->where('via', '<>', DataAccessLog::VIA_SYSTEM)
                    ->where('created_at', '>=', $from)->where('created_at', '<', $to)
                    ->selectRaw('base_user_id, custom_view_id, count(*) as total')->groupBy('base_user_id', 'custom_view_id')->get()
                    ->each(function ($row) use (&$counts) {
                        $counts[intval($row->base_user_id) . '|' . intval($row->custom_view_id)] = intval($row->total);
                    });
                return $counts;
            });
            $add('user_file', function () use ($from, $to) {
                if (!\Schema::hasTable('file_audit_logs')) {
                    return [];
                }
                $counts = [];
                \DB::table('file_audit_logs')->whereIn('action', ['view', 'download'])->whereNotNull('user_id')->whereNotNull('node_id')
                    ->where('created_at', '>=', $from)->where('created_at', '<', $to)
                    ->selectRaw('user_id, node_id, count(*) as total')->groupBy('user_id', 'node_id')->get()
                    ->each(function ($row) use (&$counts) {
                        $counts[intval($row->user_id) . '|' . intval($row->node_id)] = intval($row->total);
                    });
                return $counts;
            });
            // the day is counted (the next night starts after it)
            $rows[static::USER_COUNTED] = ['' => 1];
        }
        $add('job', function () use ($from, $to) {
            if (!\Schema::hasTable(ScheduledJobRun::TABLE)) {
                return [];
            }
            return ScheduledJobRun::query()->where('started_at', '>=', $from)->where('started_at', '<', $to)
                ->whereIn('result', [ScheduledJobRun::RESULT_SUCCESS, ScheduledJobRun::RESULT_FAILED, ScheduledJobRun::RESULT_SKIPPED])
                ->selectRaw('result, count(*) as total')->groupBy('result')->pluck('total', 'result')->all();
        });
        $add('job_failed', function () use ($from, $to) {
            if (!\Schema::hasTable(ScheduledJobRun::TABLE)) {
                return [];
            }
            return ScheduledJobRun::query()->where('started_at', '>=', $from)->where('started_at', '<', $to)->where('result', ScheduledJobRun::RESULT_FAILED)
                ->selectRaw('job_key, count(*) as total')->groupBy('job_key')->pluck('total', 'job_key')->all();
        });
        return $rows;
    }

    /**
     * The users (base_user_id) who read or wrote data, or signed in, in [from, to).
     *
     * @return array<int, int>
     */
    public static function activeUsers(Carbon $from, Carbon $to): array
    {
        $ids = [];
        // the days counted into data_access_daily, and the rest from the log itself
        $summarized = DataAccessLogs::summarizedUntil();
        $rawFrom = $from->copy();
        if (DataAccessLog::tableExists() && isset($summarized) && $summarized->gte($from)) {
            $last = $summarized->copy()->addDay()->min($to);
            $ids = DataAccessDaily::query()->where('date', '>=', $from->format('Y-m-d'))->where('date', '<', $last->format('Y-m-d'))
                ->whereNotNull('base_user_id')->distinct()->pluck('base_user_id')->all();
            $rawFrom = $last;
        }
        if (DataAccessLog::tableExists() && $rawFrom->lt($to)) {
            $ids = array_merge($ids, DataAccessLog::query()->where('created_at', '>=', $rawFrom)->where('created_at', '<', $to)
                ->where('via', '<>', DataAccessLog::VIA_SYSTEM)->whereNotNull('base_user_id')->distinct()->pluck('base_user_id')->all());
        }
        if (LoginLog::tableExists()) {
            $ids = array_merge($ids, LoginLog::query()->where('result', LoginLog::RESULT_SUCCESS)->where('created_at', '>=', $from)->where('created_at', '<', $to)
                ->whereNotNull('base_user_id')->distinct()->pluck('base_user_id')->all());
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * The rows of each table: what the tuning counted tonight, else counted here.
     *
     * @return array<string, int>
     */
    protected static function tableRows(): array
    {
        $stats = DataStats::load();
        // the time of the count: seconds (or a date)
        $time = isset($stats) ? (is_numeric($stats['time']) ? Carbon::createFromTimestamp(intval($stats['time'])) : Carbon::parse(strval($stats['time']))) : null;
        if (isset($time) && $time->gt(static::now()->subHours(26)) && is_array($stats['tables'] ?? null)) {
            $rows = [];
            foreach ($stats['tables'] as $name => $table) {
                $rows[strval($name)] = intval(is_array($table) ? ($table['rows'] ?? 0) : 0);
            }
            return $rows;
        }
        $rows = [];
        foreach (\Exceedone\Exment\Model\CustomTable::allRecords() as $table) {
            try {
                $rows[strval($table->table_name)] = intval(getModelName($table)::query()->count());
            } catch (\Throwable $e) {
                // a table without its database table: skipped
            }
        }
        return $rows;
    }

    /**
     * The bytes of the attachments (what the tuning counted) and of the file server.
     *
     * @return array<string, int>
     */
    protected static function storage(): array
    {
        $bytes = [];
        $stats = DataStats::load();
        if (isset($stats) && is_array($stats['files'] ?? null)) {
            $bytes['attachments'] = intval($stats['files']['bytes'] ?? 0);
        }
        if (\Schema::hasTable('file_node_versions')) {
            $bytes['file_server'] = intval(\DB::table('file_node_versions')->sum('size'));
        }
        return $bytes;
    }

    /**
     * The operation log of [from, to), read by created_at (indexed), by the day: the changes (not
     * the reads) of the settings, by the page (admin_change), and the pages of the plugins opened,
     * by the plugin, its URL name (plugin_use). One query for the days, grouped by the day, the
     * path and the method.
     *
     * @return array<string, array{admin_change: array<string, int>, plugin_use: array<string, int>}> date => metric => key => count
     */
    public static function operations(Carbon $from, Carbon $to): array
    {
        $days = [];
        for ($day = $from->copy()->startOfDay(); $day->lt($to); $day->addDay()) {
            $days[$day->format('Y-m-d')] = ['admin_change' => [], 'plugin_use' => []];
        }
        $prefix = trim(strval(config('admin.route.prefix')), '/');
        $prefix = $prefix === '' ? '' : $prefix . '/';
        $plugins = $prefix . 'plugins/';
        $query = OperationLog::query()->toBase();
        /** @var \Exceedone\Exment\Database\Query\Grammars\GrammarInterface $grammar */
        $grammar = $query->getGrammar();
        $date = strval($grammar->getDateFormatString(new GroupCondition(GroupCondition::YMD), 'created_at', true));
        $query->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->where(function ($query) use ($plugins) {
                $query->where('method', '<>', 'GET')->orWhere('path', 'like', $plugins . '%');
            })
            // $date: SQL of the grammar (no value of a user)
            ->selectRaw($date . ' as day, path, method, count(*) as total')
            ->groupByRaw($date)->groupBy('path', 'method')->get()
            ->each(function ($row) use ($prefix, $plugins, &$days) {
                $day = substr(strval($row->day), 0, 10);
                if (!array_key_exists($day, $days)) {
                    return;
                }
                $path = strval($row->path);
                $total = intval($row->total);
                // the pages of the plugins, with any method ("like" of the database: any case)
                if (stripos($path, $plugins) === 0) {
                    $uri = explode('/', substr($path, strlen($plugins)))[0];
                    if ($uri !== '') {
                        $days[$day]['plugin_use'][$uri] = ($days[$day]['plugin_use'][$uri] ?? 0) + $total;
                    }
                }
                // the changes of the settings: not the reads
                if (strtoupper(strval($row->method)) === 'GET' || ($prefix !== '' && !str_starts_with($path, $prefix))) {
                    return;
                }
                $page = substr($path, strlen($prefix));
                foreach (static::ADMIN_PAGES as $name) {
                    if ($page === $name || str_starts_with($page, $name . '/')) {
                        $days[$day]['admin_change'][$name] = ($days[$day]['admin_change'][$name] ?? 0) + $total;
                        return;
                    }
                }
            });
        return $days;
    }

    /**
     * The calls with the users' API keys, counted on the keys: the count now less the count kept
     * the night before (api_key_total). Only the night after the day (the keys count until now).
     */
    protected static function keepApiKeyUse(Carbon $day): void
    {
        if (!$day->eq(static::now()->startOfDay()->subDay()) || !\Schema::hasTable('user_api_keys')) {
            return;
        }
        $date = $day->format('Y-m-d');
        $total = intval(UserApiKey::query()->sum('use_count'));
        $before = InsightDaily::query()->where('metric', 'api_key_total')->where('date', '<', $date)->orderByDesc('date')->value('value');
        InsightDaily::query()->where('date', $date)->whereIn('metric', ['api_key_total', 'api_key_use'])->delete();
        InsightDaily::query()->insert(['date' => $date, 'metric' => 'api_key_total', 'key' => '', 'value' => $total]);
        // the first night: no count to compare with
        if (isset($before) && $total > intval($before)) {
            InsightDaily::query()->insert(['date' => $date, 'metric' => 'api_key_use', 'key' => '', 'value' => $total - intval($before)]);
        }
    }

    /**
     * The mails of the day, sent and failed (the send log).
     *
     * @return array<string, int>
     */
    protected static function mails(Carbon $from, Carbon $to): array
    {
        $model = getModelName(SystemTableName::MAIL_SEND_LOG);
        $all = $model::query()->where('created_at', '>=', $from)->where('created_at', '<', $to)->count();
        if ($all === 0) {
            return [];
        }
        $failed = $model::query()->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->where(ValueKey::of(SystemTableName::MAIL_SEND_LOG, 'send_result'), \Exceedone\Exment\Notifications\Mail\MailChannel::RESULT_FAILED)->count();
        return ['sent' => $all - $failed, 'failed' => $failed];
    }

    // ============================================================ counted when it happens

    /** The metrics hit() counts (collect() leaves them). */
    public const HIT_METRICS = ['webhook_failed', 'api_key_refused', 'api_key_total', 'api_key_use'];

    /**
     * Count one now (a webhook not sent, a refused API key). Never fails the request.
     */
    public static function hit(string $metric, string $key = ''): void
    {
        try {
            if (!static::enabled()) {
                return;
            }
            $date = static::now()->format('Y-m-d');
            $key = static::key($key);
            $updated = InsightDaily::query()->where('date', $date)->where('metric', $metric)->where('key', $key)->increment('value');
            if ($updated === 0) {
                try {
                    InsightDaily::query()->insert(['date' => $date, 'metric' => $metric, 'key' => $key, 'value' => 1]);
                } catch (\Illuminate\Database\QueryException $e) {
                    // made by another request at the same time
                    InsightDaily::query()->where('date', $date)->where('metric', $metric)->where('key', $key)->increment('value');
                }
            }
        } catch (\Throwable $e) {
            \Log::debug('[Exment] insights: ' . $e->getMessage());
        }
    }

    /**
     * The keys of a metric as kept, the values of the keys the same once kept added up: two long
     * paths the same in the first 191 characters, or two keys different only in the case (or in
     * the spaces at the end), are one row for a database whose comparison ignores those (a *_ci
     * collation), and two rows would break the unique index (date, metric, key).
     *
     * @param array<mixed, mixed> $values key => value
     * @return array<int|string, int> the kept key (the first one met) => the sum
     */
    public static function keptKeys(array $values): array
    {
        $keys = [];
        $sums = [];
        foreach ($values as $key => $value) {
            $kept = static::key($key);
            $same = rtrim(mb_strtolower($kept), ' ');
            if (!array_key_exists($same, $keys)) {
                $keys[$same] = $kept;
                $sums[$same] = 0;
            }
            $sums[$same] += intval($value);
        }
        $result = [];
        foreach ($keys as $same => $kept) {
            $result[$kept] = $sums[$same];
        }
        return $result;
    }

    /** A key as kept (at most 191 characters). */
    public static function key(mixed $key): string
    {
        return mb_substr(strval($key), 0, 191);
    }
}
