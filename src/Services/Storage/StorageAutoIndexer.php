<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Bounded automatic indexes on the typed columns of a table reading physical (Stage B; 02 §15.18).
 *
 * Candidates (deterministic, in column order): single-valued columns whose EXISTING index setting
 * is on (`index_enabled`) or that a view of the table filters or summarizes by (or groups an
 * aggregate view by; ISS00064 H-14). A view sorts only by a column Exment can sort by
 * (CustomItem::sortable(): the index setting on, single-valued - ColumnItem::setQuerySort skips the others),
 * so a sort counts only for such a column, which is a candidate through its index setting anyway; whose
 * physical type is one the current query routing reads from the
 * typed column (PhysicalQueryRouting::isRoutedType - numbers, dates, ids, yes/no; not strings,
 * which stay on the JSON shadow until D-6 - with exment.storage_text_on_pcol on, the text types too:
 * PhysicalTextSearch, mediumtext by a prefix of 255 characters), and whose key fits the engine. Multi-valued columns
 * have no typed column. The views are read as they are defined, and the budget below still bounds how
 * many indexes are made. One estimate is taken from the data: a column with few values (8 statuses, a few
 * assignees) gets no index or an index on (column, id) - see applyCardinality(). After the last index the
 * statistics of the table are refreshed (StorageStatistics).
 *
 * Budget (config exment.storage_auto_index_budget): required for the columns a view only filters, summarizes or
 * groups by. The columns of the search index (source 'setting'; the only columns a view can sort by) are indexed
 * without one, bounded by the engine limit only; when a budget is set it bounds all of them, made in the order
 * setting, view.
 * No approved limit exists (D-8 is open; column_index_enabled_count limits index-enabled columns,
 * not indexes of a table), so without it only the columns whose index setting is on get an index
 * (ISS00064 H-21: a converted table must not lose the indexes the user turned on; the engine limit
 * bounds them). Counting: every
 * secondary index of the value table as the schema reports it (Schema::getIndexes, primary key
 * excluded) - the generated column_<suuid> indexes of the index setting, system indexes
 * (parent_id, ...), manual indexes and earlier automatic ones alike. Creation is allowed while
 * count < min(budget, engine limit: 64 secondary indexes for InnoDB).
 *
 * An existing index whose FIRST column is the typed column (any name, manual or automatic) is
 * equivalent: no index is created. No index is ever dropped or replaced.
 *
 * One index per call (one per job). Protocol:
 *  1. claim under the exclusive storage lock: state physical_read / mode physical, no other
 *     index claim of the table in progress; an earlier claim is reconciled first from the actual
 *     schema (the index exists -> created; no index and older than the claim timeout ->
 *     abandoned; otherwise in progress -> nothing now). The claim is a run row (kind 'index').
 *  2. state re-read just before the DDL; changed -> skipped.
 *  3. CREATE INDEX outside any transaction (DDL commits implicitly; it is never assumed to roll
 *     back); the outcome is decided from the actual schema afterwards, also after an error.
 * Outcomes (run result + counts): created / skipped(reason) / failed(db error code); column
 * names, index names and codes only.
 *
 * The generated index columns (column_<suuid>, the index setting; filters of string columns such as select keep
 * reading them, PhysicalQueryRouting, D-6): at the end of the chain (nothing left to create, or the budget used
 * up) their index `index_column_<suuid>` is rebuilt as (column_<suuid>, deleted_at, id) under the same name, in one
 * ALTER (DROP INDEX + ADD INDEX: the old index stays when the statement fails) - see upgradeGeneratedIndexes(). Only
 * on a table reading physical, on MySQL 8+ and MariaDB 10.5+, not with exment.storage_auto_index_low_cardinality=off.
 * The number of indexes does not change (no budget). A table in JSON keeps the index on the column alone.
 *
 * Why deleted_at is in every index of a converted table (ISS00064, 1,000,000 rows, MariaDB 10.11, 2026-12-11): every
 * query of Exment has `deleted_at IS NULL`. With an index (column, id) MariaDB intersected it with the index of
 * deleted_at (index_merge, 2 distinct values, so it thought the condition halves the rows) and read 125,000 rows of
 * each: `status = x ... ORDER BY id DESC LIMIT 20` 0.8 s, COUNT(*) 0.83 s. With (column, deleted_at, id) both
 * conditions are one ref of that index, the rows come in the order of id (the page stops after 20 rows: 0.001 s)
 * and the count reads the index only (0.03 s); the deleted_at index adds nothing to it, so no index_merge. The id
 * after deleted_at keeps `ORDER BY column, id` in the order of the index (deleted_at is a constant there). MySQL
 * plans the same queries as a ref of that index too. See indexColumns().
 */
class StorageAutoIndexer
{
    public const KIND = 'index';
    /** The soft-delete column every query of a value table filters by (`deleted_at IS NULL`); part of each index. */
    public const SOFT_DELETE_COLUMN = 'deleted_at';
    public const CLAIM_TIMEOUT_SECONDS = 3600;

    /** @var ConversionAvailability */
    private $availability;

    public function __construct(ConversionAvailability $availability)
    {
        $this->availability = $availability;
    }

    /** The configured total-index budget, or null (automatic creation disabled). */
    public static function budget(): ?int
    {
        $budget = config('exment.storage_auto_index_budget');
        if ($budget === null || $budget === '' || !is_numeric($budget) || (int)$budget < 1) {
            return null;
        }
        return (int)$budget;
    }

    /**
     * The columns of the table that its views sort, filter, summarize or group by, as the views are defined:
     * column id => the uses ('sort', 'filter', 'summary', 'group'). Read-only; no view is run.
     *
     * @return array<int, array<int, string>>
     */
    public static function columnsUsedByViews(CustomTable $table): array
    {
        $own = [];
        foreach ($table->custom_columns_cache as $column) {
            $own[(int)$column->id] = true;
        }
        if (empty($own)) {
            return [];
        }
        $aggregate = \Exceedone\Exment\Enums\ViewKindType::AGGREGATE;
        $schema = DB::connection()->getSchemaBuilder();
        $used = [];
        $sources = [
            'custom_view_sorts' => ['sort', false],
            'custom_view_filters' => ['filter', false],
            'custom_view_summaries' => ['summary', false],
            'custom_view_columns' => ['group', true], // the columns of an aggregate view are what it groups by
        ];
        foreach ($sources as $name => [$use, $aggregateOnly]) {
            if (!$schema->hasTable($name)) {
                continue;
            }
            $query = DB::table($name)
                ->join('custom_views', 'custom_views.id', '=', $name . '.custom_view_id')
                ->where('custom_views.custom_table_id', $table->id)
                ->where($name . '.view_column_type', 0)
                ->whereIn($name . '.view_column_target_id', array_keys($own));
            if ($schema->hasColumn('custom_views', 'deleted_at')) {
                $query->whereNull('custom_views.deleted_at');
            }
            if ($schema->hasColumn($name, 'deleted_at')) {
                $query->whereNull($name . '.deleted_at');
            }
            if ($aggregateOnly) {
                $query->where('custom_views.view_kind_type', $aggregate);
            }
            foreach ($query->distinct()->pluck($name . '.view_column_target_id') as $id) {
                $used[(int)$id][] = $use;
            }
        }
        return $used;
    }

