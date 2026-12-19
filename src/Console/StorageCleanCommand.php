<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalOnlyPlugins;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Services\Storage\PublicValueResolver;
use Exceedone\Exment\Services\Storage\StorageCleanup;
use Exceedone\Exment\Services\Storage\StorageRehydrate;
use Exceedone\Exment\Services\Storage\StorageRunner;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\TableStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Takes the JSON copy of the single-valued columns out of the rows of tables that read their typed columns
 * (physical_read -> cleaning -> cleaned), or writes it back (--rehydrate: cleaned -> rehydrating -> physical_read).
 * The only way into these states besides the steps an administrator starts: nothing enters them on its own.
 *
 * For each table:
 *  1. refused unless the state fits (physical_read, or cleaning to go on; with --rehydrate cleaned, cleaning or
 *     rehydrating), the database is MySQL or MariaDB, and (cleanup) no active plugin that uses the table lacks
 *     "storage_physical_only_ready" in its config.json;
 *  2. a snapshot before: the number of rows (deleted ones included), a checksum of the public value of every row (in
 *     the order of the ids: the value the screens, the API and the CSV show) and a checksum of the values of the first
 *     1,000 rows read through the model (what the API and the export read);
 *  3. --dry-run stops here: nothing is changed;
 *  4. cleanup: the verification (physical_read) must pass, then startCleanup, the cleanup run (resumable: a stopped
 *     command is run again and goes on), finishCleanup. --rehydrate: startRehydrate, the rehydrate run,
 *     finishRehydrate, and a verification of physical_read (the rollback to JSON relies on it);
 *  5. a snapshot after, compared with the one before; any difference is reported (exit code 1).
 * A run that finds rows whose JSON says something else than their typed columns (written around Exment) leaves them
 * as they are and stops with their ids and columns; the table stays in its state. In production --force is required.
 */
class StorageCleanCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'exment:storage-clean
        {table? : table name or id}
        {--all : every table in a state the command takes}
        {--dry-run : only take the snapshot and show what would be done}
        {--rehydrate : write the JSON copy back (cleaned -> physical_read)}
        {--force : run in production; no question}';

    /**
     * @var string
     */
    protected $description = 'Take the JSON copy of the single-valued columns out of tables reading their typed columns (hybrid storage), or write it back with --rehydrate.';

    /** The rows of the snapshot read through the model. */
    public const MODEL_ROWS = 1000;

    public function handle(): int
    {
        $rehydrate = boolval($this->option('rehydrate'));
        $dryRun = boolval($this->option('dry-run'));
        if (!TableStorage::installed()) {
            $this->error('the storage columns are not installed (run the migrations)');
            return 1;
        }
        if (app()->environment('production') && !$dryRun && !boolval($this->option('force'))) {
            $this->error('production: run it with --force (take a backup of the database first)');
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
        if (!$dryRun && !boolval($this->option('force')) && $this->input->isInteractive()
            && !$this->confirm('No plugin, script or SQL outside Exment writes `value` of ' . implode(', ', array_map(function ($t) {
                return $t->table_name;
            }, $tables)) . ' while this runs, and a backup of the database was taken. Go on?', false)) {
            $this->info('nothing changed');
            return 1;
        }

        $failed = 0;
        foreach ($tables as $table) {
            try {
                $ok = $this->runTable($table, $rehydrate, $dryRun);
            } catch (StorageConversionException $ex) {
                $this->error("  refused: {$ex->getMessage()}");
                $ok = false;
            }
            if (!$ok) {
                $failed++;
            }
        }
        return $failed > 0 ? 1 : 0;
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
        $states = $rehydrate ? [StorageState::CLEANED, StorageState::CLEANING, StorageState::REHYDRATING] : [StorageState::PHYSICAL_READ, StorageState::CLEANING];
        $tables = [];
        foreach (DB::table('custom_tables')->whereIn('storage_state', $states)->where('storage_mode', 'physical')->orderBy('id')->pluck('id') as $id) {
            $table = CustomTable::getEloquent(intval($id));
            if ($table instanceof CustomTable) {
                $tables[] = $table;
            }
        }
        return $tables;
    }

    private function runTable(CustomTable $table, bool $rehydrate, bool $dryRun): bool
    {
        $table = static::fresh($table);
        $storage = TableStorage::fresh($table);
        $this->info("table {$table->table_name} (id {$table->id}): {$storage->mode()}/{$storage->state()}");
        $allowed = $rehydrate ? [StorageState::CLEANED, StorageState::CLEANING, StorageState::REHYDRATING] : [StorageState::PHYSICAL_READ, StorageState::CLEANING];
        if (!$storage->readsPhysical() || !in_array($storage->state(), $allowed, true)) {
            $this->error('  refused: the state must be ' . implode(' or ', $allowed));
            return false;
        }
        StorageTransitions::assertCleanupDriver();
        if (!$rehydrate) {
            $notReady = PhysicalOnlyPlugins::notReady($table);
            if (count($notReady) > 0) {
                $this->error('  refused: plugins use this table and have not declared "' . PhysicalOnlyPlugins::READY_KEY . '": true in their config.json: ' . implode(', ', $notReady));
                return false;
            }
        }

        $before = static::snapshot($table);
        $this->printSnapshot('before', $before);
        if ($dryRun) {
            $this->line('  dry run: would ' . ($rehydrate
                ? ($storage->state() === StorageState::REHYDRATING ? 'go on writing the JSON copy back' : 'start writing the JSON copy back') . ', then return to physical_read and verify'
                : ($storage->state() === StorageState::CLEANING ? 'go on taking the JSON copy out' : 'verify, then take the JSON copy out') . ', then mark the table cleaned'));
            $this->info('  dry run: nothing changed');
            return true;
        }

        $transitions = app(StorageTransitions::class);
        $actor = \Exment::getUserId();
        $actor = $actor === null ? null : intval($actor);
        if ($rehydrate) {
            if ($storage->state() !== StorageState::REHYDRATING) {
                $transitions->startRehydrate($table, $actor);
                $this->line('  state: rehydrating');
            }
            if (!$this->runToEnd(app(StorageRehydrate::class), static::fresh($table), 'rehydrate')) {
                return false;
            }
            $transitions->finishRehydrate(static::fresh($table), $actor);
            $this->line('  state: physical_read');
            if (!$this->runToEnd(app(StorageVerifier::class), static::fresh($table), 'verification')) {
                return false;
            }
        } else {
            if ($storage->state() === StorageState::PHYSICAL_READ) {
                if (!$this->runToEnd(app(StorageVerifier::class), $table, 'verification')) {
                    return false;
                }
                $transitions->startCleanup(static::fresh($table), $this->attestation(), $actor);
                $this->line('  state: cleaning');
            }
            if (!$this->runToEnd(app(StorageCleanup::class), static::fresh($table), 'cleanup')) {
                $this->line('  the table stays in cleaning: repair the rows and run the command again, or write the copy back with --rehydrate');
                return false;
            }
            $transitions->finishCleanup(static::fresh($table), $actor);
            $this->line('  state: cleaned');
        }

        $after = static::snapshot(static::fresh($table));
        $this->printSnapshot('after', $after);
        $differences = static::compare($before, $after);
        Log::info('storage: exment:storage-clean', ['table_id' => $table->id, 'rehydrate' => $rehydrate, 'before' => $before, 'after' => $after, 'differences' => $differences]);
        if (count($differences) > 0) {
            $this->error('  the snapshots differ: ' . implode(', ', $differences) . ($rehydrate ? '' : ' (write the copy back with --rehydrate, or restore the backup)'));
            return false;
        }
        $this->info('  the snapshots are the same: done');
        return true;
    }

    /** Run a run to its end; false (printed) when it did not pass. */
    private function runToEnd(StorageRunner $runner, CustomTable $table, string $what): bool
    {
        $started = microtime(true);
        $status = $runner->run($table, StorageRunner::DEFAULT_BATCH);
        $counts = $status['counts'] ?? [];
        $this->line("  {$what}: " . strval($status['status'] ?? '-') . '/' . strval($status['result'] ?? '-')
            . ', rows ' . intval($counts['rows'] ?? 0) . ', written ' . intval($counts['written'] ?? 0) . ', pending ' . intval($status['pending'] ?? 0)
            . ' (' . number_format(microtime(true) - $started, 1) . ' s)');
        if (($status['status'] ?? null) === StorageRunRepository::STATUS_COMPLETED && ($status['result'] ?? null) === StorageRunRepository::RESULT_PASSED) {
            return true;
        }
        if (!empty($status['error'])) {
            $this->error("  {$what}: " . strval($status['error']));
        }
        foreach (StorageRunRepository::pending(intval($status['run_id'] ?? 0), 50) as $pending) {
            $this->error("  row {$pending->row_id}: {$pending->reason} " . strval($pending->columns ?? ''));
        }
        $this->error("  {$what} did not pass");
        return false;
    }

    private function attestation(): DrainAttestation
    {
        return new DrainAttestation(
            'exment:storage-clean' . (\Exment::getUserId() !== null ? ' (user ' . \Exment::getUserId() . ')' : ''),
            new \DateTimeImmutable(),
            array_fill_keys(DrainAttestation::REQUIRED, true),
            'the operator ran exment:storage-clean' . (boolval($this->option('force')) ? ' --force' : ' and confirmed')
        );
    }

    /**
     * The snapshot of a table: rows (deleted ones included), deleted rows, the checksum of the public value of every
     * row (in the order of the ids, read without the model) and the checksum of the values of the first MODEL_ROWS rows
     * read through the model.
     *
     * @return array{rows: int, deleted: int, checksum: string, model_rows: int, model_checksum: string}
     */
    public static function snapshot(CustomTable $table): array
    {
        $db = getDBTableName($table);
        $select = ['id', 'value', PhysicalNaming::VALUE_ORIGINAL];
        foreach (Projection::plan($table) as [$pcol]) {
            $select[] = $pcol;
        }
        $hash = hash_init('sha256');
        $rows = 0;
        DB::table($db)->select($select)->orderBy('id')->chunkById(1000, function ($chunk) use ($table, $hash, &$rows) {
            foreach ($chunk as $row) {
                $public = PublicValueResolver::publicOfStored($table, (array)$row) ?? [];
                ksort($public);
                hash_update($hash, $row->id . "\t" . json_encode($public, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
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
            hash_update($model, $value->id . "\t" . json_encode($public, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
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

    /** The table read again (its storage state changed: the cached model holds the old one). */
    private static function fresh(CustomTable $table): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $fresh = CustomTable::getEloquent(intval($table->id));
        return $fresh instanceof CustomTable ? $fresh : $table;
    }
}
