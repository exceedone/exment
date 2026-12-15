<?php

namespace Exceedone\Exment\Services\Tuning;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Storage\ConversionEligibility;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\PhysicalQueryRouting;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\SystemRequire\Tuning\DataStats;
use Exceedone\Exment\Services\SystemRequire\Tuning\ViewUsage;

/**
 * The estimates of the advice "data in regular (plain) columns" (ISS03088): for each large table
 * still in JSON, what its views would gain, how long the conversion would take and how much
 * bigger the table would be.
 *
 * Computed by the job that counts the data (exment:tuning-data, each night, or "Count now") and
 * kept with its counts (DataStats, key KEY): the pages only read what was kept, so no request
 * counts anything. The numbers are estimates, never measurements of the gain:
 *
 *  - the operations: only the columns that a converted table reads from a typed column count
 *    (PhysicalQueryRouting: numbers, dates, ...; text, select and multiple values stay in JSON),
 *    of this table, used by its views: the groups and the summaries of the summary views
 *    (aggregate), the sorts (sort), the filters (range: >, <, between on typed values). A filter or
 *    a sort by a column with a search index already uses that index: it is not counted. The gain
 *    of each operation is the band SPEEDUP, a general guide (no JSON extract and cast for each
 *    row), not measured on this site.
 *  - the time: the rows divided by the speed of the conversions done on this site (backfill and
 *    verification together, from the runs kept), up to twice as long; with no conversion done
 *    yet, by the band DEFAULT_ROWS_PER_SECOND.
 *  - the size: the JSON column is kept beside the plain columns, so the data grows up to about
 *    SIZE_FACTOR times (MySQL / MariaDB tell the size; the others: the factor only).
 */
class PlainColumnEstimate
{
    /** the key of the estimates in the counted data (DataStats) */
    public const KEY = 'plain_estimates';

    public const AGGREGATE = 'aggregate';
    public const SORT = 'sort';
    public const RANGE = 'range';

    /**
     * How many times faster each operation would be, at least and at most: a general guide.
     *
     * @var array<string, array{0: float, 1: float}>
     */
    public const SPEEDUP = [
        self::AGGREGATE => [2.0, 5.0],
        self::SORT => [1.5, 3.0],
        self::RANGE => [2.0, 5.0],
    ];

    /**
     * The rows converted each second (backfill and verification together) with no conversion
     * done on this site yet: the slowest and the fastest.
     *
     * @var array{0: int, 1: int}
     */
    public const DEFAULT_ROWS_PER_SECOND = [200, 1000];

    /** a speed measured on fewer rows than this is not used */
    public const MIN_MEASURED_ROWS = 1000;

    /** the data at most about so many times bigger (the JSON column is kept) */
    public const SIZE_FACTOR = 2;

    /**
     * The estimates of the large tables still in JSON, for the counted data.
     *
     * @param array<string, mixed> $stats what DataStats counted (with 'tables')
     * @return array<string, array<string, mixed>> table name => estimate
     */
    public static function collect(array $stats): array
    {
        $usage = new ViewUsage($stats);
        $large = $usage->largeTables();
        if (count($large) === 0) {
            return [];
        }
        try {
            $notJson = TableStorage::nonJsonTableIds();
        } catch (\Throwable $e) {
            $notJson = [];
        }
        $byTable = [];
        foreach ($usage->conditions() as $condition) {
            $byTable[$condition['table_id']][] = $condition;
        }
        $rate = static::measuredRate();
        $result = [];
        foreach ($large as $tableId => $rows) {
            if (in_array($tableId, $notJson, true)) {
                continue;
            }
            $table = CustomTable::getEloquent($tableId);
            if (!$table instanceof CustomTable) {
                continue;
            }
            $counts = (array) ($stats['tables'][$table->table_name] ?? []);
            $result[strval($table->table_name)] = static::estimate(
                $table,
                intval($rows),
                isset($counts['data_bytes']) ? intval($counts['data_bytes']) : null,
                isset($counts['index_bytes']) ? intval($counts['index_bytes']) : null,
                $byTable[$tableId] ?? [],
                $rate
            );
        }
        return $result;
    }