    /**
     * Read-only plan of the table's automatic indexes.
     *
     * @return array<string, mixed>
     */
    public function plan(CustomTable $table): array
    {
        $db_table_name = getDBTableName($table);
        $schema = DB::connection()->getSchemaBuilder();
        $budget = static::budget();
        $engineMax = PhysicalSchemaManager::driverFamily() === 'sqlsrv' ? PhysicalSchemaManager::SQLSRV_MAX_INDEXES : PhysicalSchemaManager::MYSQL_MAX_INDEXES;
        $keyMax = PhysicalSchemaManager::driverFamily() === 'sqlsrv' ? PhysicalSchemaManager::SQLSRV_MAX_KEY_BYTES : PhysicalSchemaManager::MYSQL_MAX_KEY_BYTES;

        $indexes = $schema->hasTable($db_table_name) ? $schema->getIndexes($db_table_name) : [];
        $columnsPresent = [];
        if ($schema->hasTable($db_table_name)) {
            foreach ($schema->getColumns($db_table_name) as $c) {
                $columnsPresent[(string)$c['name']] = strtolower($c['type_name']);
            }
        }
        $secondary = array_values(array_filter($indexes, function ($i) {
            return empty($i['primary']);
        }));
        $leading = [];
        foreach ($secondary as $i) {
            $first = $i['columns'][0] ?? null;
            if ($first !== null) {
                $leading[(string)$first][] = (string)$i['name'];
            }
        }

        $candidates = [];
        $usedByViews = static::columnsUsedByViews($table);
        foreach ($table->custom_columns_cache as $column) {
            $entry = self::candidateOf($column, $usedByViews[(int)$column->id] ?? [], $leading, $columnsPresent, $keyMax);
            if ($entry !== null) {
                $candidates[] = $entry;
            }
        }
        $candidates = $this->applyCardinality($db_table_name, $candidates);
        // made in this order: the search-index columns, the others (stable within each)
        $rank = ['setting' => 0, 'view' => 1];
        $order = array_keys($candidates);
        usort($order, function ($a, $b) use ($candidates, $rank) {
            return [$rank[$candidates[$a]['source']] ?? 2, $a] <=> [$rank[$candidates[$b]['source']] ?? 2, $b];
        });
        $candidates = array_map(function ($k) use ($candidates) {
            return $candidates[$k];
        }, $order);

        // Without a budget only the columns whose index setting is on (ISS00064 H-21: the user chose those
        // indexes, they had them before the conversion, so the typed column must not lose them; they are also the
        // only columns a view can sort by - a sort of 1,000,000 rows without an index read every row: 2-4 s on
        // 2026-12-10) are indexed; the engine limit is the only bound. The indexes of the columns a view only
        // filters, summarizes or groups by need the budget. With a budget, the budget bounds them all, in the order
        // above.
        $limit = min($budget ?? $engineMax, $engineMax);
        $hasOwn = false;
        foreach ($candidates as $c) {
            if (static::needsNoBudget($c) && $c['status'] === 'candidate') {
                $hasOwn = true;
            }
        }
        $generated = $this->generatedIndexes($table, $indexes, $columnsPresent);
        $hasUpgrade = false;
        foreach ($generated as $g) {
            if ($g['status'] === 'upgrade') {
                $hasUpgrade = true;
            }
        }
        return [
            'enabled' => $budget !== null || $hasOwn || $hasUpgrade,
            'disabled_reason' => $budget === null ? 'no_configured_budget' : null,
            'budget' => $budget,
            'engine_max' => $engineMax,
            'limit' => $limit,
            'existing' => count($secondary),
            'headroom' => max(0, $limit - count($secondary)),
            'sqlsrv_index_mode' => static::sqlServerIndexMode(),
            'candidates' => $candidates,
            'generated' => $generated,
        ];
    }

    /**
     * The entry of plan() for one column, or null when the column is no candidate at all (neither its index setting on
     * nor used by a view).
     *
     * @param array<int, string> $usedBy what the views of the table use the column for (columnsUsedByViews())
     * @param array<string, array<int, string>> $leading column => the indexes whose first column it is
     * @param array<string, string> $columnsPresent the columns of the table => their type
     * @return array<string, mixed>|null
     */
    private static function candidateOf(CustomColumn $column, array $usedBy, array $leading, array $columnsPresent, int $keyMax): ?array
    {
        $type = PhysicalColumnType::of($column);
        if (!static::sortable($column)) {
            // Exment never applies a view sort on a column it cannot sort by (CustomItem::sortable(),
            // ColumnItem::setQuerySort): an index for that sort would never be read
            $usedBy = array_values(array_diff($usedBy, ['sort']));
        }
        $source = $column->index_enabled ? 'setting' : 'view';
        $entry = ['column' => (string)$column->column_name, 'staging_column' => null, 'index_name' => null, 'status' => null,
            'source' => $source, 'used_by' => $usedBy,
            'shape' => 'single', 'cardinality' => null,
            'soft_delete' => isset($columnsPresent[self::SOFT_DELETE_COLUMN])];
        if (!$column->index_enabled && empty($usedBy)) {
            return null; // the index setting is on, or a view of the table uses the column (a sort only if sortable)
        }
        if ($type === null) {
            $entry['status'] = 'excluded_multivalue_or_unsupported';
        } elseif (!PhysicalQueryRouting::isRoutedType($type) && !PhysicalTextSearch::enabled()) {
            $entry['status'] = 'excluded_not_routed';
        } elseif (static::keyBytesOf($type) === null || static::keyBytesOf($type) > $keyMax) {
            $entry['status'] = 'excluded_key_type';
        } else {
            if (PhysicalTextSearch::isTextType($type)) {
                // a text column read from its typed column (exment.storage_text_on_pcol): mediumtext by its first
                // 255 characters, varchar(768) alone (3072 bytes: the whole key the engine allows)
                // (a varchar type may be a mediumtext: PhysicalSchemaManager::typedColumnsAsText)
                $isText = $type === PhysicalColumnType::MEDIUMTEXT || ($columnsPresent[PhysicalNaming::stagingColumn($column)] ?? '') === 'mediumtext';
                $entry['prefix'] = $isText ? PhysicalTextSearch::MEDIUMTEXT_INDEX_PREFIX : null;
                $entry['alone'] = $type === PhysicalColumnType::VARCHAR768 && !$isText;
            }
            $pcol = PhysicalNaming::stagingColumn($column);
            $entry['staging_column'] = $pcol;
            $entry['index_name'] = PhysicalNaming::stagingIndex($column);
            if (!isset($columnsPresent[$pcol])) {
                $entry['status'] = 'excluded_column_missing';
            } elseif (in_array($entry['index_name'], $leading[$pcol] ?? [], true)) {
                $entry['status'] = 'present';
            } elseif (!empty($leading[$pcol])) {
                $entry['status'] = 'equivalent_exists';
            } else {
                $entry['status'] = 'candidate';
            }
        }
        return $entry;
    }

