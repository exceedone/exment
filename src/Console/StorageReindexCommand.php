<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\IndexesOfColumns;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\StorageStatistics;
use Exceedone\Exment\Services\Storage\TableStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The indexes of one converted table (reading the typed columns) brought to what the current code and settings make,
 * without converting it again (ISS00064): a table converted by an older version keeps the indexes made then.
 *  1. the automatic indexes of the typed columns whose shape the code or the mode no longer wants are brought to it:
 *     dropped (a column with few values, exment.storage_auto_index_low_cardinality; 'skip' on MariaDB by default) or
 *     rebuilt under the same name as (column, deleted_at, id) (made by an older version as (column) or (column, id));
 *  2. the chain of the index job runs to its end, here, one index at a time (StorageAutoIndexer::runOnce): the
 *     missing indexes, then the generated index columns rebuilt as (column_<suuid>, deleted_at, id), then fresh
 *     statistics (MariaDB: with the histograms of the indexed columns);
 *  3. the statistics are refreshed again when the chain stopped before its end;
 *  4. what the refresh did is printed: each ANALYZE statement and its columns, and on MariaDB the settings of the
 *     server and, when the user may read mysql.column_stats, which typed and generated index columns have a histogram.
 * Each step is printed with the time it took (an index of 1,000,000 rows takes seconds). Safe to run again: what is
 * already in place is left as it is. The DDL takes the short lock wait of the conversion (a busy table: run it again
 * later). --dry-run only shows what would be done.
 *
 * A table without the JSON copy (cleaned: a new table physical only, the default of 8.0) gets the indexes of the typed
 * columns of its search index (index_enabled), which the free word search reads (StorageAutoIndexer::ensureSearchIndex;
 * a table made before 8.0.0 had none), and loses the empty index columns an older version made. --make-room: its varchar
 * columns without the search index become mediumtext too (PhysicalSchemaManager::typedColumnsAsText); a table with up to
 * 100,000 records does so by itself when a column is added that does not fit. --all: every table reading the typed columns.
 */
class StorageReindexCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'exment:storage-reindex {table? : table name or id of a table reading the typed columns} {--all : every table reading the typed columns} {--make-room : a table without the JSON copy whose row is full: its columns without the search index take less of it (copies the table, writes wait: about 100 seconds for 1,000,000 records). Best run when nobody uses the table, or during maintenance.} {--dry-run : only show what would be done}';

    /**
     * @var string
     */
    protected $description = 'Bring the indexes and the statistics of a converted table (hybrid storage) to the current settings, without converting it again. Best run when nobody uses the table, or during maintenance.';

    public function handle(): int
    {
        if (boolval($this->option('all'))) {
            $result = 0;
            foreach (CustomTable::all() as $table) {
                $storage = TableStorage::fresh($table);
                if (!$storage->readsPhysical()) {
                    continue;
                }
                $result = max($result, $this->handleTable($table));
            }
            return $result;
        }
        $name = strval($this->argument('table'));
        if ($name === '') {
            $this->error('give a table, or --all');
            return 1;
        }
        $table = CustomTable::getEloquent(ctype_digit($name) ? intval($name) : $name);
        if (!($table instanceof CustomTable)) {
            $this->error("no table: {$name}");
            return 1;
        }
        return $this->handleTable($table);
    }

    /** The empty index columns away, and with --make-room the varchar columns without the search index as mediumtext. */
    private function makeRoom(CustomTable $table): bool
    {
        $schema = app(PhysicalSchemaManager::class);
        try {
            if ($schema->dropNeedlessIndexColumns($table)) {
                $this->line('  the empty index columns: dropped');
            }
            $schema->makeSortColumnsAtOnce($table);
            if (boolval($this->option('make-room'))) {
                $this->line('  the columns without the search index: ' . ($schema->typedColumnsAsText($table, false) ? 'changed to mediumtext' : 'nothing to change'));
            }
        } catch (StorageConversionException $e) {
            $this->line('  failed: ' . $e->reason());
            return false;
        }
        return true;
    }

    /**
     * One table: a table without the JSON copy (cleaned) gets the indexes of the typed columns of its search index
     * (StorageAutoIndexer::ensureSearchIndexes; the index jobs serve only a table with the copy); a table with the copy
     * (physical_read) the whole chain below.
     */
    private function handleTable(CustomTable $table): int
    {
        $storage = TableStorage::fresh($table);
        $state = $storage->state();
        // indexes left without their column by an older version: they count toward the limit of the table, and have the
        // place of the ones to make (any table, also one in JSON again)
        foreach (IndexesOfColumns::left(getDBTableName($table)) as $index => $columns) {
            $this->line("  index {$index} (" . implode(', ', $columns) . '): left without its column, ' . (boolval($this->option('dry-run')) ? 'to drop' : 'dropped'));
        }
        if (!boolval($this->option('dry-run'))) {
            IndexesOfColumns::dropLeft(getDBTableName($table));
        }
        if ($storage->readsPhysical() && $state !== StorageState::PHYSICAL_READ) {
            $this->info("table {$table->table_name} (id {$table->id}, {$state}): the indexes of the columns of the search index");
            $indexer = app(StorageAutoIndexer::class);
            // on the way back to JSON (rehydrating) the index columns are the ones of the JSON again: left alone
            $failed = $state === StorageState::CLEANED && !boolval($this->option('dry-run')) && !$this->makeRoom($table);
            foreach ($table->custom_columns()->get() as $column) {
                /** @var \Exceedone\Exment\Model\CustomColumn $column */
                if (!boolval($column->index_enabled) || $column->isMultipleEnabled()) {
                    continue;
                }
                if (boolval($this->option('dry-run'))) {
                    $has = \Exceedone\Exment\Services\SchemaColumns::leadsIndex(getDBTableName($table), PhysicalNaming::stagingColumn($column));
                    $this->line("  {$column->column_name}: " . ($has ? 'present' : 'to make'));
                    continue;
                }
                $outcome = $indexer->ensureSearchIndex($table, $column);
                $failed = $failed || strpos($outcome, 'failed') === 0;
                $this->line("  {$column->column_name}: {$outcome}");
            }
            if (boolval($this->option('dry-run'))) {
                $this->info('dry run: nothing changed');
            }
            return $failed ? 1 : 0;
        }
        if ($state !== StorageState::PHYSICAL_READ) {
            $this->error("the table {$table->table_name} does not read the typed columns (state: {$state}): nothing to do");
            return 1;
        }
        $indexer = app(StorageAutoIndexer::class);
        $this->info("table {$table->table_name} (id {$table->id}), mode of the columns with few values: " . StorageAutoIndexer::lowCardinalityMode());

        $mismatches = $indexer->lowCardinalityMismatches($table);
        foreach ($mismatches as $m) {
            $this->line("  index {$m['index_name']} ({$m['column']}: " . implode(', ', $m['has']) . ') ' . ($m['wants'] === 'none' ? 'to drop' : 'to rebuild as (' . implode(', ', $m['columns']) . ')'));
        }
        $plan = $indexer->plan($table);
        foreach ($plan['candidates'] as $c) {
            if ($c['status'] === 'candidate') {
                $this->line("  index {$c['index_name']} ({$c['column']}: none) to make as (" . implode(', ', StorageAutoIndexer::indexColumns($c)) . ')');
            }
        }
        foreach ($plan['generated'] as $g) {
            if ($g['status'] === 'upgrade') {
                $this->line("  index {$g['index_name']} ({$g['column']}: " . implode(', ', $g['has']) . ') to rebuild as (' . implode(', ', $g['columns']) . ')');
            }
        }
        if (boolval($this->option('dry-run'))) {
            $this->info('dry run: nothing changed');
            return 0;
        }

        try {
            if (!empty($mismatches)) {
                $started = microtime(true);
                foreach ($indexer->dropLowCardinalityMismatches($table) as $index => $outcome) {
                    $this->line("  {$outcome}: {$index}");
                }
                $this->line('    (' . self::seconds($started) . ')');
            }
            // at most one index per call; the engine limit bounds the chain
            $i = 0;
            do {
                $started = microtime(true);
                $last = $indexer->runOnce($table);
                foreach ($last['generated'] ?? [] as $index => $outcome) {
                    $this->line("  {$outcome}: {$index}");
                }
                if ($last['outcome'] === 'created') {
                    $this->line("  created: {$last['index_name']}");
                }
                $this->line('    step ' . ($i + 1) . ': ' . self::describeStep($last) . ', ' . self::seconds($started));
                $i++;
            } while ($last['outcome'] === 'created' && $i < 70);
        } catch (StorageConversionException $ex) {
            $this->error('refused: ' . $ex->getMessage());
            return 1;
        }
        $reason = $last['reason'];
        if ($last['outcome'] === 'failed') {
            $this->error("  failed: {$last['index_name']} ({$reason}); run the command again later");
        }
        $report = StorageStatistics::lastReport($table);
        if (!in_array($reason, ['nothing_to_create', 'budget_exhausted'], true) || $report === null) {
            // the chain did not reach its end (which refreshes them): the statistics here
            $report = StorageStatistics::refreshReport($table, 'reindex');
            $this->line('  statistics: ' . $report['outcome']);
        } else {
            $this->line('  statistics: refreshed at the end of the chain: ' . $report['outcome']);
        }
        $this->printStatistics($table, $report);
        Log::info('storage: exment:storage-reindex', ['table_id' => $table->id, 'dropped' => count($mismatches), 'end' => $reason]);
        $this->info('done' . ($reason !== null ? " ({$reason})" : ''));
        return $last['outcome'] === 'failed' ? 1 : 0;
    }

    /**
     * What one call of the index chain did, in words: an index made, or the end of the chain (the generated index
     * columns rebuilt and the statistics refreshed, which is most of its time on a large table), or why it stopped.
     *
     * @param array<string, mixed> $step StorageAutoIndexer::runOnce()
     */
    public static function describeStep(array $step): string
    {
        $generated = (array)($step['generated'] ?? []);
        $rebuilt = count(array_filter($generated, function ($o) {
            return $o === 'upgraded';
        }));
        $failed = count($generated) - $rebuilt;
        $end = 'generated index columns rebuilt: ' . $rebuilt . ($failed > 0 ? ", failed: {$failed}" : '') . ', statistics refreshed';
        $reason = $step['reason'] ?? null;
        if (($step['outcome'] ?? null) === 'created') {
            $made = "index {$step['index_name']} made";
            return intval($step['remaining'] ?? 0) === 0 ? "{$made}, no index left to make; {$end}" : "{$made}, {$step['remaining']} left to make";
        }
        if (($step['outcome'] ?? null) === 'skipped' && $reason === 'nothing_to_create') {
            return "no index left to make; {$end}";
        }
        if (($step['outcome'] ?? null) === 'skipped' && $reason === 'budget_exhausted') {
            return "the budget of indexes is used up ({$step['index_name']} not made); {$end}";
        }
        return strval($step['outcome'] ?? '') . ($reason !== null ? " ({$reason})" : '') . (!empty($step['index_name']) ? ": {$step['index_name']}" : '');
    }

    private static function seconds(float $started): string
    {
        return number_format(microtime(true) - $started, 1) . ' s';
    }

    /**
     * What the refresh of the statistics did (each statement, its columns, collected or not) and, on MariaDB, the
     * histograms mysql.column_stats holds for the typed and generated index columns of the table, so the result can
     * be checked without reading the database by hand.
     *
     * @param array<string, mixed> $report StorageStatistics::refreshReport()
     */
    private function printStatistics(CustomTable $table, array $report): void
    {
        foreach ($report['session'] ?? [] as $sql) {
            $this->line("    session: {$sql}");
        }
        foreach ($report['statements'] ?? [] as $s) {
            $what = $s['kind'] === 'table' ? 'the table and its indexes' : "{$s['kind']} columns " . implode(', ', $s['columns']);
            $state = $s['ok'] ? ($s['collected'] ? 'ok, histograms collected' : 'ok') : "failed ({$s['error']})";
            $this->line("    ANALYZE {$what}: {$state}");
            foreach ($s['messages'] ?? [] as $m) {
                $this->line("      {$m}");
            }
        }
        $server = StorageStatistics::serverSettings();
        if (!empty($server)) {
            $this->line('    server: ' . implode(', ', array_map(function ($k, $v) {
                return "{$k}={$v}";
            }, array_keys($server), $server)));
            if (strtoupper($server['use_stat_tables'] ?? '') === 'NEVER') {
                $this->warn('    use_stat_tables=NEVER: the optimizer does not read the histograms');
            }
        }
        $collected = StorageStatistics::collected($table);
        if ($collected === null) {
            if (PhysicalSchemaManager::driverFamily() === 'mariadb') {
                $this->line('    histograms: mysql.column_stats is not readable by this user (GRANT SELECT ON mysql.column_stats to see them)');
            }
            return;
        }
        $schemaColumns = array_flip(Schema::getColumnListing(getDBTableName($table)));
        $indexed = [];
        foreach (Schema::getIndexes(getDBTableName($table)) as $index) {
            $first = strval($index['columns'][0] ?? '');
            if ($first !== '' && empty($index['primary'])) {
                $indexed[$first] = strval($index['name']);
            }
        }
        $this->line('    histograms (mysql.column_stats):');
        foreach ($table->custom_columns_cache as $column) {
            foreach ([PhysicalNaming::stagingColumn($column), PhysicalNaming::virtualColumn($column)] as $name) {
                if (!isset($schemaColumns[$name])) {
                    continue;
                }
                $index = isset($indexed[$name]) ? "index {$indexed[$name]}" : 'no index';
                $row = $collected[$name] ?? null;
                $hist = $row === null ? 'no statistics' : ($row['histogram'] ? "histogram yes ({$row['hist_type']}, {$row['hist_size']})" : 'histogram no');
                $this->line("      {$column->column_name}: {$name} ({$index}) {$hist}");
            }
        }
    }
}