    /**
     * The estimate of one table.
     *
     * @param array<int, array{view_id: int, table_id: int, kind: string, use: string, column_id: int|null, column_table_id: int}> $conditions the conditions of its views
     * @param float|null $rate the rows converted each second on this site (null: not measured)
     * @return array<string, mixed>
     */
    public static function estimate(CustomTable $table, int $rows, ?int $dataBytes, ?int $indexBytes, array $conditions, ?float $rate): array
    {
        $operations = [static::AGGREGATE => [], static::SORT => [], static::RANGE => []];
        $views = [];
        foreach ($conditions as $condition) {
            $operation = static::operationOf($condition['use']);
            if (!isset($operation, $condition['column_id'])) {
                continue;
            }
            $column = CustomColumn::getEloquent($condition['column_id']);
            if (!$column instanceof CustomColumn || intval($column->custom_table_id) !== intval($table->id) || !static::readsTyped($column)) {
                continue;
            }
            // a filter or a sort by a column with a search index uses that index already
            if ($operation !== static::AGGREGATE && boolval($column->index_enabled)) {
                continue;
            }
            $operations[$operation][intval($column->id)] = strval($column->column_view_name);
            $views[$condition['view_id']] = true;
        }

        $result = [
            'table_id' => intval($table->id),
            'rows' => $rows,
            'views' => count($views),
            'operations' => [],
            'minutes' => static::minutes($rows, $rate),
            'rate_measured' => isset($rate),
            'size' => [
                'bytes' => isset($dataBytes) ? $dataBytes + intval($indexBytes) : null,
                'after_bytes' => isset($dataBytes) ? $dataBytes * static::SIZE_FACTOR + intval($indexBytes) : null,
                'factor' => static::SIZE_FACTOR,
            ],
            'blockers' => [],
        ];
        foreach ($operations as $operation => $columns) {
            $result['operations'][$operation] = count($columns) === 0 ? null : [
                'columns' => array_values($columns),
                'speedup' => static::SPEEDUP[$operation],
            ];
        }
        try {
            $result['blockers'] = ConversionEligibility::check($table)->blockerCodes();
        } catch (\Throwable $e) {
            // cannot tell: the conversion page tells
        }
        return $result;
    }

    protected static function operationOf(string $use): ?string
    {
        switch ($use) {
            case ViewUsage::GROUP:
            case ViewUsage::CHILD_SUMMARY:
                return static::AGGREGATE;
            case ViewUsage::SORT:
                return static::SORT;
            case ViewUsage::FILTER:
                return static::RANGE;
        }
        return null;
    }

    /** Whether a converted table reads the column from a typed column (not from the JSON). */
    public static function readsTyped(CustomColumn $column): bool
    {
        $type = PhysicalColumnType::of($column);
        return isset($type) && PhysicalQueryRouting::isRoutedType($type);
    }

    /**
     * The minutes of the conversion, at least and at most (at least 1).
     *
     * @return array{0: int, 1: int}
     */
    public static function minutes(int $rows, ?float $rate): array
    {
        if (isset($rate) && $rate > 0) {
            // measured on other tables (other columns): up to twice as long
            $low = $rows / $rate;
            $high = $low * 2;
        } else {
            $low = $rows / static::DEFAULT_ROWS_PER_SECOND[1];
            $high = $rows / static::DEFAULT_ROWS_PER_SECOND[0];
        }
        return [max(1, intval(ceil($low / 60))), max(1, intval(ceil($high / 60)))];
    }