    /**
     * Create at most one index.
     *
     * @return array{outcome: string, reason: string|null, index_name: string|null, remaining: int, generated?: array<string, string>}
     */
    public function runOnce(CustomTable $table): array
    {
        if (!$this->availability->isAvailable()) {
            throw new StorageConversionException('conversion is not available', ['missing' => $this->availability->missing()]);
        }
        DriverSupport::require(DriverSupport::AUTO_INDEX);
        $db_table_name = getDBTableName($table);
        $sqlsrvMode = static::sqlServerIndexMode();
        if ($sqlsrvMode === 'refused') {
            return ['outcome' => 'skipped', 'reason' => 'sqlsrv_online_index_unavailable', 'index_name' => null, 'remaining' => 0];
        }

        // 1. claim
        $claim = DB::transaction(function () use ($table) {
            $locked = TableStorage::lockedForTransition((int)$table->id);
            if ($locked->state() !== StorageState::PHYSICAL_READ || $locked->mode() !== StorageMode::PHYSICAL) {
                return ['outcome' => 'skipped', 'reason' => 'state_not_physical_read'];
            }
            $open = DB::table(StorageRunRepository::RUNS)->where('custom_table_id', $table->id)->where('kind', self::KIND)
                ->where('status', StorageRunRepository::STATUS_RUNNING)->lockForUpdate()->get();
            foreach ($open as $run) {
                $settled = $this->reconcile($table, $run);
                if ($settled === null) {
                    return ['outcome' => 'skipped', 'reason' => 'claim_in_progress'];
                }
            }
            $plan = $this->plan($table);
            $next = null;
            foreach ($plan['candidates'] as $c) {
                // no budget: only the columns of the index setting (see plan())
                if ($c['status'] === 'candidate' && ($plan['budget'] !== null || static::needsNoBudget($c))) {
                    $next = $c;
                    break;
                }
            }
            if ($next === null) {
                return ['outcome' => 'skipped', 'reason' => 'nothing_to_create'];
            }
            if ($plan['headroom'] < 1) {
                $this->record($table, $locked->generation(), $next, 'skipped', 'budget_exhausted');
                return ['outcome' => 'skipped', 'reason' => 'budget_exhausted', 'index_name' => $next['index_name']];
            }
            $runId = StorageRunRepository::create((int)$table->id, self::KIND, $locked->generation(), null);
            StorageRunRepository::update($runId, ['counts' => ['index_name' => $next['index_name'], 'column' => $next['column'], 'staging_column' => $next['staging_column'], 'shape' => $next['shape']]]);
            return ['outcome' => 'claimed', 'run_id' => $runId, 'next' => $next, 'generation' => $locked->generation()];
        });
        if ($claim['outcome'] !== 'claimed') {
            $upgraded = [];
            if (in_array($claim['reason'], ['nothing_to_create', 'budget_exhausted'], true)) {
                // the end of the chain of index jobs (the last one may have counted a candidate it may not create):
                // the generated index columns as (column, id), then fresh statistics of every index
                $upgraded = $this->upgradeGeneratedIndexes($table);
                $this->ensureChangedTimeIndex($table);
                StorageStatistics::refresh($table, 'indexes');
            }
            return ['outcome' => $claim['outcome'], 'reason' => $claim['reason'], 'index_name' => $claim['index_name'] ?? null, 'remaining' => $this->remaining($table), 'generated' => $upgraded];
        }
        $next = $claim['next'];
        $runId = (int)$claim['run_id'];
        $claim['sqlsrv_mode'] = $sqlsrvMode;

        // 2. state re-read right before the DDL
        $now = TableStorage::fresh($table);
        if ($now->state() !== StorageState::PHYSICAL_READ || $now->generation() !== (int)$claim['generation']) {
            $this->finish($runId, $next, 'skipped', 'state_changed');
            return ['outcome' => 'skipped', 'reason' => 'state_changed', 'index_name' => $next['index_name'], 'remaining' => $this->remaining($table)];
        }

        // 3. DDL outside any transaction, outcome from the actual schema
        $error = null;
        try {
            // the name may be taken by an index that was left without its column
            IndexesOfColumns::dropLeft($db_table_name, (string)$next['index_name']);
            self::createIndexDdl($db_table_name, $next, $claim['sqlsrv_mode']);
        } catch (\Illuminate\Database\QueryException $ex) {
            $error = PhysicalSchemaManager::dbErrorCode($ex);
        }
        // The name alone does not say that the column has its index. Nothing but an index that begins with the column takes it
        // off the list of the ones to make (plan()), and only then is the next job queued: the jobs come to an end.
        if (IndexesOfColumns::leads($db_table_name, (string)$next['index_name'], (string)$next['staging_column'])) {
            $this->finish($runId, $next, 'created', $error === null ? null : 'existed_after_error');
            $remaining = $this->remaining($table);
            $upgraded = [];
            if ($remaining === 0) {
                // the last index of the table: the generated index columns as (column, id), then the optimizer
                // sees them all with fresh statistics
                $upgraded = $this->upgradeGeneratedIndexes($table);
                $this->ensureChangedTimeIndex($table);
                StorageStatistics::refresh($table, 'indexes');
            }
            return ['outcome' => 'created', 'reason' => null, 'index_name' => $next['index_name'], 'remaining' => $remaining, 'generated' => $upgraded];
        }
        $this->finish($runId, $next, 'failed', $error ?? 'not_created');
        return ['outcome' => 'failed', 'reason' => $error ?? 'not_created', 'index_name' => $next['index_name'], 'remaining' => $this->remaining($table)];
    }

    /**
     * The CREATE INDEX of an entry of plan() (indexColumns(); a mediumtext typed column by its first characters; SQL
     * Server ONLINE when $sqlsrvMode is 'online'), with the short lock wait. Outside any transaction.
     *
     * @param array<string, mixed> $next
     */
    private static function createIndexDdl(string $db_table_name, array $next, ?string $sqlsrvMode): void
    {
        if ($sqlsrvMode === 'online') {
            // SQL Server: ONLINE = ON keeps the table readable/writable while the index builds
            $grammar = DB::connection()->getQueryGrammar();
            DdlLockTimeout::run(function () use ($grammar, $next, $db_table_name) {
                DB::statement('CREATE INDEX ' . $grammar->wrap($next['index_name']) . ' ON ' . $grammar->wrapTable($db_table_name)
                    . ' (' . implode(', ', array_map([$grammar, 'wrap'], static::indexColumns($next))) . ') WITH (ONLINE = ON)');
            });
        } elseif (!empty($next['prefix'])) {
            // a mediumtext typed column: an index on its first characters (the Blueprint has no prefix length)
            $grammar = DB::connection()->getQueryGrammar();
            $columns = [];
            foreach (static::indexColumns($next) as $i => $c) {
                $columns[] = $grammar->wrap($c) . ($i === 0 ? '(' . intval($next['prefix']) . ')' : '');
            }
            DdlLockTimeout::run(function () use ($grammar, $next, $db_table_name, $columns) {
                DB::statement('CREATE INDEX ' . $grammar->wrap($next['index_name']) . ' ON ' . $grammar->wrapTable($db_table_name)
                    . ' (' . implode(', ', $columns) . ')');
            });
        } else {
            DdlLockTimeout::run(function () use ($db_table_name, $next) {
                DB::connection()->getSchemaBuilder()->table($db_table_name, function (Blueprint $blueprint) use ($next) {
                    $blueprint->index(static::indexColumns($next), $next['index_name']);
                });
            });
        }
    }

    /** exment:update makes the sort columns (PhysicalTextSearch::sortKey) of tables with up to this many records itself. */
    public const SORT_COLUMNS_ON_UPDATE_ROWS = 100000;

    /** The index of the time of change is not made when fewer places than this are left for the ones of the columns. */
    public const PLACES_LEFT_FOR_COLUMNS = 8;

