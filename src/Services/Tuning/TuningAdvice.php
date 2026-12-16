<?php

namespace Exceedone\Exment\Services\Tuning;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Services\Storage\ConversionSwitch;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\SystemRequire\Tuning\AttachmentTuning;
use Exceedone\Exment\Services\SystemRequire\Tuning\CacheDriverTuning;
use Exceedone\Exment\Services\SystemRequire\Tuning\DataStats;
use Exceedone\Exment\Services\SystemRequire\Tuning\DeletedRowsTuning;
use Exceedone\Exment\Services\SystemRequire\Tuning\LogSizeTuning;
use Exceedone\Exment\Services\SystemRequire\Tuning\QueueTuning;
use Exceedone\Exment\Services\SystemRequire\Tuning\TuningBase;
use Exceedone\Exment\Services\SystemRequire\Tuning\UnindexedColumnTuning;
use Exceedone\Exment\Services\SystemRequire\Tuning\ViewUsage;

/**
 * The performance advice (ISS03041): what would make this site faster, with how much it is used
 * (UsageMeter: the opens and the time of the last days) and how much data it reads (DataStats:
 * the rows counted each night). The fixes are those of the tuning page: the search index of a
 * column added in the background, the settings, the logs.
 */
class TuningAdvice
{
    /** the action that counts the data now (the scheduled job of exment:tuning-data) */
    public const ACTION_COUNT = 'advice_count';

    /**
     * the scheduled job that counts the data: its name in ScheduledJobs (the command, as
     * ScheduleStatus::taskName() gives it; "tuning_data" is only the key of its label)
     */
    public const COUNT_JOB = 'exment:tuning-data';

    /** how many of each are shown */
    public const SHOWN = 10;

    /** a notification read more than so many days ago is old */
    public const OLD_DAYS = 90;

    /** @var array<int, array<string, mixed>> */
    protected $usage;

    /** @var array<mixed>|null|false false: not read yet */
    protected $stats = false;

    /** @var array<string, int>|null view suuid => id */
    protected $viewIds;

    /** @var bool|null whether the conversion page can be opened */
    protected $conversionReachable;

    /**
     * @param array<int, array<string, mixed>>|null $usage UsageMeter::summary(), for the tests
     */
    public function __construct(?array $usage = null)
    {
        $this->usage = $usage ?? UsageMeter::summary();
    }

    /**
     * @return array<mixed>|null
     */
    protected function stats(): ?array
    {
        if ($this->stats === false) {
            $this->stats = DataStats::load();
        }
        return $this->stats;
    }

    /**
     * Whether the data was counted (exment:tuning-data, each night): the advice of the columns
     * and of the tables needs the rows of the tables. Not counted, it says so, not "none".
     */
    public function dataCounted(): bool
    {
        return $this->stats() !== null;
    }

    /** Whether anything was counted yet. */
    public function counted(): bool
    {
        return count($this->usage) > 0;
    }

    /**
     * The pages with the most time in all (opens × time).
     *
     * @return array<int, array<string, mixed>> the rows of UsageMeter::summary with 'table_name' and 'view_name'
     */
    public function slowPages(): array
    {
        $result = [];
        foreach (array_slice($this->usage, 0, static::SHOWN) as $row) {
            $table = $row['table'] !== '' ? CustomTable::getEloquent($row['table']) : null;
            $viewId = $this->viewId($row['view']);
            $view = isset($viewId) ? CustomView::getEloquent($viewId) : null;
            $result[] = $row + [
                'table_name' => $table instanceof CustomTable ? strval($table->table_view_name) : '',
                'view_name' => $view instanceof CustomView ? strval($view->view_view_name) : '',
            ];
        }
        return $result;
    }

    protected function viewId(string $suuid): ?int
    {
        if ($suuid === '') {
            return null;
        }
        if (!isset($this->viewIds)) {
            $suuids = array_values(array_filter(array_unique(array_column($this->usage, 'view'))));
            $this->viewIds = count($suuids) === 0 ? [] : CustomView::query()->whereIn('suuid', $suuids)->pluck('id', 'suuid')->map(function ($id) {
                return intval($id);
            })->all();
        }
        return $this->viewIds[$suuid] ?? null;
    }

