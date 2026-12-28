<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\CopiedRows;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\LateRows;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalOnlyPlugins;
use Exceedone\Exment\Services\Storage\PluginTableStorage;
use Exceedone\Exment\Services\Storage\PluginSqlWrites;
use Exceedone\Exment\Services\Storage\PluginValueNotices;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Services\Storage\PublicValueResolver;
use Exceedone\Exment\Services\Storage\RowSnapshot;
use Exceedone\Exment\Services\Storage\StorageCellRepair;
use Exceedone\Exment\Services\Storage\StorageCleanup;
use Exceedone\Exment\Services\Storage\StorageRehydrate;
use Exceedone\Exment\Services\Storage\StorageRowRepair;
use Exceedone\Exment\Services\Storage\StorageRunner;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\TextCollationCheck;
use Exceedone\Exment\Services\Storage\UnfitCells;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Input\StreamableInputInterface;

/**
 * Takes the JSON copy of the single-valued columns out of the rows of tables that read their typed columns
 * (physical_read -> cleaning -> cleaned), or writes it back (--rehydrate: cleaned -> rehydrating -> physical_read).
 * The only way into these states besides the steps an administrator starts: nothing enters them on its own.
 *
 * For each table:
 *  1. refused unless the state fits (physical_read, or cleaning to go on; with --rehydrate cleaned, cleaning or
 *     rehydrating), the database is MySQL or MariaDB, and (cleanup) no active plugin that uses the table lacks
 *     "storage_physical_only_ready" in its config.json (a plugin that only names the table in its code, or whose tables are
 *     not known, stops it too: --force goes on), and the typed text columns have the collation the search
 *     needs without the copy (TextCollationCheck; else: run exment:storage-text-collation first; --force goes on with a
 *     warning). --dry-run says the same;
 *  2. a snapshot before: the number of rows (deleted ones included), a checksum of the public value of every row (in
 *     the order of the ids: the value the screens, the API and the CSV show) and a checksum of the values of the first
 *     1,000 rows read through the model (what the API and the export read);
 *  3. --dry-run stops here: nothing is changed, and the JSON copy was not compared with the typed columns (it says so);
 *  4. cleanup: a new verification (physical_read) must pass, then startCleanup, the cleanup run (resumable: a stopped
 *     command is run again and goes on), finishCleanup. --rehydrate: startRehydrate, the rehydrate run,
 *     finishRehydrate, and a verification of physical_read (the rollback to JSON relies on it; a command stopped before it
 *     goes on with it);
 *  5. a snapshot after, compared row by row with the one before. Reported with exit code 1: the rows whose values were
 *     there before and are empty now (a process that knew the table as it was before can empty them; a user can too, so:
 *     to be looked at), the rows with a value in the JSON alone, which the screens do not show, the rows with another value
 *     and no save since the start (updated_at: nothing of this command writes it), and rows the API and the export read
 *     otherwise although their values are the same. Rows that others changed, added or deleted meanwhile are their work:
 *     counted, the first ids listed, exit code 0 - to go back would lose them.
 * All ids to be looked at are in a file in storage/logs (no values); its path is in the summary and in the log.
 * Before it starts it asks whether a backup was taken and imports, scripts and queue workers are stopped. With --yes
 * (that is the answer, nothing else) or --force nothing is asked: the same is printed. Without a terminal (cron, a job) and
 * without one of them nothing is changed (exit code 1).
 * A run that finds rows whose JSON says something else than their typed columns (written around Exment) leaves them
 * as they are and stops with their ids and columns; the table stays in its state. Every table the command does not
 * clean (rehydrate) says why, and a summary at the end lists each table with its state and the reason; each differing
 * cell is described (whether the JSON has the key, null, the typed column, value_original; never the value) with what
 * to do (StorageCellRepair::hint). --repair takes the cells that hold the same value in another form (a JSON number 123
 * in a text column whose typed column holds '123' without value_original, written around Exment) to what Exment shows
 * now: the JSON key becomes '123' (the typed column is what a physical_read table shows), and verifies again. The
 * snapshot before is taken before the repair; the repair and the cleanup must leave it unchanged. A cell whose JSON says
 * another value than its typed column (changed outside Exment; a save on the screen is refused for its row) is never
 * repaired by --repair alone: --take says which side is right (typed: keep what the screens show, the JSON key is set
 * to it; json: take the value of the JSON, the typed column and value_original are written from it - what the screens
 * show changes in these cells only, the row gets a revision, and the snapshot after the repair is the new reference).
 * Each cell taken is listed old -> new; with --dry-run the list is printed and nothing is changed. The repair is kept
 * in the storage history of the table. With --rows=<id,...> (or all) nothing of this runs: only these records are looked
 * at or repaired (StorageRowRepair), in every state that shows the typed columns, and the table stays in its state. A JSON null is the same cell as no key: --rehydrate gives it back only where value_original keeps it
 * (the D-3 switch of the text columns). In production --yes (or --force) is required.
 */
class StorageCleanCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'exment:storage-clean
        {table? : table name or id}
        {--all : every table in a state the command takes}
        {--dry-run : only take the snapshot and show what would be done; the JSON copy is compared with the typed columns only in the real run (with --repair the cells that differ are listed)}
        {--rehydrate : write the JSON copy back (cleaned -> physical_read)}
        {--repair : when the verification finds cells that hold the same value in another form, set their JSON key to what Exment shows now (the typed column), then verify again}
        {--take= : with --repair, also the cells whose JSON says another value than the typed column (changed outside Exment): typed = keep what Exment shows (the JSON is set to it), json = take the value of the JSON (what Exment shows changes; a revision of the row is kept). Each cell is listed old -> new; try it with --dry-run first}
        {--empty-json-values : with --repair --take=typed, when values are in the JSON and nothing is in the typed column: empty them in the JSON too. Without it the command counts them and stops - they are erased for good, and most often the typed columns were never filled}
        {--rows= : with --repair: only these records (ids, comma separated, or all = every record that differs). Without --take they are only listed, with both values; with it they are repaired one by one, and the storage of the table stays as it is. With --take=json the calculated columns that read a value taken are worked out again; --dry-run lists them too, but it cannot know every reason for which the save may refuse a record (a column Exment sets when it saves, a plugin). Also for the tables without the JSON copy}
        {--yes : the backup is made, and imports, own scripts and queue workers are stopped: the question before the start is not asked, and it runs in production (all other checks stay). With --rows only --rows=all asks}
        {--force : as --yes, and go on although the text columns do not have the collation of the search, or a plugin that does not declare that it works without the copy may use the table (a warning)}';

    /**
     * @var string
     */
    protected $description = 'Take the JSON copy of the single-valued columns out of tables reading their typed columns (hybrid storage), or write it back with --rehydrate. Best run when nobody uses the table, or during maintenance (especially on a site that runs plugins).';

    /** The rows of the snapshot read through the model. */
    public const MODEL_ROWS = 1000;

    /** The most cells --dry-run --repair lists one by one. */
    public const LISTED_CELLS = 500;

    /** The most characters of ids a command that is recommended names. */
    public const IDS_LENGTH = 7000;

    /** The most ids of records others changed while the command ran. */
    public const LISTED_SAVED = 20;

    /** --rows=all: every record that differs. */
    public const EVERY_ROW = 'all';

    /** The table just done is in the state asked for, and some of its records are to be looked at. */
    private bool $toCheck = false;

    private function isToCheck(): bool
    {
        return $this->toCheck;
    }

    public function handle(): int
    {
        $rehydrate = boolval($this->option('rehydrate'));
        $dryRun = boolval($this->option('dry-run'));
        if (!TableStorage::installed()) {
            $this->error('the storage columns are not installed (run the migrations)');
            return 1;
        }
        $take = $this->option('take');
        if ($take !== null && $take !== '') {
            if (!in_array($take, StorageCellRepair::TAKES, true)) {
                $this->error('--take must be ' . implode(' or ', StorageCellRepair::TAKES));
                return 1;
            }
            if (!boolval($this->option('repair')) || $rehydrate) {
                $this->error('--take goes with --repair (and not with --rehydrate)');
                return 1;
            }
        }
        $rows = $this->option('rows');
        if ($rows !== null && $rows !== '') {
            if ($this->rows() === null && $rows !== self::EVERY_ROW) {
                $this->error('--rows must be row ids separated by commas, e.g. --rows=12,15, or all');
                return 1;
            }
            if (!boolval($this->option('repair')) || $rehydrate || boolval($this->option('all'))) {
                $this->error('--rows goes with --repair and one table (not with --all or --rehydrate)');
                return 1;
            }
            $tables = $this->targets(false);
            return $tables === null ? 1 : $this->repairRows(self::fresh($tables[0]), $this->rows(), $dryRun || $this->take() === null);
        }
        $answered = boolval($this->option('yes')) || boolval($this->option('force'));
        if (app()->environment('production') && !$dryRun && !$answered) {
            $this->error('production: run it with --yes when a backup of the database is made and imports, own scripts and the queue workers are stopped; nothing was changed');
            return 1;
        }
        $tables = $this->targets($rehydrate);
        if ($tables === null) {
            return 1;
        }
        if (count($tables) === 0) {
            $this->info('no table to ' . ($rehydrate ? 'rehydrate' : 'clean'));
            return 0;
        }
        if (!$dryRun && !$answered && !$this->hasTerminal()) {
            // it takes the copy out: not on its own because the question cannot be asked
            $this->error(exmtrans('storage_conversion.clean_needs_yes'));
            return 1;
        }
        if (!$dryRun) {
            $names = implode(', ', array_map(function ($t) {
                return $t->table_name;
            }, $tables));
            $this->warn(exmtrans('storage_conversion.clean_before', ['tables' => $names]));
            if (boolval($this->option('repair'))) {
                $this->warn(exmtrans('storage_conversion.repair_whole_table'));
            }
            if (!$answered && !$this->confirm(exmtrans('storage_conversion.clean_before_ask'), false)) {
                $this->info('nothing changed');
                return 1;
            }
        }

        $action = $dryRun ? 'dry run' : ($rehydrate ? 'rehydrated' : 'cleaned');
        $results = [];
        foreach ($tables as $table) {
            $this->toCheck = false;
            try {
                $reason = $this->runTable($table, $rehydrate, $dryRun);
            } catch (StorageConversionException $ex) {
                $reason = 'refused: ' . $ex->getMessage();
            } catch (\Throwable $ex) {
                // any other error stops this table only, and says why
                Log::error('storage: exment:storage-clean failed', ['table_id' => $table->id, 'exception' => $ex]);
                $reason = 'error: ' . get_class($ex) . ': ' . $ex->getMessage();
            }
            if ($reason !== null) {
                $this->error($this->isToCheck() ? '  ' . exmtrans('storage_conversion.clean_done_check') : "  NOT {$action}: {$reason}");
            }
            $storage = TableStorage::fresh($table);
            $results[] = [$table->table_name, $reason, $storage->state() . '/gen' . $storage->generation(), $this->isToCheck()];
        }

        // every table, with what happened to it and why not
        $this->line('');
        $this->info('summary:');
        $failed = 0;
        foreach ($results as [$name, $reason, $state, $toCheck]) {
            if ($reason === null) {
                $this->line("  {$name}: {$action} (now {$state})");
                continue;
            }
            $failed++;
            $this->error($toCheck ? "  {$name}: {$action} (now {$state}). " . exmtrans('storage_conversion.clean_done_check') . ' ' . $reason
                : "  {$name}: NOT {$action} (now {$state}): {$reason}");
        }
        if (!$dryRun) {
            $this->line('');
            $this->warn(exmtrans('storage_conversion.clean_after'));
        }
        return $failed > 0 ? 1 : 0;
    }

    /** Whether somebody can answer: a terminal, or an input a program gives. Without it (cron, a job) nothing can be asked. */
    private function hasTerminal(): bool
    {
        if (!$this->input->isInteractive()) {
            return false;
        }
        if ($this->input instanceof StreamableInputInterface && $this->input->getStream() !== null) {
            return true;
        }
        return defined('STDIN') && stream_isatty(STDIN);
    }

    /**
     * The tables named or, with --all, every table in a state the command takes.
     *
     * @return array<int, CustomTable>|null null: an error was printed
     */
    private function targets(bool $rehydrate): ?array
    {
        $name = $this->argument('table');
        if (!boolval($this->option('all'))) {
            if (!is_string($name) || $name === '') {
                $this->error('name a table, or use --all');
                return null;
            }
            $table = CustomTable::getEloquent(ctype_digit($name) ? intval($name) : $name);
            if (!($table instanceof CustomTable)) {
                $this->error("no table: {$name}");
                return null;
            }
            return [$table];
        }
        // (rehydrate: also a table whose run stopped before its verification, see runTable())
        $states = $rehydrate ? [StorageState::CLEANED, StorageState::CLEANING, StorageState::REHYDRATING, StorageState::PHYSICAL_READ] : [StorageState::PHYSICAL_READ, StorageState::CLEANING];
        $tables = [];
        foreach (DB::table('custom_tables')->whereIn('storage_state', $states)->where('storage_mode', 'physical')->orderBy('id')->pluck('id') as $id) {
            $table = CustomTable::getEloquent(intval($id));
            if (!($table instanceof CustomTable)) {
                continue;
            }
            $storage = TableStorage::fresh($table);
            if (!$rehydrate || $storage->state() !== StorageState::PHYSICAL_READ || self::rehydratedNotVerified($storage)) {
                $tables[] = $table;
            }
        }
        return $tables;
    }

    /**
     * @return string|null why the table was not cleaned (rehydrated), null when it was
     */
    private function runTable(CustomTable $table, bool $rehydrate, bool $dryRun): ?string
    {
        $table = self::fresh($table);
        $storage = TableStorage::fresh($table);
        $this->info("table {$table->table_name} (id {$table->id}): {$storage->mode()}/{$storage->state()}");
        $allowed = $rehydrate ? [StorageState::CLEANED, StorageState::CLEANING, StorageState::REHYDRATING] : [StorageState::PHYSICAL_READ, StorageState::CLEANING];
        // stopped after the copy was written back and before it was verified: whether the JSON and the typed columns of every
        // row agree is what is left. They do not: said with the rows, and nothing goes on from there
        if ($rehydrate && $storage->state() === StorageState::PHYSICAL_READ && self::rehydratedNotVerified($storage)) {
            if ($dryRun) {
                $this->line('  the JSON copy was written back already; dry run: would compare the JSON and the typed columns of every row (the verification)');
                $this->info('  dry run: nothing changed');
                return null;
            }
            $this->line('  the JSON copy was written back already; the JSON and the typed columns of every row are compared');
            if (($reason = $this->runToEnd(app(StorageVerifier::class)->again(), $table, 'verification')) !== null) {
                return $reason . '; nothing was changed, and the table stays physical_read. The screens show the typed columns. The step back to JSON is refused until they agree';
            }
            $this->info('  they agree: done');
            return null;
        }
        if (!$storage->readsPhysical() || !in_array($storage->state(), $allowed, true)) {
            return "refused: the state is {$storage->mode()}/{$storage->state()}, it must be " . implode(' or ', $allowed);
        }
        StorageTransitions::assertCleanupDriver();
        if (!$rehydrate) {
            $notReady = PhysicalOnlyPlugins::notReady($table);
            if (count($notReady) > 0) {
                return 'refused: plugins use this table and have not declared "' . PhysicalOnlyPlugins::READY_KEY . '": true in their config.json: ' . implode(', ', $notReady)
                    // known by its name only: the table may be one of the site
                    . (is_nullorempty($table->getOption(PluginTableStorage::CREATOR_OPTION)) ? '. ' . strval(exmtrans('storage_conversion.clean_plugin_own')) : '');
            }
            $maybe = PhysicalOnlyPlugins::maybeNotReady($table);
            foreach ([['clean_plugin_named', array_map(fn ($name) => "{$name} ({$maybe['named'][$name]})", array_keys($maybe['named']))], ['clean_plugin_unknown', $maybe['unknown']]] as [$key, $names]) {
                if (count($names) === 0) {
                    continue;
                }
                $text = strval(exmtrans('storage_conversion.' . $key, ['table' => strval($table->table_view_name), 'plugins' => implode(', ', $names)]));
                if (!boolval($this->option('force'))) {
                    return 'refused: ' . $text . ' ' . strval(exmtrans('storage_conversion.clean_plugin_todo'));
                }
                $this->warn('  --force: ' . $text);
            }
            $off = PhysicalOnlyPlugins::switchedOff($table);
            foreach (['clean_plugin_off' => $off['named'], 'clean_plugin_off_unknown' => $off['unknown']] as $key => $names) {
                if (count($names) > 0) {
                    $this->warn('  ' . strval(exmtrans('storage_conversion.' . $key, ['table' => strval($table->table_view_name), 'plugins' => implode(', ', $names)])));
                }
            }
            // once the copy is gone the text search reads the typed text columns: their collation first (R1 of D-6)
            $collations = TextCollationCheck::mismatches($table);
            if (count($collations) > 0) {
                $list = implode(', ', array_map(function ($c) {
                    return "{$c['column']} ({$c['staging_column']}: {$c['has']}, needs {$c['wants']})";
                }, $collations));
                if (!boolval($this->option('force'))) {
                    return "refused: the text columns do not have the collation the search needs without the JSON copy: {$list}; "
                        . "run php artisan exment:storage-text-collation {$table->table_name} first (or --force to go on: search answers may change)";
                }
                $this->warn("  warning (--force): the text columns do not have the collation the search needs without the JSON copy: {$list}; "
                    . "search answers may change (full and half width, kana, voiced marks); run php artisan exment:storage-text-collation {$table->table_name}");
            }
        }

        if (!$rehydrate && boolval($this->option('repair')) && $this->take() === StorageCellRepair::TAKE_TYPED) {
            // the typed side as it is would erase them: never without the option that names it (a cron answers no question)
            $only = CopiedRows::countNotCopied($table);
            if (count($only) > 0) {
                $list = implode(', ', array_map(fn ($name) => "{$name} {$only[$name]}", array_keys($only)));
                $this->warn("  values that are in the JSON and not in the typed column (column and number of records): {$list}");
                if (!boolval($this->option('empty-json-values')) && !$dryRun) {
                    return 'refused: --take=typed would erase these values for good; nothing was changed. When the typed columns were never filled'
                        . ' (the screens show them empty), go back to JSON on the page of the conversion. Otherwise decide it for each record (--repair --rows=all without --take lists them):'
                        . ' --repair --rows=<ID,ID,...> --take=json takes the values of the JSON (all columns of these records), --repair --rows=<ID,ID,...> --take=typed --empty-json-values erases them';
                }
            }
        }

        // before the first row is read, and in the clock updated_at is written with (now(), the time zone of the site, whole
        // seconds). A web server whose clock is behind gives a save an older time: reported then, rather than kept quiet
        $began = now()->startOfSecond()->format('Y-m-d H:i:s');
        $rowsBefore = new RowSnapshot($table->custom_columns_cache->pluck('column_name')->map(fn ($name) => strval($name))->all());
        $modelBefore = $rowsBefore->again();
        $before = static::snapshot($table, $rowsBefore, $modelBefore);
        $this->printSnapshot('before', $before);
        if (!$rehydrate) {
            // kept without the JSON copy too (value_original): said, not refused
            foreach (UnfitCells::leftLines($table) as $line) {
                $this->warn('  ' . $line);
            }
        }
        if ($dryRun) {
            $compared = !$rehydrate && boolval($this->option('repair')) && $storage->state() === StorageState::PHYSICAL_READ;
            if ($compared) {
                $this->listRepair($table);
            }
            $this->line('  dry run: would ' . ($rehydrate
                ? ($storage->state() === StorageState::REHYDRATING ? 'go on writing the JSON copy back' : 'start writing the JSON copy back') . ', then return to physical_read and verify'
                : ($storage->state() === StorageState::CLEANING ? 'go on taking the JSON copy out' : 'verify, then take the JSON copy out') . ', then mark the table cleaned'));
            if (!$rehydrate && !$compared) {
                $this->line('  dry run: ' . strval(exmtrans('storage_conversion.clean_dry_not_compared')));
            }
            $this->info('  dry run: nothing changed');
            return null;
        }

        $transitions = app(StorageTransitions::class);
        $actor = \Exment::getUserId();
        $actor = $actor === null ? null : intval($actor);
        if ($rehydrate) {
            if ($storage->state() !== StorageState::REHYDRATING) {
                $transitions->startRehydrate($table, $actor);
                $this->line('  state: rehydrating');
            }
            if (($reason = $this->runToEnd(app(StorageRehydrate::class), self::fresh($table), 'rehydrate')) !== null) {
                return $reason . '; the table stays in rehydrating (reads are right): repair the rows and run the command again';
            }
            $transitions->finishRehydrate(self::fresh($table), $actor);
            $this->line('  state: physical_read');
            if (($reason = $this->runToEnd(app(StorageVerifier::class)->again(), self::fresh($table), 'verification')) !== null) {
                return $reason . ' (the copy is written back and the table reads physical_read; the rollback to JSON needs a passed verification)';
            }
        } else {
            if ($storage->state() === StorageState::PHYSICAL_READ) {
                $reason = $this->runToEnd(app(StorageVerifier::class)->again(), $table, 'verification');
                if ($reason !== null && boolval($this->option('repair'))) {
                    [$repairedIds, $takenFromJson] = $this->repairCells($table);
                    if (count($repairedIds) > 0) {
                        // the repair must not change what Exment shows: compared with the snapshot taken before it
                        $rowsRepaired = $rowsBefore->again();
                        $modelRepaired = $rowsBefore->again();
                        $repaired = static::snapshot(self::fresh($table), $rowsRepaired, $modelRepaired);
                        $this->printSnapshot('after the repair', $repaired);
                        $found = $rowsBefore->compare($rowsRepaired);
                        $touched = array_merge($found['changed'], $found['deleted'], array_keys($found['emptied']));
                        // the rows it did not repair: saved by others meanwhile
                        $wrong = array_merge(array_intersect($touched, $repairedIds), self::readOtherwise($modelBefore, $modelRepaired, $touched));
                        if ($takenFromJson > 0) {
                            // --take=json changed what Exment shows in the cells listed above (and only there: each row
                            // was checked as it was written); the cleanup must leave the new values as they are
                            $this->line("  --take=json changed what Exment shows in {$takenFromJson} cell(s) listed above: the snapshot after the repair is the reference of the cleanup");
                            $before = $repaired;
                            $rowsBefore = $rowsRepaired;
                            $modelBefore = $modelRepaired;
                        } elseif (count($wrong) > 0) {
                            return 'the repair changed what Exment shows in the rows ' . self::ids($wrong) . '; nothing was cleaned (the table stays physical_read): restore the backup of the rows. '
                                . exmtrans('storage_conversion.clean_restore_loses');
                        }
                    }
                    $reason = $this->runToEnd(app(StorageVerifier::class)->again(), self::fresh($table), 'verification after the repair');
                }
                if ($reason !== null) {
                    return $reason . '; the verification of physical_read must pass before the copy is taken out: nothing was changed (the table stays physical_read)'
                        . (boolval($this->option('repair')) && $this->take() !== null ? '' : '; see the hint of each cell above (--repair takes the cells that hold the same value in another form to what Exment shows now; a cell whose JSON says another value needs --repair --take=typed or --take=json, try it with --dry-run first)');
                }
                // indexes left without their column by an older version
                \Exceedone\Exment\Services\Storage\IndexesOfColumns::dropLeft(getDBTableName($table));
                $transitions->startCleanup(self::fresh($table), $this->attestation(), $actor);
                $this->line('  state: cleaning');
            }
            if (($reason = $this->runToEnd(app(StorageCleanup::class), self::fresh($table), 'cleanup')) !== null) {
                return $reason . '; the table stays in cleaning: repair the rows and run the command again, or write the copy back with --rehydrate';
            }
            $transitions->finishCleanup(self::fresh($table), $actor);
            LateRows::lookDue(5.0);
            $this->line('  state: cleaned');
        }

        $jsonOnly = [];
        for ($try = 1; $try <= 2; $try++) {
            $jsonOnly = [];
            $rowsAfter = $rowsBefore->again();
            $modelAfter = $rowsBefore->again();
            $after = static::snapshot(self::fresh($table), $rowsAfter, $modelAfter, $jsonOnly);
            $found = $rowsBefore->compare($rowsAfter);
            $otherwise = self::readOtherwise($modelBefore, $modelAfter, array_merge($found['changed'], $found['deleted'], array_keys($found['emptied'])));
            if (count($otherwise) === 0) {
                break;
            }
            // a record saved between the two readings of one snapshot looks like this too: once more
        }
        // while others work there is always one: such a record is read both ways at one moment, and reported when that differs
        $savedSince = array_diff($otherwise, self::notSavedSince($table, $otherwise, $began));
        $otherwise = array_values(array_diff($otherwise, array_filter($savedSince, fn ($id) => self::readsAsStored($table, $id))));
        $this->printSnapshot('after', $after);
        Log::info('storage: exment:storage-clean', ['table_id' => $table->id, 'rehydrate' => $rehydrate, 'before' => $before, 'after' => $after,
            'differences' => static::compare($before, $after), 'changed' => count($found['changed']), 'added' => count($found['added']), 'deleted' => count($found['deleted']),
            'emptied' => count($found['emptied']), 'began' => $began, 'read_otherwise' => array_slice($otherwise, 0, self::LISTED_CELLS)]);
        $emptiedAt = $this->printRows($table, 'storage_conversion.clean_emptied', $found['emptied'], 'emptied');
        // on the way back the JSON is meant to hold them
        $jsonOnly = $rehydrate ? [] : $jsonOnly;
        $jsonOnlyAt = $this->printRows($table, 'storage_conversion.clean_json_only', $jsonOnly, 'json_only');

        // another value, and no save: a fault of this command, or a write around Exment
        $silent = self::notSavedSince($table, array_merge($found['changed'], $found['deleted']), $began);
        $silentAt = $this->printRows($table, 'storage_conversion.clean_changed_silently', array_fill_keys($silent, []), 'changed');
        $found['changed'] = array_values(array_diff($found['changed'], $silent));
        $found['deleted'] = array_values(array_diff($found['deleted'], $silent));

        $saved = count($found['changed']) + count($found['added']) + count($found['deleted']);
        if ($saved > 0) {
            $this->line('  ' . exmtrans('storage_conversion.clean_saved', ['changed' => count($found['changed']), 'added' => count($found['added']), 'deleted' => count($found['deleted'])]));
            $this->line('    ' . exmtrans('storage_conversion.clean_saved_ids', array_map(fn ($ids) => count($ids) > 0 ? self::ids($ids) : '-',
                ['changed' => $found['changed'], 'added' => $found['added'], 'deleted' => $found['deleted']])));
        }
        $state = TableStorage::fresh($table)->state();
        $wanted = $rehydrate ? StorageState::PHYSICAL_READ : StorageState::CLEANED;
        if ($state !== $wanted) {
            return exmtrans('storage_conversion.clean_state_changed', ['state' => $state, 'wanted' => $wanted]);
        }
        $reasons = [];
        foreach (['clean_emptied' => [$found['emptied'], $emptiedAt], 'clean_changed_silently' => [$silent, $silentAt], 'clean_json_only' => [$jsonOnly, $jsonOnlyAt]] as $message => [$rows, $where]) {
            if (count($rows) > 0) {
                $reasons[] = exmtrans('storage_conversion.' . $message, ['count' => count($rows)]) . $where;
            }
        }
        if (count($otherwise) > 0) {
            $reasons[] = exmtrans('storage_conversion.clean_read_otherwise', ['ids' => self::ids($otherwise)]);
        }
        if (count($found['emptied']) + count($silent) > 0) {
            // not --rehydrate: the copy is made from the typed columns, which are what is wrong
            $reasons[] = exmtrans('storage_conversion.clean_find_values');
        }
        if (count($reasons) > 0) {
            $this->toCheck = true;
            return implode(' ', $reasons);
        }
        if ($saved > 0) {
            $this->info('  ' . exmtrans('storage_conversion.clean_nothing_to_do'));
            return null;
        }
        $this->info('  the snapshots are the same: done');
        return null;
    }

    /** The rehydrate run of this generation passed, and no verification of it did. */
    private static function rehydratedNotVerified(TableStorage $storage): bool
    {
        $passed = fn (string $kind): bool => (StorageRunRepository::latest($storage->tableId(), $kind, $storage->generation())->result ?? null) === StorageRunRepository::RESULT_PASSED;
        return $passed(StorageRehydrate::KIND) && !$passed(StorageRunRepository::KIND_VERIFY);
    }

    /**
     * Run a run to its end.
     *
     * @return string|null why it did not pass (its rows are printed), null when it passed
     */
    private function runToEnd(StorageRunner $runner, CustomTable $table, string $what): ?string
    {
        $started = microtime(true);
        $status = $runner->run($table, StorageRunner::DEFAULT_BATCH);
        $counts = $status['counts'] ?? [];
        $this->line("  {$what}: " . strval($status['status'] ?? '-') . '/' . strval($status['result'] ?? '-')
            . ', rows ' . intval($counts['rows'] ?? 0) . ', written ' . intval($counts['written'] ?? 0) . ', pending ' . intval($status['pending'] ?? 0)
            . ' (' . number_format(microtime(true) - $started, 1) . ' s)');
        if (($status['status'] ?? null) === StorageRunRepository::STATUS_COMPLETED && ($status['result'] ?? null) === StorageRunRepository::RESULT_PASSED) {
            return null;
        }
        if (!empty($status['error'])) {
            $this->error("  {$what}: " . strval($status['error']));
        }
        $examples = [];
        foreach (StorageRunRepository::pending(intval($status['run_id'] ?? 0), 50) as $pending) {
            $line = "row {$pending->row_id}: {$pending->reason} " . strval($pending->columns ?? '');
            $this->error("  {$line}");
            foreach (self::describeCells($table, intval($pending->row_id), json_decode(strval($pending->columns ?? '[]'), true)) as $cell) {
                $this->error("    {$cell}");
            }
            if (count($examples) < 3) {
                $examples[] = $line;
            }
        }
        $reason = "{$what} did not pass (" . strval($status['status'] ?? '-') . '/' . strval($status['result'] ?? '-') . ', '
            . intval($status['pending'] ?? 0) . ' row(s) differ between the JSON and the typed columns';
        if (!empty($status['error'])) {
            $reason .= ', ' . strval($status['error']);
        }
        return $reason . (count($examples) > 0 ? ': ' . implode('; ', $examples) : '') . ')';
    }

    /**
     * The rows --rows names (ids), or null when it is not given (every row). Not ids separated by commas: null too
     * (handle() refuses it before).
     *
     * @return array<int, int>|null
     */
    private function rows(): ?array
    {
        $rows = $this->option('rows');
        if (!is_string($rows) || trim($rows) === '') {
            return null;
        }
        $ids = [];
        foreach (explode(',', $rows) as $part) {
            $part = trim($part);
            if (!ctype_digit($part) || intval($part) <= 0) {
                return null;
            }
            $ids[] = intval($part);
        }
        return array_values(array_unique($ids));
    }

    /**
     * --repair --rows: the records with a value written around Exment are listed with both values, and with --take repaired
     * one by one. The storage of the table stays as it is.
     *
     * @param array<int, int>|null $ids null: every record that differs
     */
    private function repairRows(CustomTable $table, ?array $ids, bool $look): int
    {
        $say = fn (string $key, array $with = []): string => strval(exmtrans("storage_conversion.$key", $with));
        $storage = TableStorage::fresh($table);
        $this->info("table {$table->table_name} (id {$table->id}): {$storage->mode()}/{$storage->state()}");
        if (!$storage->readsPhysical() || !in_array($storage->state(), StorageRowRepair::STATES, true)) {
            $this->error("refused: the state is {$storage->mode()}/{$storage->state()}, it must be " . implode(' or ', StorageRowRepair::STATES));
            return 1;
        }
        $unknown = $ids === null ? [] : array_diff($ids, DB::table(getDBTableName($table))->whereIn('id', $ids)->pluck('id')->map(fn ($id) => intval($id))->all());
        if (count($unknown) > 0) {
            $this->error('refused: --rows names rows the table does not have: ' . implode(', ', $unknown) . '; nothing was changed');
            return 1;
        }
        $take = $this->take();
        $found = [];
        $erased = [];
        $emptied = [];
        $encrypted = \Exceedone\Exment\Services\Encryption\EncryptedColumns::namesOf($table);
        $refused = 0;
        StorageRowRepair::find($table, $ids, function (int $id, array $cells, array $raw) use (&$found, &$erased, &$emptied, &$refused, $look, $take, $table, $say, $encrypted) {
            foreach ($cells as $name => $cell) {
                if (count($found) < self::LISTED_CELLS) {
                    $hidden = in_array($name, $encrypted, true);
                    $this->line('  ' . $say('repair_cell', ['id' => $id, 'column' => $name, 'shown' => StorageCellRepair::shown($cell['shown'], $hidden), 'json' => StorageCellRepair::shown($cell['json'], $hidden)]));
                }
                if ($cell['shown'] === null && !is_nullorempty($cell['json'])) {
                    $erased[$name] = ($erased[$name] ?? 0) + 1;
                    $emptied[$id] = $id;
                }
            }
            // the calculated columns that change with a value taken: listed as the values are
            $taken = $take === StorageCellRepair::TAKE_JSON && ($look || count($found) < self::LISTED_CELLS) ? StorageRowRepair::taken($table, $id, $cells) : null;
            foreach (count($found) < self::LISTED_CELLS ? ($taken['changed'] ?? []) : [] as $name => $cell) {
                $this->line('  ' . $say('repair_calculated', ['id' => $id, 'column' => $name, 'shown' => StorageCellRepair::shown($cell['shown'], false), 'new' => StorageCellRepair::shown($cell['json'], false)]));
            }
            $refusal = $look ? ($taken['refusal'] ?? null) : null;
            if ($look && $take === StorageCellRepair::TAKE_TYPED) {
                $refusal = StorageRowRepair::refusalOfTyped($table, $id, $raw, $cells);
            }
            if ($refusal !== null && $refused++ < self::LISTED_CELLS) {
                $this->error('  ' . $refusal . ' ' . StorageRowRepair::advice($table, $id, strval($take), $raw, $cells));
            }
            $found[] = $id;
        });
        if (count($found) === 0) {
            $this->info('  ' . $say('repair_none'));
            return 0;
        }
        if (count($found) > self::LISTED_CELLS) {
            $this->line('    ... ' . (count($found) - self::LISTED_CELLS) . ' more');
        }
        $this->line('  ' . $say('repair_found', ['count' => count($found)]));
        $refusesEmpty = $take === StorageCellRepair::TAKE_TYPED && count($erased) > 0 && !boolval($this->option('empty-json-values'));
        if ($refusesEmpty) {
            $list = implode(', ', array_map(fn ($name) => "{$name} {$erased[$name]}", array_keys($erased)));
            $ids_named = self::idsForACommand(array_values($emptied));
            $this->error('  ' . $say('repair_would_empty', ['columns' => $list, 'ids' => implode(',', $ids_named)]));
            if (count($ids_named) < count($emptied)) {
                $this->error('  ' . $say('repair_more_ids', ['count' => count($ids_named), 'total' => count($emptied)]));
            }
        }
        if ($look) {
            $this->info('  ' . $say('repair_look'));
            if ($take === StorageCellRepair::TAKE_JSON) {
                $this->line('  ' . $say('repair_look_limit'));
            }
            return $refusesEmpty || $refused > 0 ? 1 : 0;
        }
        if ($refusesEmpty) {
            return 1;
        }
        if ($ids === null && !boolval($this->option('yes')) && !boolval($this->option('force'))) {
            if (!$this->hasTerminal()) {
                $this->error($say('clean_needs_yes'));
                return 1;
            }
            if (!$this->confirm($say('repair_ask', ['count' => count($found)]), false)) {
                return 1;
            }
        }
        return $this->repairEach($table, $found, strval($take));
    }

    /**
     * The first of these ids, as many as fit into one command: a line of cmd.exe takes 8,191 characters with the rest of it.
     *
     * @param array<int, int> $ids
     * @return array<int, int>
     */
    public static function idsForACommand(array $ids): array
    {
        $ids = array_slice($ids, 0, self::LISTED_CELLS);
        while (strlen(implode(',', $ids)) > self::IDS_LENGTH) {
            array_pop($ids);
        }
        return $ids;
    }

    /**
     * @param array<int, int> $ids
     */
    private function repairEach(CustomTable $table, array $ids, string $take): int
    {
        $say = fn (string $key, array $with = []): string => strval(exmtrans("storage_conversion.$key", $with));
        $path = null;
        $file = null;
        // the values that go: a table without a history keeps them in a file, as the history writes them
        $keep = function (int $id, array $cells) use ($table, $take, $say, &$path, &$file) {
            if ($file === null) {
                // it has values: only for who runs the command
                [$path, $file] = self::openFile($table, 'repaired', "id,column,shown,json,taken\n", 0600);
            }
            foreach ($cells as $cell) {
                $line = array_map(fn ($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), [$cell['shown'], $cell['json']]);
                if ($file === false || fputcsv($file, [$id, $cell['name'], $line[0], $line[1], $cell['calculated'] ? 'calculated' : $take], ',', '"', '') === false || !fflush($file)) {
                    throw new StorageConversionException($say('repair_failed', ['id' => $id, 'error' => 'storage/logs']), ['id' => $id]);
                }
            }
        };
        $repaired = [];
        $columns = [];
        $refused = 0;
        try {
            foreach ($ids as $id) {
                try {
                    $cells = StorageRowRepair::repair($table, $id, $take, $keep);
                } catch (\Throwable $ex) {
                    // this record is as it was; the next one. An error of the database or of a plugin can have values in its text
                    $reason = $ex instanceof StorageConversionException ? $ex->reason() : $say('repair_failed', ['id' => $id, 'error' => class_basename($ex)]);
                    if (!$ex instanceof StorageConversionException) {
                        Log::error('storage: exment:storage-clean --repair --rows, a record was not repaired', ['table_id' => $table->id, 'id' => $id, 'error' => get_class($ex), 'code' => $ex->getCode(), 'at' => $ex->getFile() . ':' . $ex->getLine()]);
                    }
                    if ($refused++ < self::LISTED_CELLS) {
                        $this->error('  ' . $reason);
                    }
                    continue;
                }
                if (count($cells) > 0) {
                    $repaired[] = $id;
                    $columns += $cells;
                }
            }
        } finally {
            // also when it is stopped on the way: what was done is recorded
            if (is_resource($file)) {
                fclose($file);
            }
            Log::info('storage: exment:storage-clean --repair --rows', ['table_id' => $table->id, 'take' => $take, 'repaired' => count($repaired), 'refused' => $refused, 'row_ids' => array_slice($repaired, 0, 1000), 'file' => $path]);
            if (count($repaired) > 0) {
                // the storage history of the table: no values
                $storage = TableStorage::fresh($table);
                $actor = \Exment::getUserId();
                \Exceedone\Exment\Services\Storage\StorageAudit::record((int)$table->id, $storage->state(), $storage->state(), $storage->generation(), $storage->generation(), [
                    'operation' => 'cells_repaired',
                    'take' => $take,
                    'rows' => count($repaired),
                    'columns' => array_map('strval', array_keys($columns)),
                    'row_ids' => array_slice($repaired, 0, 100),
                ], $actor === null ? null : intval($actor));
            }
        }
        $this->info('  ' . $say('repair_done', ['count' => count($repaired), 'refused' => $refused]));
        if (count($repaired) > 0) {
            $this->line('  ' . ($path === null ? $say('repair_kept_history') : $say('repair_kept_file', ['path' => $path])));
            if ($take === StorageCellRepair::TAKE_JSON) {
                $this->line('  ' . $say('repair_totals'));
            }
            foreach (PluginSqlWrites::ofPluginsOf($table) as $plugin => $places) {
                $listed = implode(', ', array_slice($places, 0, PluginValueNotices::MAX_PLACES)) . (count($places) > PluginValueNotices::MAX_PLACES ? ', ...' : '');
                $this->warn('  ' . $say('repair_plugin', ['plugin' => $plugin, 'places' => $listed]));
            }
        }
        return $refused > 0 ? 1 : 0;
    }

    /** The side --take names (StorageCellRepair::TAKE_TYPED, TAKE_JSON), or null. */
    private function take(): ?string
    {
        $take = $this->option('take');
        return is_string($take) && $take !== '' ? $take : null;
    }

    /**
     * --repair: the cells of the rows the last verification left pending that hold the same value in another form, and
     * with --take the cells whose JSON says another value. Each cell taken by --take is printed old -> new.
     *
     * @return array{0: array<int, int>, 1: int} the ids of the rows repaired, the cells taken from the JSON (what Exment shows changed)
     */
    private function repairCells(CustomTable $table): array
    {
        $storage = TableStorage::fresh($table);
        $run = StorageRunRepository::latest((int)$table->id, StorageRunRepository::KIND_VERIFY, $storage->generation());
        if ($run === null) {
            return [[], 0];
        }
        $ids = DB::table(StorageRunRepository::PENDING)->where('run_id', $run->id)->orderBy('row_id')->pluck('row_id')->map(function ($id) {
            return intval($id);
        })->all();
        $take = $this->take();
        $result = StorageCellRepair::repair($table, $ids, $take);
        foreach ($result['repaired'] as $id => $columns) {
            $fromTheJson = array_keys(array_filter($result['taken'][$id] ?? [], function ($cell) {
                return $cell['take'] === StorageCellRepair::TAKE_JSON;
            }));
            $this->line("  repaired row {$id}: " . implode(', ', $columns) . (count($fromTheJson) > 0
                ? ' (--take=json: the typed column and value_original written from the JSON)'
                : ' (the JSON set to what Exment shows, the typed column and value_original from it)'));
            foreach ($result['taken'][$id] ?? [] as $name => $cell) {
                $this->line('    took ' . StorageCellRepair::describe($table, (string)$name, $cell));
            }
        }
        foreach ($result['left'] as $id => $cells) {
            foreach ($cells as $name => $kind) {
                $this->error("  not repaired row {$id}: {$name} -> " . StorageCellRepair::hint($kind));
            }
        }
        $fromJson = 0;
        foreach ($result['taken'] as $cells) {
            foreach ($cells as $cell) {
                if ($cell['take'] === StorageCellRepair::TAKE_JSON) {
                    $fromJson++;
                }
            }
        }
        Log::info('storage: exment:storage-clean --repair', ['table_id' => $table->id, 'take' => $take, 'repaired' => $result['repaired'],
            'taken' => array_map('array_keys', $result['taken']), 'left' => array_map('array_keys', $result['left'])]);
        return [array_keys($result['repaired']), $fromJson];
    }

    /**
     * --dry-run --repair: every cell of the table the repair would write (old -> new) and every cell it would leave,
     * read from the rows as they are (no verification run, nothing written).
     */
    private function listRepair(CustomTable $table): void
    {
        $take = $this->take();
        $db = getDBTableName($table);
        $select = ['id', 'value', PhysicalNaming::VALUE_ORIGINAL];
        foreach (Projection::plan($table) as [$pcol]) {
            $select[] = $pcol;
        }
        $write = 0;
        $leave = 0;
        $printed = 0;
        DB::table($db)->select($select)->orderBy('id')->chunkById(1000, function ($chunk) use ($table, $take, &$write, &$leave, &$printed) {
            foreach ($chunk as $row) {
                foreach (StorageCellRepair::plan($table, (array)$row, $take) as $name => $cell) {
                    if ($cell['take'] === null) {
                        $leave++;
                        $line = "  dry run: would leave row {$row->id}: {$name} -> " . StorageCellRepair::hint($cell['kind']);
                    } else {
                        $write++;
                        $line = "  dry run: would repair row {$row->id}: " . StorageCellRepair::describe($table, (string)$name, $cell);
                    }
                    if ($printed < self::LISTED_CELLS) {
                        $this->line($line);
                        $printed++;
                    }
                }
            }
        });
        if ($write + $leave > $printed) {
            $this->line('  dry run: ' . ($write + $leave - $printed) . ' more cell(s) not listed');
        }
        $this->line('  dry run: --repair' . ($take !== null ? " --take={$take}" : '') . " would write {$write} cell(s) and leave {$leave}");
    }

    /**
     * How the cells of a row that differ are stored, without their values: whether the JSON has the key and whether it
     * is a JSON null, whether the typed column is NULL, whether value_original has an entry (and whether it is null).
     *
     * @param mixed $columns the column names of the pending row
     * @return array<int, string>
     */
    public static function describeCells(CustomTable $table, int $rowId, $columns): array
    {
        if (!is_array($columns)) {
            return [];
        }
        $db = getDBTableName($table);
        $pcols = [];
        $select = ['id', 'value', PhysicalNaming::VALUE_ORIGINAL];
        foreach (Projection::plan($table) as [$pcol, $name]) {
            $pcols[$name] = $pcol;
            $select[] = $pcol;
        }
        $row = DB::table($db)->where('id', $rowId)->first($select);
        if ($row === null) {
            return ['the row is gone'];
        }
        $raw = (array)$row;
        $json = Projection::decode($raw['value']) ?? [];
        $original = Projection::decode($raw[PhysicalNaming::VALUE_ORIGINAL]) ?? [];
        $kinds = StorageCellRepair::classify($table, $raw);
        $out = [];
        foreach ($columns as $name) {
            $name = strval($name);
            $inJson = array_key_exists($name, $json);
            $typed = isset($pcols[$name]) ? ($raw[$pcols[$name]] ?? null) : null;
            $line = $name . ': JSON ' . (!$inJson ? 'has no key' : ($json[$name] === null ? 'null' : 'has a ' . gettype($json[$name])))
                . ', typed column ' . (!isset($pcols[$name]) ? 'none' : ($typed === null ? 'NULL' : 'has a value'))
                . ', value_original ' . (!array_key_exists($name, $original) ? 'no entry' : ($original[$name] === null ? 'entry null' : 'has an entry'));
            if (isset($kinds[$name])) {
                $line .= ' -> ' . StorageCellRepair::hint($kinds[$name]);
            }
            $out[] = $line;
        }
        return $out;
    }

    private function attestation(): DrainAttestation
    {
        return new DrainAttestation(
            'exment:storage-clean' . (\Exment::getUserId() !== null ? ' (user ' . \Exment::getUserId() . ')' : ''),
            new \DateTimeImmutable(),
            array_fill_keys(DrainAttestation::REQUIRED, true),
            'the operator ran exment:storage-clean' . (boolval($this->option('force')) ? ' --force' : (boolval($this->option('yes')) ? ' --yes' : ' and confirmed'))
        );
    }

    /**
     * The snapshot of a table: rows (deleted ones included), deleted rows, the checksum of the public value of every
     * row (in the order of the ids, read without the model) and the checksum of the values of the first MODEL_ROWS rows
     * read through the model.
     *
     * @param RowSnapshot|null $rowsOf gets every row
     * @param RowSnapshot|null $modelOf gets the rows read through the model
     * @param array<int, array<int, string>>|null $jsonKeys gets the rows with a key of a typed column in the JSON
     * @return array{rows: int, deleted: int, checksum: string, model_rows: int, model_checksum: string}
     */
    public static function snapshot(CustomTable $table, ?RowSnapshot $rowsOf = null, ?RowSnapshot $modelOf = null, ?array &$jsonKeys = null): array
    {
        $typed = [];
        $db = getDBTableName($table);
        $select = ['id', 'value', 'deleted_at', PhysicalNaming::VALUE_ORIGINAL];
        foreach (Projection::plan($table) as [$pcol, $name]) {
            $select[] = $pcol;
            $typed[$name] = true;
        }
        $hash = hash_init('sha256');
        $rows = 0;
        DB::table($db)->select($select)->orderBy('id')->chunkById(1000, function ($chunk) use ($table, $hash, &$rows, $rowsOf, $typed, &$jsonKeys) {
            foreach ($chunk as $row) {
                $public = PublicValueResolver::publicOfStored($table, (array)$row) ?? [];
                if ($jsonKeys !== null && count($keys = array_intersect_key(Projection::decode($row->value) ?? [], $typed)) > 0) {
                    $jsonKeys[intval($row->id)] = array_map('strval', array_keys($keys));
                }
                ksort($public);
                $json = strval(json_encode($public, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
                hash_update($hash, $row->id . "\t" . $json . "\n");
                $rowsOf?->add(intval($row->id), $public, $json, $row->deleted_at !== null);
                $rows++;
            }
        });
        $model = hash_init('sha256');
        $modelRows = 0;
        $class = getModelName($table);
        foreach ($class::query()->withoutGlobalScopes()->orderBy('id')->limit(self::MODEL_ROWS)->get() as $value) {
            $public = $value->value;
            $public = is_array($public) ? $public : [];
            ksort($public);
            $json = strval(json_encode($public, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            hash_update($model, $value->id . "\t" . $json . "\n");
            $modelOf?->add(intval($value->id), $public, $json, $value->deleted_at !== null);
            $modelRows++;
        }
        return [
            'rows' => $rows,
            'deleted' => (int)DB::table($db)->whereNotNull('deleted_at')->count(),
            'checksum' => hash_final($hash),
            'model_rows' => $modelRows,
            'model_checksum' => hash_final($model),
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<int, string> the names of what differs
     */
    public static function compare(array $before, array $after): array
    {
        $differences = [];
        foreach ($before as $key => $value) {
            if (($after[$key] ?? null) !== $value) {
                $differences[] = (string)$key;
            }
        }
        return $differences;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function printSnapshot(string $when, array $snapshot): void
    {
        $this->line("  snapshot {$when}: rows {$snapshot['rows']} (deleted {$snapshot['deleted']}), public values sha256 {$snapshot['checksum']}, "
            . "first {$snapshot['model_rows']} rows through the model sha256 {$snapshot['model_checksum']}");
    }

    /**
     * The rows the model reads otherwise than before, without the ones whose stored values changed.
     *
     * @param array<int, int> $touched ids of the rows whose stored values changed
     * @return array<int, int>
     */
    private static function readOtherwise(RowSnapshot $before, RowSnapshot $after, array $touched): array
    {
        $model = $before->compare($after);
        // deleted: in the table, and not returned by the model any more
        return array_values(array_diff(array_merge($model['changed'], $model['deleted'], array_keys($model['emptied'])), $touched));
    }

    /**
     * Whether the model (what the API and the export read) gives the values the row holds, both read under one lock. One row
     * in a transaction of its own: others save meanwhile.
     */
    private static function readsAsStored(CustomTable $table, int $id): bool
    {
        return DB::transaction(function () use ($table, $id) {
            TableStorage::lockedForWrite(intval($table->id)); // first, as a save does
            $row = DB::table(getDBTableName($table))->where('id', $id)->lockForUpdate()->first();
            $model = getModelName($table)::query()->withoutGlobalScopes()->where('id', $id)->lockForUpdate()->first();
            if ($row === null || $model === null) {
                return $row === null && $model === null;
            }
            $stored = PublicValueResolver::publicOfStored($table, (array)$row) ?? [];
            $read = is_array($model->value) ? $model->value : [];
            ksort($stored);
            ksort($read);
            return json_encode($stored) === json_encode($read);
        });
    }

    /**
     * The rows of these that are in the table and were not saved since: an older updated_at, or none.
     *
     * @param array<int, int> $ids
     * @return array<int, int>
     */
    private static function notSavedSince(CustomTable $table, array $ids, string $began): array
    {
        $silent = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::table(getDBTableName($table))->whereIn('id', $chunk)->orderBy('id')->pluck('updated_at', 'id') as $id => $savedAt) {
                if ($savedAt === null || strval($savedAt) < $began) {
                    $silent[] = intval($id);
                }
            }
        }
        return $silent;
    }

    /**
     * @param array<int, int> $ids
     */
    private static function ids(array $ids): string
    {
        sort($ids);
        return implode(', ', array_slice($ids, 0, self::LISTED_SAVED)) . (count($ids) > self::LISTED_SAVED ? ', ... (' . count($ids) . ')' : '');
    }

    /**
     * The rows to look at, with their columns and when they were saved last: the first ones on the screen, all of them in
     * a file (ids and column names, no values), or in the log when the file cannot be written.
     *
     * @param array<int, array<int, string>> $rows id => column names
     * @param string $kind the end of the name of the file
     * @return string where all ids are, for the summary
     */
    private function printRows(CustomTable $table, string $message, array $rows, string $kind): string
    {
        if (count($rows) === 0) {
            return '';
        }
        $this->error('  ' . exmtrans($message, ['count' => count($rows)]));
        $listed = array_slice($rows, 0, self::LISTED_CELLS, true);
        $saved = DB::table(getDBTableName($table))->whereIn('id', array_keys($listed))->pluck('updated_at', 'id');
        foreach ($listed as $id => $columns) {
            $this->line("    id {$id}" . (count($columns) > 0 ? ': ' . implode(', ', $columns) : '') . ' (updated_at ' . strval($saved[$id] ?? '-') . ')');
        }
        if (count($rows) > count($listed)) {
            $this->line('    ... ' . (count($rows) - count($listed)) . ' more');
        }
        $context = ['table_id' => $table->id, 'why' => $message, 'count' => count($rows)];
        $path = self::writeRows($table, $rows, $kind);
        if ($path !== null) {
            Log::warning('storage: exment:storage-clean, rows to check', $context + ['file' => $path]);
            $where = exmtrans('storage_conversion.clean_ids_file', ['path' => $path]);
        } else {
            foreach (array_chunk(array_keys($rows), 5000) as $ids) {
                Log::warning('storage: exment:storage-clean, rows to check', $context + ['ids' => implode(',', $ids)]);
            }
            $where = exmtrans('storage_conversion.clean_ids_log');
        }
        $this->warn('  ' . $where);
        return ' ' . $where;
    }

    /**
     * @param array<int, array<int, string>> $rows id => column names
     * @return string|null the path of the file, null when it could not be written
     */
    private static function writeRows(CustomTable $table, array $rows, string $kind): ?string
    {
        [$path, $file] = self::openFile($table, $kind, "id,columns\n");
        if ($file === false) {
            return null;
        }
        $done = true;
        foreach ($rows as $id => $columns) {
            $line = $id . ',' . implode(' ', $columns) . "\n";
            $done = $done && fwrite($file, $line) === strlen($line);
        }
        $done = fclose($file) && $done;
        if (!$done) {
            @unlink($path);
            return null;
        }
        return $path;
    }

    /**
     * A new file of this command in storage/logs, with its first line.
     *
     * @param int|null $permission null: as the log
     * @return array{0: string, 1: resource|false} its path, false: it could not be written
     */
    private static function openFile(CustomTable $table, string $kind, string $head, ?int $permission = null): array
    {
        $name = strval(preg_replace('/[^A-Za-z0-9_\-]/', '_', strval($table->table_name)));
        // no .log: the pages of the logs and their clean-up take these
        $path = storage_path('logs/storage-clean_' . $name . '_' . now()->format('Ymd_His') . "_{$kind}.csv");
        $file = @fopen($path, 'xb');
        if ($file === false) {
            return [$path, false];
        }
        // as the log: its setting, else what the server gives a new file
        $permission = $permission ?? config('logging.channels.' . strval(config('logging.default')) . '.permission');
        if (is_int($permission)) {
            @chmod($path, $permission);
        }
        if (fwrite($file, $head) !== strlen($head)) {
            return [$path, false];
        }
        return [$path, $file];
    }

    /** The table read again (its storage state changed: the cached model holds the old one). */
    private static function fresh(CustomTable $table): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $fresh = CustomTable::getEloquent(intval($table->id));
        return $fresh instanceof CustomTable ? $fresh : $table;
    }
}