    /**
     * exment:update: the tables without the JSON copy made by a version whose long texts have no column to sort by. The ones
     * with few records get them now, the others are told (exment:storage-reindex makes them; until then a list sorted by
     * such a column reads every record, with the same order).
     *
     * @return array<int, string> the names of the tables left
     */
    public function makeSortColumnsOnUpdate(int $maxRows = self::SORT_COLUMNS_ON_UPDATE_ROWS): array
    {
        $left = [];
        if (!TableStorage::installed() || !PhysicalTextSearch::enabled()) {
            return $left;
        }
        foreach (CustomTable::query()->where('storage_mode', StorageMode::PHYSICAL)->where('storage_state', StorageState::CLEANED)->get() as $table) {
            if ($this->sortColumnsMissing($table) && !DB::table(getDBTableName($table))->offset($maxRows)->limit(1)->exists()) {
                $this->ensureSearchIndexes($table);
            }
            if ($this->sortColumnsMissing($table)) {
                // too many records, or refused now (the table in use): told
                $left[] = strval($table->table_name);
            }
        }
        return $left;
    }

    /**
     * exment:update: the empty index columns of the tables without the JSON copy made by an older version are taken away
     * (PhysicalSchemaManager::dropNeedlessIndexColumns): room for more columns in the row. Virtual columns: the records are
     * not copied. A table in use now is left for the next update; nothing depends on it.
     *
     * @return array<int, string> the names of the tables changed
     */
    public function dropNeedlessIndexColumnsOnUpdate(): array
    {
        $changed = [];
        if (!TableStorage::installed()) {
            return $changed;
        }
        $schema = app(PhysicalSchemaManager::class);
        foreach (CustomTable::query()->where('storage_mode', StorageMode::PHYSICAL)->where('storage_state', StorageState::CLEANED)->get() as $table) {
            try {
                if ($schema->dropNeedlessIndexColumns($table)) {
                    $changed[] = strval($table->table_name);
                }
            } catch (\Throwable $e) {
                Log::info("storage: the empty index columns of table {$table->id} were left (" . $e->getMessage() . ')');
            }
        }
        return $changed;
    }

    /**
     * exment:update: the index of the time of change of the tables that have none yet (ensureChangedTimeIndex()): the ones
     * with few records get it now, the others are told.
     *
     * @return array<int, string> the names of the tables left
     */
    public function makeChangedTimeIndexesOnUpdate(int $maxRows = self::SORT_COLUMNS_ON_UPDATE_ROWS): array
    {
        $left = [];
        if (!TableStorage::installed() || !in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            return $left;
        }
        foreach (CustomTable::query()->where('storage_mode', StorageMode::PHYSICAL)->where('storage_state', StorageState::PHYSICAL_READ)->get() as $table) {
            if (self::hasChangedTimeIndex(getDBTableName($table))) {
                continue;
            }
            if (DB::table(getDBTableName($table))->offset($maxRows)->limit(1)->exists() || strpos($this->ensureChangedTimeIndex($table), 'failed') === 0) {
                $left[] = strval($table->table_name);
            }
        }
        return $left;
    }

    /** Whether an index of the table begins with the time of change. */
    private static function hasChangedTimeIndex(string $db_table_name): bool
    {
        foreach (DB::connection()->getSchemaBuilder()->getIndexes($db_table_name) as $index) {
            if (strval($index['columns'][0] ?? '') === 'updated_at') {
                return true;
            }
        }
        return false;
    }

    /**
     * The index (updated_at, deleted_at) of a table with typed columns and the JSON copy (physical_read), for its list sorted
     * by the time of change; on a table in any other state it is taken away. The rows with the copy are the largest: 100,000
     * of them no longer fit a buffer pool of 256 MB, and the sort read every one from the disk (2026-12-25: 2.1-4.3 s, with the
     * index 0.14 s). A page with another condition does not walk it (StorageListIndexHint::indexesNotToWalk()).
     *
     * MySQL and MariaDB (the hint is theirs). The last places for an index are left to the columns of the search index.
     * Never refuses the change that called it: a failure is logged, and exment:storage-reindex makes it later.
     *
     * @return string created | present | dropped | skipped:<reason> | failed:<reason>
     */
    public function ensureChangedTimeIndex(CustomTable $table): string
    {
        $name = StorageListIndexHint::CHANGED_TIME_INDEX;
        try {
            if (!in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
                return 'skipped:driver';
            }
            $db_table_name = getDBTableName($table);
            $indexes = DB::connection()->getSchemaBuilder()->getIndexes($db_table_name);
            $storage = TableStorage::fresh($table);
            if ($storage->state() !== StorageState::PHYSICAL_READ || $storage->mode() !== StorageMode::PHYSICAL) {
                if (!in_array($name, array_column($indexes, 'name'), true)) {
                    return 'skipped:not_with_the_copy';
                }
                DdlLockTimeout::run(function () use ($db_table_name, $name) {
                    DB::connection()->getSchemaBuilder()->table($db_table_name, function (Blueprint $blueprint) use ($name) {
                        $blueprint->dropIndex($name);
                    });
                });
                return 'dropped';
            }
            if (self::hasChangedTimeIndex($db_table_name)) {
                return 'present';
            }
            $secondary = count(array_filter($indexes, fn ($index) => empty($index['primary'])));
            if ($secondary >= min(static::budget() ?? PHP_INT_MAX, PhysicalSchemaManager::MYSQL_MAX_INDEXES - self::PLACES_LEFT_FOR_COLUMNS)) {
                return 'skipped:budget_exhausted';
            }
            DdlLockTimeout::run(function () use ($db_table_name, $name) {
                DB::connection()->getSchemaBuilder()->table($db_table_name, function (Blueprint $blueprint) use ($name) {
                    $blueprint->index(['updated_at', self::SOFT_DELETE_COLUMN], $name);
                });
            });
            return 'created';
        } catch (\Throwable $ex) {
            Log::warning('storage: the index of the time of change was not made or not taken away (' . $ex->getMessage() . '); exment:storage-reindex does it', ['table_id' => $table->id]);
            return 'failed:' . ($ex instanceof \Illuminate\Database\QueryException ? PhysicalSchemaManager::dbErrorCode($ex) : 'error');
        } finally {
            StorageListIndexHint::forget();
        }
    }

    /** Whether a long text of a table without the JSON copy has no column to sort by, or one without its index. */
    private function sortColumnsMissing(CustomTable $table): bool
    {
        $db_table_name = getDBTableName($table);
        $made = \Exceedone\Exment\Services\SchemaColumns::generatedFromTyped($db_table_name);
        foreach ($table->custom_columns()->get() as $column) {
            /** @var CustomColumn $column */
            $name = PhysicalNaming::virtualColumn($column);
            if (PhysicalTextSearch::sortsByIndexColumn($column)
                && !(in_array($name, $made, true) && \Exceedone\Exment\Services\SchemaColumns::leadsIndex($db_table_name, $name))) {
                return true;
            }
        }
        return false;
    }

    /**
     * The indexes of the typed columns of the search index (index_enabled) of a table reading physical, made now when
     * missing (ensureSearchIndex() for each): a table just published (PhysicalTableInitializer), a table without the
     * JSON copy (cleaned) that the index jobs do not serve, exment:storage-reindex.
     *
     * @return array<string, string> column name => outcome of ensureSearchIndex()
     */
    public function ensureSearchIndexes(CustomTable $table): array
    {
        $out = [];
        // read now: a table just made has columns its cached list may not have yet
        foreach ($table->custom_columns()->get() as $column) {
            /** @var \Exceedone\Exment\Model\CustomColumn $column */
            if (!boolval($column->index_enabled) || $column->isMultipleEnabled()) {
                continue;
            }
            $out[(string)$column->column_name] = $this->ensureSearchIndex($table, $column);
        }
        return $out;
    }

