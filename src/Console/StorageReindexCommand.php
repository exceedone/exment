<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\StorageStatistics;
use Exceedone\Exment\Services\Storage\TableStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The indexes of one converted table (reading the typed columns) brought to what the current code and settings make,
 * without converting it again (ISS00064): a table converted by an older version keeps the indexes made then.
 *  1. the automatic indexes of the columns with few values whose shape the mode no longer wants
 *     (exment.storage_auto_index_low_cardinality; 'skip' on MariaDB by default) are dropped;
 *  2. the chain of the index job runs to its end, here, one index at a time (StorageAutoIndexer::runOnce): the
 *     missing indexes (e.g. (column, id)), then the generated index columns as (column_<suuid>, id), then fresh
 *     statistics (MariaDB: with the histograms of the indexed columns);
 *  3. the statistics are refreshed again when the chain stopped before its end.
 * Safe to run again: what is already in place is left as it is. The DDL takes the short lock wait of the conversion
 * (a busy table: run it again later). --dry-run only shows what would be done.
 */
class StorageReindexCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'exment:storage-reindex {table : table name or id of a converted table} {--dry-run : only show what would be done}';

    /**
     * @var string
     */
    protected $description = 'Bring the indexes and the statistics of a converted table (hybrid storage) to the current settings, without converting it again.';

    public function handle(): int
    {
        $name = strval($this->argument('table'));
        $table = CustomTable::getEloquent(ctype_digit($name) ? intval($name) : $name);
        if (!($table instanceof CustomTable)) {
            $this->error("no table: {$name}");
            return 1;
        }
        $state = TableStorage::fresh($table)->state();
        if ($state !== StorageState::PHYSICAL_READ) {
            $this->error("the table {$table->table_name} does not read the typed columns (state: {$state}): nothing to do");
            return 1;
        }
        $indexer = app(StorageAutoIndexer::class);
        $this->info("table {$table->table_name} (id {$table->id}), mode of the columns with few values: " . StorageAutoIndexer::lowCardinalityMode());

        $mismatches = $indexer->lowCardinalityMismatches($table);
        foreach ($mismatches as $m) {
            $this->line("  index {$m['index_name']} ({$m['column']}: " . implode(', ', $m['has']) . ') -> ' . ($m['wants'] === 'none' ? 'drop' : 'rebuild as (column, id)'));
        }
        $plan = $indexer->plan($table);
        foreach ($plan['candidates'] as $c) {
            if ($c['status'] === 'candidate') {
                $this->line("  index {$c['index_name']} ({$c['column']}) to make, " . ($c['shape'] === 'composite' ? '(column, id)' : 'on the column'));
            }
        }
        foreach ($plan['generated'] as $g) {
            if ($g['status'] === 'upgrade') {
                $this->line("  index {$g['index_name']} to rebuild as (column_<suuid>, id)");
            }
        }
        if (boolval($this->option('dry-run'))) {
            $this->info('dry run: nothing changed');
            return 0;
        }

        try {
            foreach ($indexer->dropLowCardinalityMismatches($table) as $index => $outcome) {
                $this->line("  {$outcome}: {$index}");
            }
            // at most one index per call; the engine limit bounds the chain
            $i = 0;
            do {
                $last = $indexer->runOnce($table);
                foreach ($last['generated'] ?? [] as $index => $outcome) {
                    $this->line("  {$outcome}: {$index} (column_<suuid>, id)");
                }
                if ($last['outcome'] === 'created') {
                    $this->line("  created: {$last['index_name']}");
                }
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
        if (!in_array($reason, ['nothing_to_create', 'budget_exhausted'], true)) {
            // the chain did not reach its end (which refreshes them): the statistics here
            $this->line('  statistics: ' . StorageStatistics::refresh($table, 'reindex'));
        } else {
            $this->line('  statistics: refreshed at the end of the chain');
        }
        Log::info('storage: exment:storage-reindex', ['table_id' => $table->id, 'dropped' => count($mismatches), 'end' => $reason]);
        $this->info('done' . ($reason !== null ? " ({$reason})" : ''));
        return $last['outcome'] === 'failed' ? 1 : 0;
    }
}