    /**
     * The opens and the time of each view (by id) and of each table (by id), from the usage.
     *
     * @return array{views: array<int, array{count: int, total_ms: int}>, tables: array<int, array{count: int, total_ms: int}>}
     */
    protected function opens(): array
    {
        $views = [];
        $tables = [];
        $add = function (array &$to, int $id, array $row) {
            $to[$id] = [
                'count' => ($to[$id]['count'] ?? 0) + intval($row['count']),
                'total_ms' => ($to[$id]['total_ms'] ?? 0) + intval($row['total_ms']),
            ];
        };
        foreach ($this->usage as $row) {
            $viewId = $this->viewId(strval($row['view']));
            if (isset($viewId)) {
                $add($views, $viewId, $row);
            }
            if ($row['table'] !== '') {
                $table = CustomTable::getEloquent($row['table']);
                if ($table instanceof CustomTable) {
                    $add($tables, intval($table->id), $row);
                }
            }
        }
        return ['views' => $views, 'tables' => $tables];
    }

    /**
     * The columns of the large tables without a search index that the views filter, sort or group
     * by, and the reference columns, the most time of their views first: the index can be added
     * on the tuning page (UnindexedColumnTuning).
     *
     * @return array<int, array{id: int, table: string, column: string, rows: int, uses: array<int, string>, count: int, total_ms: int, avg_ms: int, choosable: bool}>
     */
    public function indexes(): array
    {
        $usage = new ViewUsage($this->stats());
        $columns = array_diff_key($usage->unindexedColumns(), UnindexedColumnTuning::pending());
        if (count($columns) === 0) {
            return [];
        }
        $byColumn = $usage->viewsByColumn();
        $opens = $this->opens();
        $choices = (new UnindexedColumnTuning())->getChoices() ?? [];
        $result = [];
        foreach ($columns as $id => $item) {
            $count = 0;
            $ms = 0;
            foreach ($byColumn[$id] ?? [] as $viewId) {
                $count += $opens['views'][$viewId]['count'] ?? 0;
                $ms += $opens['views'][$viewId]['total_ms'] ?? 0;
            }
            // a reference column joins on every page of its table
            if ($count === 0 && in_array(ViewUsage::REFERENCE, $item['uses'], true)) {
                $tableOpens = $opens['tables'][intval($item['table']->id)] ?? null;
                $count = $tableOpens['count'] ?? 0;
                $ms = $tableOpens['total_ms'] ?? 0;
            }
            $result[] = [
                'id' => intval($id),
                'table' => strval($item['table']->table_view_name),
                'column' => strval($item['column']->column_view_name),
                'rows' => intval($item['rows']),
                'uses' => $item['uses'],
                'count' => $count,
                'total_ms' => $ms,
                'avg_ms' => $count > 0 ? intval(round($ms / $count)) : 0,
                'choosable' => isset($choices[$id]),
            ];
        }
        usort($result, function ($a, $b) {
            return [$b['total_ms'], $b['rows']] <=> [$a['total_ms'], $a['rows']];
        });
        return array_slice($result, 0, static::SHOWN);
    }

    /**
     * The large tables used the most, still in JSON: their data in regular (plain) columns of the
     * database would be read faster. With the estimates kept by the count (PlainColumnEstimate,
     * ISS03088) and the link to the conversion page of the table when it can be opened; the
     * conversion itself is never started from the advice.
     *
     * @return array<int, array{table: string, table_id: int, rows: int, count: int, total_ms: int, avg_ms: int, estimate: array<string, mixed>|null, conversion_url: string|null}>
     */
    public function regularColumns(): array
    {
        $large = (new ViewUsage($this->stats()))->largeTables();
        if (count($large) === 0) {
            return [];
        }
        try {
            $notJson = TableStorage::nonJsonTableIds();
        } catch (\Throwable $e) {
            $notJson = [];
        }
        $estimates = PlainColumnEstimate::load($this->stats());
        $opens = $this->opens();
        $result = [];
        foreach ($large as $tableId => $rows) {
            if (in_array($tableId, $notJson, true)) {
                continue;
            }
            $table = CustomTable::getEloquent($tableId);
            if (!$table instanceof CustomTable) {
                continue;
            }
            $count = $opens['tables'][$tableId]['count'] ?? 0;
            $ms = $opens['tables'][$tableId]['total_ms'] ?? 0;
            $estimate = $estimates[strval($table->table_name)] ?? null;
            $result[] = [
                'table' => strval($table->table_view_name),
                'table_id' => intval($tableId),
                'rows' => intval($rows),
                'count' => $count,
                'total_ms' => $ms,
                'avg_ms' => $count > 0 ? intval(round($ms / $count)) : 0,
                'estimate' => is_array($estimate) ? $estimate : null,
                'conversion_url' => $this->conversionReachable() ? admin_url('storage_conversion/' . intval($tableId)) : null,
            ];
        }
        usort($result, function ($a, $b) {
            return [$b['total_ms'], $b['rows']] <=> [$a['total_ms'], $a['rows']];
        });
        return array_slice($result, 0, static::SHOWN);
    }