    /**
     * The index of the typed column of one column of the search index (index_enabled, single-valued), made now when
     * the table reads physical (physical_read, cleaned) and the typed column has none: the free word search, the
     * search by a column and the sort of the column read it (`LIKE 'word%'`, `= ?`) instead of every row. Without it
     * a table whose typed columns are read (a new table physical only, the default of 8.0; a table whose index jobs
     * have not run) read every row once for each column of the search index.
     *
     * The same index as the index jobs make (plan(), indexColumns(): the typed column, deleted_at, id; a mediumtext
     * by its first 255 characters; a varchar(768) alone), bounded by the engine limit and the budget (when one is
     * set). The column with few values is not estimated here (the column is new or the table small; the index job and
     * exment:storage-reindex bring it to the mode later). Never refuses the change that called it: a failure (a busy
     * table, a refusal of the database) is written to the log and exment:storage-reindex makes the index later.
     *
     * @return string created | present | skipped:<reason> | failed:<reason>
     */
    public function ensureSearchIndex(CustomTable $table, CustomColumn $column): string
    {
        if (!boolval($column->index_enabled) || $column->isMultipleEnabled()) {
            return 'skipped:not_search_index';
        }
        try {
            if (!DriverSupport::supports(DriverSupport::AUTO_INDEX)) {
                return 'skipped:driver';
            }
            $sqlsrvMode = static::sqlServerIndexMode();
            if ($sqlsrvMode === 'refused') {
                return 'skipped:sqlsrv_online_index_unavailable';
            }
            $storage = TableStorage::fresh($table);
            if (!$storage->readsPhysical()) {
                return 'skipped:not_physical';
            }
            // a long text of a table without the JSON copy: the column it is sorted by
            $sortColumn = app(PhysicalSchemaManager::class)->ensureSortColumn($table, $column);
            $db_table_name = getDBTableName($table);
            $schema = DB::connection()->getSchemaBuilder();
            $indexes = $schema->getIndexes($db_table_name);
            $columnsPresent = [];
            foreach ($schema->getColumns($db_table_name) as $c) {
                $columnsPresent[(string)$c['name']] = strtolower($c['type_name']);
            }
            $leading = [];
            $secondary = 0;
            foreach ($indexes as $i) {
                if (!empty($i['primary'])) {
                    continue;
                }
                $secondary++;
                $first = $i['columns'][0] ?? null;
                if ($first !== null) {
                    $leading[(string)$first][] = (string)$i['name'];
                }
            }
            $family = PhysicalSchemaManager::driverFamily();
            $keyMax = $family === 'sqlsrv' ? PhysicalSchemaManager::SQLSRV_MAX_KEY_BYTES : PhysicalSchemaManager::MYSQL_MAX_KEY_BYTES;
            $engineMax = $family === 'sqlsrv' ? PhysicalSchemaManager::SQLSRV_MAX_INDEXES : PhysicalSchemaManager::MYSQL_MAX_INDEXES;
            $entry = self::candidateOf($column, [], $leading, $columnsPresent, $keyMax);
            if ($entry === null) {
                return 'skipped:not_search_index';
            }
            if (in_array($entry['status'], ['present', 'equivalent_exists'], true)) {
                return $sortColumn ? 'created' : 'present';
            }
            if ($entry['status'] !== 'candidate') {
                return 'skipped:' . $entry['status'];
            }
            $budget = static::budget();
            if ($secondary >= min($budget ?? $engineMax, $engineMax)) {
                Log::warning('storage: the index of a column of the search index was not made: no room for one more index', ['table_id' => $table->id, 'column' => $entry['column']]);
                return 'skipped:budget_exhausted';
            }
            $error = null;
            try {
                IndexesOfColumns::dropLeft($db_table_name, (string)$entry['index_name']);
                self::createIndexDdl($db_table_name, $entry, $sqlsrvMode);
            } catch (\Illuminate\Database\QueryException $ex) {
                $error = PhysicalSchemaManager::dbErrorCode($ex);
            }
            if (IndexesOfColumns::leads($db_table_name, (string)$entry['index_name'], (string)$entry['staging_column'])) {
                return 'created';
            }
            Log::warning('storage: the index of a column of the search index was not made; exment:storage-reindex makes it', ['table_id' => $table->id, 'column' => $entry['column'], 'db_error' => $error]);
            return 'failed:' . ($error ?? 'not_created');
        } catch (StorageConversionException $ex) {
            // a busy table (the short lock wait ended): the change goes on, the index is made later
            Log::warning('storage: the index of a column of the search index was not made (' . $ex->getMessage() . '); exment:storage-reindex makes it', ['table_id' => $table->id, 'column' => $column->column_name]);
            return 'failed:refused';
        }
    }

    /**
     * The key bytes of the index of a typed column: PhysicalColumnType::keyBytes, and with exment.storage_text_on_pcol
     * on the text types too (mediumtext by its first 255 characters: 1020 bytes).
     */
    public static function keyBytesOf(string $type): ?int
    {
        if (PhysicalTextSearch::enabled() && $type === PhysicalColumnType::MEDIUMTEXT) {
            return PhysicalTextSearch::MEDIUMTEXT_INDEX_PREFIX * 4;
        }
        return PhysicalColumnType::keyBytes($type);
    }

    /**
     * Whether Exment sorts a view by the column (CustomItem::sortable(): the index setting on and single-valued;
     * ColumnItem::setQuerySort skips a sort on any other column).
     */
    public static function sortable(CustomColumn $column): bool
    {
        return boolval($column->index_enabled) && !$column->isMultipleEnabled();
    }

    /**
     * Whether a candidate is indexed without a configured budget: its search index is on (which covers the
     * columns a view sorts by: only those are sortable).
     *
     * @param array<string, mixed> $candidate
     */
    public static function needsNoBudget(array $candidate): bool
    {
        return ($candidate['source'] ?? null) === 'setting';
    }

    /**
     * The columns of the index of a candidate:
     *  - the table has deleted_at (every value table): (typed column, deleted_at, id), whatever the shape - see the
     *    class comment (MariaDB intersected (column, id) with the deleted_at index; this one serves the filter, the
     *    page in the order of id and the count from the index alone);
     *  - otherwise the typed column, and the id after it for a column with few values (shape 'composite', see
     *    applyCardinality()).
     * With exment.storage_auto_index_low_cardinality=off: the typed column alone, as before.
     *
     * @param array<string, mixed> $entry
     * @return array<int, string>
     */
    public static function indexColumns(array $entry): array
    {
        $columns = [(string)$entry['staging_column']];
        if (static::lowCardinalityMode() === 'off' || !empty($entry['alone'])) {
            // a varchar(768) text column fills the whole key alone
            return $columns;
        }
        if (!empty($entry['soft_delete'])) {
            return array_merge($columns, [self::SOFT_DELETE_COLUMN, 'id']);
        }
        if (($entry['shape'] ?? 'single') === 'composite') {
            $columns[] = 'id';
        }
        return $columns;
    }

    /**
     * The columns of the index of a generated index column on a converted table: (column_<suuid>, deleted_at, id),
     * or (column_<suuid>, id) on a table without deleted_at.
     *
     * @return array<int, string>
     */
    public static function generatedIndexColumns(string $generatedColumn, bool $softDelete): array
    {
        return $softDelete ? [$generatedColumn, self::SOFT_DELETE_COLUMN, 'id'] : [$generatedColumn, 'id'];
    }