    /**
     * The rows converted each second on this site (backfill and verification together), from the
     * runs completed; null with too few rows measured.
     */
    public static function measuredRate(): ?float
    {
        $seconds = [StorageRunRepository::KIND_BACKFILL => 0, StorageRunRepository::KIND_VERIFY => 0];
        $rows = $seconds;
        try {
            $runs = \DB::table(StorageRunRepository::RUNS)
                ->whereIn('kind', array_keys($seconds))
                ->where('status', StorageRunRepository::STATUS_COMPLETED)
                ->whereNotNull('started_at')->whereNotNull('finished_at')
                ->orderBy('id', 'desc')->limit(50)
                ->get(['kind', 'counts', 'started_at', 'finished_at']);
        } catch (\Throwable $e) {
            return null;
        }
        foreach ($runs as $run) {
            $kind = strval($run->kind);
            $took = intval(strtotime(strval($run->finished_at))) - intval(strtotime(strval($run->started_at)));
            $counted = intval((Projection::decode($run->counts) ?? [])['rows'] ?? 0);
            if (!isset($seconds[$kind]) || $took <= 0 || $counted <= 0) {
                continue;
            }
            $seconds[$kind] += $took;
            $rows[$kind] += $counted;
        }
        // each row is written once and verified once
        $perRow = 0.0;
        foreach ($seconds as $kind => $took) {
            if ($rows[$kind] < static::MIN_MEASURED_ROWS) {
                return null;
            }
            $perRow += $took / $rows[$kind];
        }
        return $perRow > 0 ? 1 / $perRow : null;
    }

    /**
     * The estimates kept by the last count (table name => estimate); empty when not counted.
     *
     * @param array<string, mixed>|null $stats what DataStats counted (null: read it)
     * @return array<string, array<string, mixed>>
     */
    public static function load(?array $stats = null): array
    {
        $stats = $stats ?? DataStats::load();
        $estimates = $stats[static::KEY] ?? [];
        return is_array($estimates) ? $estimates : [];
    }

    /**
     * The hint of the table settings page: the estimate of the table when the advice suggests
     * it, for a system administrator while the advice is on; null otherwise. Reads the kept
     * setting only (no count), and only on that page.
     *
     * @return array<string, mixed>|null
     */
    public static function hintFor(CustomTable $table): ?array
    {
        try {
            if (!Features::allowed(UsageMeter::FEATURE)) {
                return null;
            }
            $user = \Exment::user();
            if (!$user || !$user->hasPermission(Permission::SYSTEM)) {
                return null;
            }
            $estimate = static::load()[strval($table->table_name)] ?? null;
            if (!is_array($estimate) || !TableStorage::fromModel($table)->isJson()) {
                return null;
            }
            // almost no change expected (no view uses a typed column): nothing to suggest
            if (count(array_filter((array) ($estimate['operations'] ?? []))) === 0) {
                return null;
            }
            return $estimate + ['advice_url' => admin_urls('tuning', 'advice')];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * "N minutes ago" of a count, in minutes, hours or days.
     */
    public static function agoText(int $time, ?int $now = null): string
    {
        $minutes = max(0, intdiv(($now ?? time()) - $time, 60));
        if ($minutes < 60) {
            return strval(exmtrans('tuning.advice.ago_minutes', ['count' => $minutes]));
        }
        if ($minutes < 48 * 60) {
            return strval(exmtrans('tuning.advice.ago_hours', ['count' => intdiv($minutes, 60)]));
        }
        return strval(exmtrans('tuning.advice.ago_days', ['count' => intdiv($minutes, 24 * 60)]));
    }

    /**
     * The band of a gain as a text: "about 2-5 times".
     *
     * @param array{0: float, 1: float}|array<int, float|int> $band
     */
    public static function speedupText(array $band): string
    {
        $format = function ($value) {
            return rtrim(rtrim(number_format(floatval($value), 1), '0'), '.');
        };
        return strval(exmtrans('tuning.advice.estimate_speedup', ['low' => $format($band[0]), 'high' => $format($band[1])]));
    }

    /**
     * A size, rounded (an estimate: no decimals past the first, none from 10 up): "1.5 GB".
     */
    public static function bytesText(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $value = floatval($bytes);
        $i = 0;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }
        return ($value >= 10 || $i === 0 ? number_format(round($value)) : rtrim(rtrim(number_format($value, 1), '0'), '.')) . ' ' . $units[$i];
    }

    /**
     * The minutes as a text: "about 3-15 minutes".
     *
     * @param array<int, int> $minutes
     */
    public static function minutesText(array $minutes): string
    {
        if ($minutes[0] === $minutes[1]) {
            return strval(exmtrans('tuning.advice.estimate_minutes_one', ['count' => number_format($minutes[0])]));
        }
        return strval(exmtrans('tuning.advice.estimate_minutes', ['low' => number_format($minutes[0]), 'high' => number_format($minutes[1])]));
    }
}
