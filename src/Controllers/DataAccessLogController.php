<?php

namespace Exceedone\Exment\Controllers;

use Carbon\Carbon;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DataAccessLog;
use Exceedone\Exment\Model\OperationLog;
use Exceedone\Exment\Services\LogManagement\LogPrivacy;
use Exceedone\Exment\Services\LogManagement\LogWriter;
use Exceedone\Exment\Services\Storage\ValueKey;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The reads and writes of the data (ISS00150, stage 3) in the log management, to read as
 * sentences: who did what to which data of which table, when and through what (a page, the API,
 * MCP). Found by the time, the user, the table, the kind, the way and the id of a data; a CSV of
 * what is found. The system administrators and the role groups with "Audit".
 */
class DataAccessLogController extends AdminControllerBase
{
    public const PAGE_ROWS = 100;

    /** The rows of a CSV at most. */
    public const CSV_ROWS = 100000;

    public function __construct()
    {
        $this->setPageInfo(exmtrans('data_access_log.header'), exmtrans('data_access_log.header'), exmtrans('data_access_log.description'), 'fa-database');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        if (!Permission::canAudit()) {
            abort(403);
        }
        $this->AdminContent($content);
        $filter = $this->filter($request);
        // the pages by the ids (not an offset: a page far back is as quick as the first)
        $before = ctype_digit(strval($request->get('before'))) ? intval($request->get('before')) : null;
        $after = is_null($before) && ctype_digit(strval($request->get('after'))) ? intval($request->get('after')) : null;
        $rows = collect();
        $older = false;
        $newer = false;
        if (DataAccessLog::tableExists()) {
            if (isset($after)) {
                // the page before (newer rows): read upward, shown newest first
                $rows = $this->query($filter)->where('id', '>', $after)->orderBy('id')->limit(static::PAGE_ROWS + 1)->get();
                $newer = $rows->count() > static::PAGE_ROWS;
                $rows = $rows->take(static::PAGE_ROWS)->reverse()->values();
                $older = true;
            } else {
                $query = $this->query($filter);
                if (isset($before)) {
                    $query->where('id', '<', $before);
                    $newer = true;
                }
                $rows = $query->orderByDesc('id')->limit(static::PAGE_ROWS + 1)->get();
                $older = $rows->count() > static::PAGE_ROWS;
                $rows = $rows->take(static::PAGE_ROWS);
            }
            if ($rows->isEmpty()) {
                $older = $newer = false;
            }
        }
        $names = static::names($rows);
        $query = array_filter($filter, fn ($v) => $v !== null && $v !== '');

        $content->row(view('exment::log_management.data_access', [
            'rows' => $rows,
            'filter' => $filter,
            'kinds' => DataAccessLog::KINDS,
            'vias' => DataAccessLog::VIAS,
            'tables' => CustomTable::allRecords()->sortBy('table_view_name')->mapWithKeys(fn ($t) => [$t->table_name => strval($t->table_view_name)])->all(),
            'prevUrl' => $newer ? admin_urls_query('log_management', 'data_access', $query + ['after' => $rows->first()->id]) : null,
            'nextUrl' => $older ? admin_urls_query('log_management', 'data_access', $query + ['before' => $rows->last()->id]) : null,
            'ip' => fn ($ip) => static::ip($ip),
            'csvUrl' => admin_urls_query('log_management', 'data_access.csv', $query),
            'url' => admin_urls('log_management', 'data_access'),
            'logUrl' => admin_url('log_management'),
            'sentence' => fn (DataAccessLog $row) => static::sentence($row, $names),
            'userName' => fn ($id) => $names['users'][$id] ?? (is_nullorempty($id) ? '-' : '#' . $id),
            'recordUrl' => function (DataAccessLog $row) use ($names): ?string {
                $table = $names['tables'][$row->custom_table_id] ?? null;
                return isset($table, $row->record_id) ? admin_urls('data', $table->table_name, $row->record_id) : null;
            },
            'historyUrl' => function (DataAccessLog $row) use ($names): ?string {
                $table = $names['tables'][$row->custom_table_id] ?? null;
                return isset($table, $row->record_id) ? admin_urls_query('log_management', 'audit', 'record', ['table' => $table->table_name, 'id' => $row->record_id]) : null;
            },
        ]));
        return $content;
    }