    /**
     * The automatic indexes already made (named PhysicalNaming::stagingIndex) whose shape is not what the code and
     * the mode of a column with few values ask for now (lowCardinalityMode(): changed, or a table converted before
     * the estimate, with another default or by an older version): an index the mode does not want ('none'), or an
     * index on other columns than indexColumns() ('rebuild', e.g. (column) or (column, id) made before deleted_at was
     * part of it). Estimated as plan() does for a new index. Nothing with exment.storage_auto_index_low_cardinality=off.
     *
     * @return array<int, array{index_name: string, column: string, has: array<int, string>, wants: string, columns: array<int, string>}> wants: 'none' | 'rebuild'
     */
    public function lowCardinalityMismatches(CustomTable $table): array
    {
        if (static::lowCardinalityMode() === 'off') {
            return [];
        }
        $db_table_name = getDBTableName($table);
        $has = [];
        foreach (DB::connection()->getSchemaBuilder()->getIndexes($db_table_name) as $i) {
            $has[(string)$i['name']] = array_map('strval', (array)$i['columns']);
        }
        $present = [];
        foreach ($this->plan($table)['candidates'] as $c) {
            if ($c['status'] === 'present' && isset($has[(string)$c['index_name']])) {
                // judged as if it were to be made now
                $present[] = ['status' => 'candidate'] + $c;
            }
        }
        $out = [];
        foreach ($this->applyCardinality($db_table_name, $present) as $c) {
            $columns = $has[(string)$c['index_name']];
            if ($c['status'] === 'excluded_low_cardinality') {
                $out[] = ['index_name' => (string)$c['index_name'], 'column' => (string)$c['column'], 'has' => $columns, 'wants' => 'none', 'columns' => []];
            } elseif ($columns !== static::indexColumns($c)) {
                $out[] = ['index_name' => (string)$c['index_name'], 'column' => (string)$c['column'], 'has' => $columns, 'wants' => 'rebuild', 'columns' => static::indexColumns($c)];
            }
        }
        return $out;
    }

    /**
     * Bring the automatic indexes of lowCardinalityMismatches() to their shape (a table reading physical; outside any
     * transaction, with the short lock wait): 'none' is dropped; 'rebuild' is rebuilt under the same name in one ALTER
     * on MySQL / MariaDB (rebuildIndexSql(): the old index stays when it fails) and dropped on SQL Server, where the
     * index chain (runOnce) then makes it again. Each change is kept in the history of the indexes of the table and
     * logged.
     *
     * @return array<string, string> index name => 'dropped' | 'rebuilt' | 'failed'
     */
    public function dropLowCardinalityMismatches(CustomTable $table): array
    {
        if (!$this->availability->isAvailable()) {
            throw new StorageConversionException('conversion is not available', ['missing' => $this->availability->missing()]);
        }
        $storage = TableStorage::fresh($table);
        if (DB::transactionLevel() > 0 || $storage->state() !== StorageState::PHYSICAL_READ) {
            return [];
        }
        $db_table_name = getDBTableName($table);
        $grammar = DB::connection()->getQueryGrammar();
        $family = PhysicalSchemaManager::driverFamily();
        $out = [];
        foreach ($this->lowCardinalityMismatches($table) as $m) {
            $code = null;
            $sql = $m['wants'] === 'rebuild' ? static::rebuildIndexSql($family, $grammar->wrapTable($db_table_name), $m['index_name'], $m['columns'], [$grammar, 'wrap']) : null;
            try {
                DdlLockTimeout::run(function () use ($db_table_name, $m, $sql) {
                    if ($sql !== null) {
                        DB::statement($sql);
                        return;
                    }
                    DB::connection()->getSchemaBuilder()->table($db_table_name, function (Blueprint $blueprint) use ($m) {
                        $blueprint->dropIndex($m['index_name']);
                    });
                });
            } catch (\Illuminate\Database\QueryException $ex) {
                $code = PhysicalSchemaManager::dbErrorCode($ex);
            }
            $now = $this->indexColumnsOf($db_table_name, $m['index_name']);
            if ($sql !== null) {
                $outcome = $now === $m['columns'] ? 'rebuilt' : 'failed';
            } else {
                $outcome = $now === null ? 'dropped' : 'failed';
            }
            $out[$m['index_name']] = $outcome;
            $this->record($table, $storage->generation(), ['index_name' => $m['index_name'], 'column' => $m['column'], 'shape' => $m['wants']],
                $outcome, $outcome !== 'failed' ? ($m['wants'] === 'none' ? 'low_cardinality_none' : 'shape_' . implode('_', $m['columns'])) : ($code ?? 'not_changed'));
            Log::info('storage: an automatic index was brought to its shape (' . static::lowCardinalityMode() . ')',
                ['table_id' => $table->id, 'index' => $m['index_name'], 'wants' => $m['wants'], 'columns' => $m['columns'], 'outcome' => $outcome, 'code' => $code]);
        }
        return $out;
    }

    /**
     * How a column with few values is indexed (config exment.storage_auto_index_low_cardinality):
     *  'composite' - the index is made on (column, id) when the user turned the search index on for it
     *                (a view sorting by it or not); a column a view only filters, summarizes or groups by gets none
     *  'skip'      - none for those either, except a column a view sorts by (search index on): (column, id)
     *  'off'       - no estimate: every candidate gets its index on the column alone (as before)
     * Not set (or not one of these): by the database, defaultLowCardinalityMode().
     */
    public static function lowCardinalityMode(): string
    {
        $mode = config('exment.storage_auto_index_low_cardinality');
        $mode = is_string($mode) ? strtolower(trim($mode)) : '';
        if (in_array($mode, ['composite', 'skip', 'off'], true)) {
            return $mode;
        }
        return static::defaultLowCardinalityMode(PhysicalSchemaManager::driverFamily());
    }

    /**
     * The mode when none is set (ISS00064, 1,000,000 rows, 2026-12-10, "=" on a user column with few values):
     * MariaDB 10.11 took 835 ms with the index (column, id), 882 ms with the index on the column alone and 354 ms
     * without an index (the primary key read backwards, stopping at the page): 'skip'. MySQL 8 took 0.4-0.5 s with
     * any of them and uses (column, id) for the sort: 'composite' (SQL Server too).
     */
    public static function defaultLowCardinalityMode(string $family): string
    {
        return $family === 'mariadb' ? 'skip' : 'composite';
    }