    /**
     * Whether the conversion page can be opened on this site (its switches, or a conversion
     * already used): otherwise the advice says what turns it on.
     */
    public function conversionReachable(): bool
    {
        if (!isset($this->conversionReachable)) {
            try {
                $this->conversionReachable = ConversionSwitch::pageReachable(ConversionSwitch::availability());
            } catch (\Throwable $e) {
                $this->conversionReachable = false;
            }
        }
        return $this->conversionReachable;
    }

    /**
     * When the data and the estimates were counted (a Unix time), null: not yet.
     */
    public function countedAt(): ?int
    {
        $stats = $this->stats();
        return isset($stats['time']) ? intval($stats['time']) : null;
    }

    /**
     * The whole advice as data, for exment:tuning --advice --json (ISS03088). Numbers and names
     * only; the estimates are marked as estimates.
     *
     * @return array<string, mixed>
     */
    public function toArray(?int $now = null): array
    {
        $countedAt = $this->countedAt();
        return [
            'counted' => $this->counted(),
            'data_counted' => $this->dataCounted(),
            'data_counted_at' => isset($countedAt) ? date(DATE_ATOM, $countedAt) : null,
            'data_counted_minutes_ago' => isset($countedAt) ? max(0, intdiv(($now ?? time()) - $countedAt, 60)) : null,
            'slow_pages' => $this->slowPages(),
            'indexes' => $this->indexes(),
            'regular_columns' => [
                'estimates_are' => 'estimates',
                'speedup_bands' => PlainColumnEstimate::SPEEDUP,
                'default_rows_per_second' => PlainColumnEstimate::DEFAULT_ROWS_PER_SECOND,
                'size_factor' => PlainColumnEstimate::SIZE_FACTOR,
                'conversion_reachable' => $this->conversionReachable(),
                'tables' => $this->regularColumns(),
            ],
            'old_data' => $this->oldData(),
            'settings' => $this->settings(),
        ];
    }

    /**
     * The old data that makes the database bigger: the notifications read OLD_DAYS ago, and the
     * items of the tuning page about the logs, the attachments and the deleted rows that warn.
     *
     * @return array<int, array{label: string, text: string, fix: string|null}>
     */
    public function oldData(): array
    {
        $result = [];
        try {
            $old = \DB::table('notify_navbars')->where('read_flg', true)->where('created_at', '<', Carbon::now()->subDays(static::OLD_DAYS))->count();
            if ($old > 0) {
                $result[] = [
                    'label' => exmtrans('tuning.advice.old_notifications'),
                    'text' => exmtrans('tuning.advice.old_notifications_text', ['count' => number_format($old), 'days' => static::OLD_DAYS]),
                    'fix' => null,
                ];
            }
        } catch (\Throwable $e) {
            // no table: nothing to say
        }
        foreach ([new LogSizeTuning(), new AttachmentTuning(), new DeletedRowsTuning()] as $item) {
            $this->addWarning($result, $item);
        }
        return $result;
    }

    /**
     * The settings left as at first: the cache (file) and the queue (sync).
     *
     * @return array<int, array{label: string, text: string, fix: string|null}>
     */
    public function settings(): array
    {
        $result = [];
        foreach ([new CacheDriverTuning(), new QueueTuning()] as $item) {
            $this->addWarning($result, $item);
        }
        return $result;
    }

    /**
     * @param array<int, array{label: string, text: string, fix: string|null}> $result
     */
    protected function addWarning(array &$result, TuningBase $item): void
    {
        try {
            if ($item->checkResult() === SystemRequireResult::OK) {
                return;
            }
            // the fix (lines of .env, commands) kept apart: shown with its lines
            $fix = $item->getFixText();
            $result[] = ['label' => $item->getLabel(), 'text' => trim(strval($item->getResultText())), 'fix' => is_null($fix) || trim($fix) === '' ? null : $fix];
        } catch (\Throwable $e) {
            // an item that cannot tell: not advice
        }
    }
}