    /**
     * The CSV of what is found (CSV_ROWS at most, the newest first).
     */
    public function csv(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        if (!Permission::canAudit()) {
            abort(403);
        }
        $filter = $this->filter($request);
        $query = DataAccessLog::tableExists() ? $this->query($filter)->orderByDesc('id')->limit(static::CSV_ROWS) : null;
        $downloader = \Exment::user();
        $clientIp = $request->getClientIp();
        return response()->streamDownload(function () use ($query, $filter, $downloader, $clientIp) {
            $count = 0;
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_map(fn ($c) => strval(exmtrans('data_access_log.csv.' . $c)), ['created_at', 'user_code', 'user_name', 'kind', 'table', 'record_id', 'record', 'column', 'via', 'ip']));
            if (isset($query)) {
                foreach ($query->cursor()->chunk(1000) as $rows) {
                    $names = static::names($rows);
                    foreach ($rows as $row) {
                        $user = $names['user_values'][$row->base_user_id] ?? [];
                        $table = $names['tables'][$row->custom_table_id] ?? null;
                        fputcsv($out, array_map(fn ($v) => static::csvCell(strval($v)), [
                            optional($row->created_at)->format('Y-m-d H:i:s'),
                            $user['user_code'] ?? '',
                            $user['user_name'] ?? '',
                            exmtrans('audit_report.data_kind.' . $row->kind),
                            isset($table) ? $table->table_view_name : '#' . $row->custom_table_id,
                            $row->record_id,
                            $names['records'][$row->custom_table_id][$row->record_id] ?? '',
                            isset($row->custom_column_id) ? ($names['columns'][$row->custom_column_id] ?? '#' . $row->custom_column_id) : '',
                            exmtrans('audit_report.via.' . $row->via),
                            static::ip($row->ip),
                        ]));
                        $count++;
                    }
                }
            }
            fclose($out);
            static::recordDownload($downloader, $clientIp, $filter, $count);
        }, 'data_access_' . Carbon::now()->format('YmdHis') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * An address as the log management keeps them now (log_ip_mode): a row written before a
     * stricter mode is shown as the mode says. One already masked stays as it is.
     */
    public static function ip(?string $ip): ?string
    {
        if (is_null($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return $ip;
        }
        return LogPrivacy::ip($ip);
    }

    /**
     * The CSV taken, kept in the operation log (who, when, the conditions, the rows): a list of
     * who read what is itself something read. The conditions are kept as the operation log keeps
     * the input (LogPrivacy: the names only, unless the values are kept).
     *
     * @param mixed $user
     * @param array<string, string|null> $filter
     */
    protected static function recordDownload($user, ?string $ip, array $filter, int $count): void
    {
        try {
            $conditions = array_filter($filter, fn ($v) => $v !== null && $v !== '');
            LogWriter::insert(OperationLog::class, [
                'user_id' => isset($user) ? $user->id : 0,
                'path' => 'log_management/data_access.csv',
                'method' => 'GET',
                'ip' => LogPrivacy::ip($ip),
                'input' => json_encode([
                    'download' => 'data_access',
                    'conditions' => LogPrivacy::storeInput() ? $conditions : array_keys($conditions),
                    'rows' => $count,
                ], JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('[DataAccessLog] the record of the CSV: ' . get_class($e));
        }
    }

    /** A cell that a spreadsheet would read as a formula, as text. */
    protected static function csvCell(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $value : $value;
    }

    /**
     * The names of the users, tables, columns and data of rows, read once.
     *
     * @param iterable<DataAccessLog> $rows
     * @return array{users: array<int, string>, user_values: array<int, array<string, string>>, tables: array<int, CustomTable>, columns: array<int, string>, records: array<int, array<int, string>>}
     */
    protected static function names(iterable $rows): array
    {
        $rows = collect($rows);
        $out = ['users' => [], 'user_values' => [], 'tables' => [], 'columns' => [], 'records' => []];
        foreach (getModelName(SystemTableName::USER)::withTrashed()->whereIn('id', $rows->pluck('base_user_id')->filter()->unique()->values()->all())->get() as $user) {
            $code = strval(array_get($user->value ?? [], 'user_code'));
            $name = strval(array_get($user->value ?? [], 'user_name'));
            $out['users'][intval($user->id)] = trim($name . ($code !== '' ? ' (' . $code . ')' : ''));
            $out['user_values'][intval($user->id)] = ['user_code' => $code, 'user_name' => $name];
        }
        foreach ($rows->pluck('custom_table_id')->filter()->unique() as $tableId) {
            $table = CustomTable::getEloquent(intval($tableId));
            if (!isset($table)) {
                continue;
            }
            $out['tables'][intval($tableId)] = $table;
            $ids = $rows->where('custom_table_id', $tableId)->pluck('record_id')->filter()->unique()->values()->all();
            if (count($ids) === 0) {
                continue;
            }
            try {
                // the data deleted to the trash keep their label
                foreach (getModelName($table)::withTrashed()->whereIn('id', $ids)->get() as $record) {
                    $out['records'][intval($tableId)][intval($record->id)] = strval($record->getLabel());
                }
            } catch (\Throwable $e) {
                // a table that cannot be read now: the ids only
            }
        }
        foreach ($rows->pluck('custom_column_id')->filter()->unique() as $columnId) {
            $column = CustomColumn::getEloquent(intval($columnId));
            if (isset($column)) {
                $out['columns'][intval($columnId)] = strval($column->column_view_name);
            }
        }
        return $out;
    }

    /**
     * A row as a sentence: "A (a01) changed Customer X of the table Customers".
     *
     * @param array<string, mixed> $names
     */
    protected static function sentence(DataAccessLog $row, array $names): string
    {
        $table = $names['tables'][$row->custom_table_id] ?? null;
        $record = null;
        if (isset($row->record_id)) {
            $label = $names['records'][$row->custom_table_id][$row->record_id] ?? '';
            $record = trim($label) !== '' ? $label . ' (#' . $row->record_id . ')' : '#' . $row->record_id;
        }
        $kind = strval(exmtrans('audit_report.data_kind.' . $row->kind));
        if ($row->kind === DataAccessLog::KIND_REVEAL && isset($row->custom_column_id)) {
            $kind .= '（' . ($names['columns'][$row->custom_column_id] ?? '#' . $row->custom_column_id) . '）';
        }
        return strval(exmtrans(isset($record) ? 'data_access_log.sentence' : 'data_access_log.sentence_table', [
            'user' => $names['users'][$row->base_user_id] ?? (is_nullorempty($row->base_user_id) ? exmtrans('data_access_log.system') : '#' . $row->base_user_id),
            'table' => isset($table) ? strval($table->table_view_name) : '#' . $row->custom_table_id,
            'record' => $record ?? '',
            'kind' => $kind,
        ]));
    }

    /**
     * @return array{from: string|null, to: string|null, user: string|null, table: string|null, kind: string|null, via: string|null, record: string|null}
     */
    protected function filter(Request $request): array
    {
        $date = fn ($value): ?string => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2})?$/', $value) === 1 ? $value : null;
        $text = fn ($value): ?string => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 100) : null;
        $table = $request->get('table');
        $kind = $request->get('kind');
        $via = $request->get('via');
        $record = $request->get('record');
        return [
            'from' => $date($request->get('from')),
            'to' => $date($request->get('to')),
            'user' => $text($request->get('user')),
            'table' => is_string($table) && !is_null(CustomTable::getEloquent($table)) ? $table : null,
            'kind' => in_array($kind, DataAccessLog::KINDS, true) ? $kind : null,
            'via' => in_array($via, DataAccessLog::VIAS, true) ? $via : null,
            'record' => is_string($record) && ctype_digit($record) ? $record : null,
        ];
    }

    /**
     * @param array{from: string|null, to: string|null, user: string|null, table: string|null, kind: string|null, via: string|null, record: string|null} $filter
     * @return \Illuminate\Database\Eloquent\Builder<DataAccessLog>
     */
    protected function query(array $filter)
    {
        $query = DataAccessLog::query();
        if (isset($filter['from'])) {
            $query->where('created_at', '>=', Carbon::parse($filter['from']));
        }
        if (isset($filter['to'])) {
            // a day: to its end; a time: to the end of its minute
            $to = Carbon::parse($filter['to']);
            $query->where('created_at', '<', strlen($filter['to']) === 10 ? $to->addDay()->startOfDay() : $to->addMinute());
        }
        if (isset($filter['table'])) {
            $query->where('custom_table_id', CustomTable::getEloquent($filter['table'])->id);
        }
        if (isset($filter['kind'])) {
            $query->where('kind', $filter['kind']);
        }
        if (isset($filter['via'])) {
            $query->where('via', $filter['via']);
        }
        if (isset($filter['record'])) {
            $query->where('record_id', intval($filter['record']));
        }
        if (isset($filter['user'])) {
            $like = '%' . addcslashes($filter['user'], '%_\\') . '%';
            $ids = getModelName(SystemTableName::USER)::withTrashed()->where(function ($q) use ($like) {
                $q->where(ValueKey::of(SystemTableName::USER, 'user_code'), 'like', $like)->orWhere(ValueKey::of(SystemTableName::USER, 'user_name'), 'like', $like);
            })->limit(500)->pluck('id')->all();
            $query->whereIn('base_user_id', $ids);
        }
        return $query;
    }
}