    /**
     * Columns with few values (ISS00064, 1,000,000 rows, 2026-12-10). An index on a column of 8 statuses or a few
     * assignees matches 1/8 or more of the table. With such an index MariaDB 10.11 filtered a list
     * (`status = x ... ORDER BY id DESC LIMIT 20`) in 1.0-1.2 s (status) and 4.4 s (assignee) where MySQL 8 took
     * 0.3 s: it reads the matching rows through the index instead of the primary key backwards, stopping after the
     * page (to be confirmed with EXPLAIN on the measurement machine). So:
     *  - such a column gets no index when only a view filters, summarizes or groups by it: the filter of a list is
     *    then answered from the primary key (newest first, stops at the page), as on a table in JSON without the
     *    search index; only the first count of the pages scans (it is kept afterwards, ExtendedBuilder);
     *  - when the user turned the search index on (H-21: the converted table keeps it; only such a column is sorted
     *    by a view), the
     *    index is (column, id): the id is an explicit part of the key, so `column = x ORDER BY id` and
     *    `ORDER BY column, id` (every list is sorted by id last, ExtendedBuilder) are read in the order of the index
     *    and stop at the page, on every engine, without relying on the engine adding the primary key to the
     *    index (InnoDB does: MySQL plans the same as with (column), nothing lost there).
     * The estimate: the first N rows of the primary key (exment.storage_auto_index_low_cardinality_sample, 10,000),
     * their non-empty values counted and the distinct ones among them - one query for every candidate of the table.
     * Few values: at least ..._min_rows (1,000) non-empty values and distinct / non-empty < ..._ratio (0.01).
     * A sparse column (mostly empty) is not "few values": its index finds the few rows that have one.
     *
     * @param array<int, array<string, mixed>> $candidates
     * @return array<int, array<string, mixed>>
     */
    private function applyCardinality(string $db_table_name, array $candidates): array
    {
        $mode = static::lowCardinalityMode();
        if ($mode === 'off') {
            return $candidates;
        }
        $columns = [];
        foreach ($candidates as $c) {
            if ($c['status'] === 'candidate') {
                $columns[] = (string)$c['staging_column'];
            }
        }
        $stats = static::sampleCardinality($db_table_name, $columns);
        $ratio = (float)config('exment.storage_auto_index_low_cardinality_ratio', 0.01);
        $minRows = max(1, (int)config('exment.storage_auto_index_low_cardinality_min_rows', 1000));
        foreach ($candidates as $k => $c) {
            $s = $stats[(string)$c['staging_column']] ?? null;
            if ($c['status'] !== 'candidate' || $s === null) {
                continue;
            }
            $candidates[$k]['cardinality'] = $s;
            $low = $s['non_empty'] >= $minRows && $s['distinct'] < $s['non_empty'] * $ratio;
            if (!$low) {
                continue;
            }
            $sorted = in_array('sort', (array)$c['used_by'], true);
            if ($sorted || ($mode === 'composite' && $c['source'] === 'setting')) {
                $candidates[$k]['shape'] = 'composite';
            } else {
                $candidates[$k]['status'] = 'excluded_low_cardinality';
            }
        }
        return $candidates;
    }

    /**
     * The non-empty and the distinct values of $columns among the first N rows of the table, in one query.
     * Empty when the sample cannot be read (the decision then keeps the plain index, as before).
     *
     * @param array<int, string> $columns
     * @return array<string, array{non_empty: int, distinct: int}>
     */
    public static function sampleCardinality(string $db_table_name, array $columns): array
    {
        if (empty($columns)) {
            return [];
        }
        $sample = max(1, (int)config('exment.storage_auto_index_low_cardinality_sample', 10000));
        $grammar = DB::connection()->getQueryGrammar();
        $selects = [];
        foreach (array_values($columns) as $i => $column) {
            $w = $grammar->wrap($column);
            // $w is a column name wrapped by the query grammar, $i an index: not user input
            // @phpstan-ignore argument.type
            $selects[] = new \Illuminate\Database\Query\Expression("COUNT($w) AS n$i");
            // @phpstan-ignore argument.type
            $selects[] = new \Illuminate\Database\Query\Expression("COUNT(DISTINCT $w) AS d$i");
        }
        try {
            $inner = DB::table($db_table_name)->select($columns)->orderBy('id')->limit($sample);
            $row = (array)DB::query()->fromSub($inner, 'sample_rows')->select($selects)->first();
        } catch (\Throwable $ex) {
            return [];
        }
        $out = [];
        foreach (array_values($columns) as $i => $column) {
            $out[$column] = ['non_empty' => (int)($row["n$i"] ?? 0), 'distinct' => (int)($row["d$i"] ?? 0)];
        }
        return $out;
    }

    /**
     * Whether the engine gets the generated index columns as (column_<suuid>, id): MySQL 8.0+ and MariaDB 10.5+.
     * Not SQL Server (its index columns are made by its own grammar), not older versions, not an unknown version.
     */
    public static function supportsCompositeGeneratedIndex(string $family, ?string $serverVersion): bool
    {
        $version = static::parseServerVersion($serverVersion);
        if ($version === null) {
            return false;
        }
        if ($family === 'mysql') {
            return version_compare($version, '8.0.0', '>=');
        }
        if ($family === 'mariadb') {
            return version_compare($version, '10.5.0', '>=');
        }
        return false;
    }

    /**
     * The version number of a server version string ('8.0.36', '10.11.6-MariaDB-1:10.11.6+maria~ubu2204',
     * '5.5.5-10.11.6-MariaDB': the 5.5.5- some MariaDB servers put first for old clients is not the version).
     */
    public static function parseServerVersion(?string $serverVersion): ?string
    {
        $v = trim((string)$serverVersion);
        if (stripos($v, 'mariadb') !== false && strpos($v, '5.5.5-') === 0) {
            $v = substr($v, 6);
        }
        if (!preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?/', $v, $m)) {
            return null;
        }
        return $m[1] . '.' . $m[2] . '.' . ($m[3] ?? '0');
    }

    /**
     * The statement that rebuilds an index on $columns under the same name (a generated index column as
     * (column_<suuid>, deleted_at, id), an automatic index of a typed column as indexColumns()), or null where it is
     * not made (SQL Server). One ALTER: the old index is dropped only together with the new one being added (a
     * failure leaves the table as it was). The same statement on MySQL and MariaDB; the engine picks the online way
     * (both build a secondary index, also of a virtual column, in place, with writes allowed).
     *
     * @param array<int, string> $columns
     * @param callable(string): string $wrap the grammar's wrap of a column / index name
     */
    public static function rebuildIndexSql(string $family, string $wrappedTable, string $index, array $columns, callable $wrap): ?string
    {
        if (!in_array($family, ['mysql', 'mariadb'], true) || empty($columns)) {
            return null;
        }
        return 'ALTER TABLE ' . $wrappedTable . ' DROP INDEX ' . $wrap($index) . ', ADD INDEX ' . $wrap($index)
            . ' (' . implode(', ', array_map($wrap, array_values($columns))) . ')';
    }

    /** The version string of the connected server, or null. */
    private static function serverVersion(): ?string
    {
        try {
            return strval(DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION));
        } catch (\Throwable $ex) {
            return null;
        }
    }

    /**
     * The generated index columns of the columns whose index setting is on, and the shape of their index (the shape
     * wanted: generatedIndexColumns(), (column_<suuid>, deleted_at, id) on a value table):
     *  'composite'          - the shape wanted already
     *  'upgrade'            - (column_<suuid>) alone, or (column_<suuid>, id) made by an earlier version: rebuilt to
     *                         the shape wanted at the end of the chain (and by exment:storage-reindex)
     *  'missing'            - no generated column or no index of that name (nothing is made here)
     *  'other_shape'        - an index of that name on other columns (left alone)
     *  'unsupported_engine' - SQL Server, MySQL before 8.0, MariaDB before 10.5
     *  'off'                - exment.storage_auto_index_low_cardinality = off (indexes as before)
     *
     * @param array<int, array<string, mixed>> $indexes Schema::getIndexes of the table
     * @param array<string, string> $columnsPresent
     * @return array<int, array{column: string, generated_column: string, index_name: string, status: string, columns: array<int, string>, has: array<int, string>}>
     */
    private function generatedIndexes(CustomTable $table, array $indexes, array $columnsPresent): array
    {
        $byName = [];
        foreach ($indexes as $i) {
            $byName[(string)$i['name']] = array_map('strval', (array)($i['columns'] ?? []));
        }
        $family = PhysicalSchemaManager::driverFamily();
        $supported = null;
        $out = [];
        foreach ($table->custom_columns_cache as $column) {
            if (!$column->index_enabled) {
                continue;
            }
            $name = PhysicalNaming::virtualColumn($column);
            $index = "index_$name";
            $wanted = static::generatedIndexColumns($name, isset($columnsPresent[self::SOFT_DELETE_COLUMN]));
            $entry = ['column' => (string)$column->column_name, 'generated_column' => $name, 'index_name' => $index, 'status' => 'missing', 'columns' => $wanted, 'has' => []];
            if (!isset($columnsPresent[$name]) || !isset($byName[$index])) {
                $out[] = $entry;
                continue;
            }
            $columns = $byName[$index];
            $entry['has'] = $columns;
            if ($columns === $wanted) {
                $entry['status'] = 'composite';
            } elseif (!in_array($columns, [[$name], [$name, 'id']], true)) {
                $entry['status'] = 'other_shape';
            } elseif (static::lowCardinalityMode() === 'off') {
                $entry['status'] = 'off';
            } else {
                if ($supported === null) {
                    $supported = static::supportsCompositeGeneratedIndex($family, $family === 'sqlsrv' ? null : self::serverVersion());
                }
                $entry['status'] = $supported ? 'upgrade' : 'unsupported_engine';
            }
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * Rebuild the index of each generated index column of a table reading physical as (column, deleted_at, id) - see
     * generatedIndexes(). Outside any transaction, with the short lock wait. A failure keeps the index as it was
     * (one statement) and is logged (error code only); the next end of the chain tries again.
     *
     * @return array<string, string> index name => 'upgraded' | 'failed'
     */
    public function upgradeGeneratedIndexes(CustomTable $table): array
    {
        if (DB::transactionLevel() > 0 || TableStorage::fresh($table)->state() !== StorageState::PHYSICAL_READ) {
            return [];
        }
        $db_table_name = getDBTableName($table);
        $schema = DB::connection()->getSchemaBuilder();
        if (!$schema->hasTable($db_table_name)) {
            return [];
        }
        $present = [];
        foreach ($schema->getColumns($db_table_name) as $c) {
            $present[(string)$c['name']] = strtolower($c['type_name']);
        }
        $grammar = DB::connection()->getQueryGrammar();
        $family = PhysicalSchemaManager::driverFamily();
        $out = [];
        foreach ($this->generatedIndexes($table, $schema->getIndexes($db_table_name), $present) as $g) {
            if ($g['status'] !== 'upgrade') {
                continue;
            }
            $sql = static::rebuildIndexSql($family, $grammar->wrapTable($db_table_name), $g['index_name'], $g['columns'], [$grammar, 'wrap']);
            if ($sql === null) {
                continue;
            }
            $code = null;
            try {
                DdlLockTimeout::run(function () use ($sql) {
                    DB::statement($sql);
                });
            } catch (\Illuminate\Database\QueryException $ex) {
                $code = PhysicalSchemaManager::dbErrorCode($ex);
            }
            $columns = $this->indexColumnsOf($db_table_name, $g['index_name']);
            if ($columns === $g['columns']) {
                $out[$g['index_name']] = 'upgraded';
                Log::info('storage: the index of a generated index column is now (' . implode(', ', $g['columns']) . ')', ['table_id' => $table->id, 'index' => $g['index_name']]);
            } else {
                $out[$g['index_name']] = 'failed';
                Log::warning('storage: the index of a generated index column was kept as it was', ['table_id' => $table->id, 'index' => $g['index_name'], 'code' => $code, 'present' => $columns !== null]);
            }
        }
        return $out;
    }

    /**
     * How an index may be built on SQL Server (null on other drivers):
     *  - 'online'  : the engine edition supports CREATE INDEX ... WITH (ONLINE = ON)
     *                (SERVERPROPERTY('EngineEdition') 3 = Enterprise/Developer/Evaluation,
     *                5 = Azure SQL Database, 8 = Azure SQL Managed Instance);
     *  - 'offline' : other editions, only with exment.storage_auto_index_sqlsrv_allow_offline
     *                (an offline build blocks the table - operate it in a maintenance window);
     *  - 'refused' : other editions without that setting.
     */
    public static function sqlServerIndexMode(): ?string
    {
        if (PhysicalSchemaManager::driverFamily() !== 'sqlsrv') {
            return null;
        }
        try {
            $edition = (int)(DB::selectOne("SELECT CAST(SERVERPROPERTY('EngineEdition') AS int) AS e")->e ?? 0);
        } catch (\Throwable $ex) {
            $edition = 0;
        }
        if (in_array($edition, [3, 5, 8], true)) {
            return 'online';
        }
        return boolval(config('exment.storage_auto_index_sqlsrv_allow_offline', false)) ? 'offline' : 'refused';
    }

    /**
     * Settle an earlier claim from the actual schema. Returns null while it may still be running.
     *
     * @param \stdClass $run
     */
    private function reconcile(CustomTable $table, $run): ?string
    {
        $counts = Projection::decode($run->counts ?? null) ?? [];
        $name = (string)($counts['index_name'] ?? '');
        if ($name !== '' && IndexesOfColumns::leads(getDBTableName($table), $name, (string)($counts['staging_column'] ?? ''))) {
            $this->finish((int)$run->id, $counts, 'created', 'reconciled');
            return 'created';
        }
        $age = time() - strtotime((string)$run->started_at);
        if ($age > (int)config('exment.storage_auto_index_claim_timeout', self::CLAIM_TIMEOUT_SECONDS)) {
            $this->finish((int)$run->id, $counts, 'failed', 'abandoned');
            return 'abandoned';
        }
        return null;
    }

    /**
     * The columns of the index $name of the table, or null when there is none.
     *
     * @return array<int, string>|null
     */
    private function indexColumnsOf(string $db_table_name, string $name): ?array
    {
        foreach (DB::connection()->getSchemaBuilder()->getIndexes($db_table_name) as $i) {
            if ((string)$i['name'] === $name) {
                return array_map('strval', (array)$i['columns']);
            }
        }
        return null;
    }

    private function remaining(CustomTable $table): int
    {
        $plan = $this->plan($table);
        if (!$plan['enabled'] || $plan['headroom'] < 1) {
            return 0;
        }
        return count(array_filter($plan['candidates'], function ($c) use ($plan) {
            return $c['status'] === 'candidate' && ($plan['budget'] !== null || static::needsNoBudget($c));
        }));
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function record(CustomTable $table, int $generation, array $entry, string $outcome, ?string $reason): void
    {
        $runId = StorageRunRepository::create((int)$table->id, self::KIND, $generation, null);
        $this->finish($runId, $entry, $outcome, $reason);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function finish(int $runId, array $entry, string $outcome, ?string $reason): void
    {
        StorageRunRepository::update($runId, [
            'status' => StorageRunRepository::STATUS_COMPLETED,
            'result' => $outcome,
            'counts' => [
                'index_name' => $entry['index_name'] ?? null,
                'column' => $entry['column'] ?? null,
                'staging_column' => $entry['staging_column'] ?? null,
                'shape' => $entry['shape'] ?? null,
                'outcome' => $outcome,
                'reason' => $reason,
            ],
            'finished_at' => now(),
        ]);
    }
}
