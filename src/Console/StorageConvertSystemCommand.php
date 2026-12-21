<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\ConversionEligibility;
use Exceedone\Exment\Services\Storage\ConversionSwitch;
use Exceedone\Exment\Services\Storage\CutoverConfirmation;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\Storage\PhysicalOnlyPlugins;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageBackfill;
use Exceedone\Exment\Services\Storage\StorageL5Report;
use Exceedone\Exment\Services\Storage\StorageRunner;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\SystemTableConversion;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\ValueKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Converts the SYSTEM tables of an existing site (users, organizations, mail templates, ...) into their typed columns,
 * with the steps of a user table: provision -> dual write -> backfill -> verify -> cutover (physical_read; the JSON
 * copy is kept, exment:storage-clean takes it out afterwards). Off by default (SystemTableConversion:
 * EXMENT_STORAGE_SYSTEM_TABLES_CONVERTIBLE=true), and the conversion must be available on the site (ConversionSwitch).
 *
 * For each table:
 *  - refused while an active plugin has declared neither "storage_column_ready" nor "storage_physical_only_ready" in
 *    its config.json (any plugin can read the users and the organizations: PhysicalOnlyPlugins::notColumnReady), or
 *    for any other blocker of the conversion (ConversionEligibility);
 *  - a table already in its typed columns (physical_read, cleaned) is left;
 *  - a table left between two steps (a run that stopped) goes on from its step;
 *  - when the backfill or the verification does not pass, the dual write is cancelled (back to provisioned: the JSON
 *    is the only copy again, complete) and the rows that differ are printed.
 * --dry-run changes nothing: it lists every system table, its state, its rows and what would refuse it.
 * The cutover is confirmed in the name of a System Administrator: the user logged in, or --admin (user code or id).
 * In production --force is required.
 */
class StorageConvertSystemCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'exment:storage-convert-system
        {table? : system table name or id}
        {--all : every system table not yet in its typed columns}
        {--dry-run : list the system tables, their state and what would refuse them; change nothing}
        {--admin= : the System Administrator (user code or id) in whose name the cutover is confirmed}
        {--force : run in production; no question}';

    /**
     * @var string
     */
    protected $description = 'Convert the system tables (users, organizations, ...) of an existing site into their typed columns (hybrid storage; off unless EXMENT_STORAGE_SYSTEM_TABLES_CONVERTIBLE=true).';

    public function handle(): int
    {
        $dryRun = boolval($this->option('dry-run'));
        if (!TableStorage::installed()) {
            $this->error('the storage columns are not installed (run the migrations)');
            return 1;
        }
        $tables = $this->targets($dryRun);
        if ($tables === null) {
            return 1;
        }
        if ($dryRun) {
            return $this->dryRun($tables);
        }
        if (!SystemTableConversion::enabled()) {
            $this->error('the conversion of the system tables is off: set EXMENT_STORAGE_SYSTEM_TABLES_CONVERTIBLE=true (and clear the config cache) to allow it; --dry-run lists what it would do');
            return 1;
        }
        $availability = app(ConversionAvailability::class);
        if (!$availability->isAvailable()) {
            $this->error('the conversion is not available on this site: ' . implode(' ', array_map(function ($code) {
                return ConversionSwitch::noteOf(strval($code));
            }, $availability->missing())));
            return 1;
        }
        if (app()->environment('production') && !boolval($this->option('force'))) {
            $this->error('production: run it with --force (take a backup of the database first)');
            return 1;
        }
        $adminId = $this->adminId();
        if ($adminId === null) {
            return 1;
        }
        if (count($tables) === 0) {
            $this->info('no system table to convert');
            return 0;
        }
        if (!boolval($this->option('force')) && $this->input->isInteractive()
            && !$this->confirm('No plugin, script or SQL outside Exment writes `value` of ' . implode(', ', array_map(function ($t) {
                return $t->table_name;
            }, $tables)) . ' while this runs, and a backup of the database was taken. Go on?', false)) {
            $this->info('nothing changed');
            return 1;
        }

        $results = [];
        foreach ($tables as $table) {
            try {
                $reason = $this->runTable($table, $adminId);
            } catch (StorageConversionException $ex) {
                $reason = 'refused: ' . $ex->getMessage();
            } catch (\Throwable $ex) {
                Log::error('storage: exment:storage-convert-system failed', ['table_id' => $table->id, 'exception' => $ex]);
                $reason = 'error: ' . get_class($ex) . ': ' . $ex->getMessage();
            }
            if ($reason !== null) {
                $this->error("  NOT converted: {$reason}");
            }
            $storage = TableStorage::fresh($table);
            $results[] = [$table->table_name, $reason, $storage->state() . '/gen' . $storage->generation()];
        }

        $this->line('');
        $this->info('summary:');
        $failed = 0;
        foreach ($results as [$name, $reason, $state]) {
            if ($reason === null) {
                $this->line("  {$name}: converted (now {$state})");
                continue;
            }
            $failed++;
            $this->error("  {$name}: NOT converted (now {$state}): {$reason}");
        }
        if ($failed === 0) {
            $this->line('the JSON copy is kept; php artisan exment:storage-clean <table> takes it out (refused while an active plugin lacks "' . PhysicalOnlyPlugins::READY_KEY . '")');
        }
        return $failed > 0 ? 1 : 0;
    }

    /**
     * The system table named, or with --all (and --dry-run) every system table (with --all, not --dry-run: only those not
     * yet in their typed columns).
     *
     * @return array<int, CustomTable>|null null: an error was printed
     */
    private function targets(bool $dryRun): ?array
    {
        $name = $this->argument('table');
        if (is_string($name) && $name !== '') {
            $table = CustomTable::getEloquent(ctype_digit($name) ? intval($name) : $name);
            if (!($table instanceof CustomTable)) {
                $this->error("no table: {$name}");
                return null;
            }
            if (!ConversionEligibility::isSystemTable($table)) {
                $this->error("{$table->table_name} is not a system table: the page of the conversion converts it");
                return null;
            }
            return [$table];
        }
        if (!boolval($this->option('all')) && !$dryRun) {
            $this->error('name a system table, or use --all (--dry-run lists them)');
            return null;
        }
        $tables = SystemTableConversion::tables();
        if ($dryRun) {
            return $tables;
        }
        return array_values(array_filter($tables, function (CustomTable $table) {
            return !in_array(TableStorage::fresh($table)->state(), [StorageState::PHYSICAL_READ, StorageState::CLEANED, StorageState::CLEANING, StorageState::REHYDRATING], true);
        }));
    }

    /**
     * @param array<int, CustomTable> $tables
     */
    private function dryRun(array $tables): int
    {
        $this->info('the conversion of the system tables is ' . (SystemTableConversion::enabled() ? 'ON' : 'OFF (EXMENT_STORAGE_SYSTEM_TABLES_CONVERTIBLE)')
            . '; the conversion on this site is ' . (app(ConversionAvailability::class)->isAvailable() ? 'available' : 'not available'));
        if (count($tables) > 0) {
            $plugins = PhysicalOnlyPlugins::notColumnReady($tables[0]);
            $this->line('active plugins that refuse the conversion of the system tables (neither "' . NewTableStorage::PLUGIN_READY_KEY . '" nor "'
                . PhysicalOnlyPlugins::READY_KEY . '" in their config.json): ' . (count($plugins) > 0 ? implode(', ', $plugins) : 'none'));
            $plugins = PhysicalOnlyPlugins::notReady($tables[0]);
            $this->line('active plugins that refuse exment:storage-clean of the system tables (no "' . PhysicalOnlyPlugins::READY_KEY . '"): '
                . (count($plugins) > 0 ? implode(', ', $plugins) : 'none'));
        }
        $schema = app(PhysicalSchemaManager::class);
        foreach ($tables as $table) {
            $table = self::fresh($table);
            $storage = TableStorage::fresh($table);
            $rows = DB::table(getDBTableName($table))->count();
            $line = "  {$table->table_name} (id {$table->id}): {$storage->mode()}/{$storage->state()}, {$rows} rows: ";
            if (in_array($storage->state(), [StorageState::PHYSICAL_READ, StorageState::CLEANED, StorageState::CLEANING, StorageState::REHYDRATING], true)) {
                $this->line($line . 'already in its typed columns');
                continue;
            }
            $eligibility = ConversionEligibility::check($table, $plan = $schema->plan($table));
            // a table between two steps goes on from there (its state is not a blocker for this command)
            $blockers = array_filter($eligibility->blockers(), function ($b) use ($storage) {
                return !(($b['code'] ?? '') === 'state_not_json' && in_array($storage->state(), StorageState::dualWriteStates(), true));
            });
            if (count($blockers) === 0) {
                $this->line($line . 'would be converted (' . count($plan->toAdd()) . ' typed columns to add)');
                continue;
            }
            $this->line($line . 'would be refused: ' . implode('; ', array_map(function ($b) {
                return strval($b['code'] ?? '') . (isset($b['column']) ? " ({$b['column']})" : '') . ': ' . strval($b['message'] ?? '');
            }, $blockers)));
        }
        return 0;
    }

    /**
     * @return string|null why the table was not converted, null when it was (or already is)
     */
    private function runTable(CustomTable $table, int $adminId): ?string
    {
        $transitions = app(StorageTransitions::class);
        // at most one pass per step; a step that does not move the state stops the loop
        for ($i = 0; $i < 10; $i++) {
            $table = self::fresh($table);
            $storage = TableStorage::fresh($table);
            $state = $storage->state();
            $this->info("table {$table->table_name} (id {$table->id}): {$storage->mode()}/{$state}");
            switch ($state) {
                case StorageState::PHYSICAL_READ:
                case StorageState::CLEANED:
                    return null;
                case StorageState::JSON:
                case StorageState::PROVISIONING:
                    $eligibility = ConversionEligibility::check($table, app(PhysicalSchemaManager::class)->plan($table));
                    if (!$eligibility->isEligible()) {
                        return 'refused: ' . implode('; ', array_map(function ($b) {
                            return strval($b['code'] ?? '') . ': ' . strval($b['message'] ?? '');
                        }, $eligibility->blockers()));
                    }
                    $added = app(PhysicalSchemaManager::class)->provision($table);
                    $this->line('  provisioned: ' . count($added['added']) . ' typed columns added');
                    break;
                case StorageState::PROVISIONED:
                    $transitions->startDualWrite($table, $adminId);
                    $this->line('  dual write started');
                    // the attestation of the backfill must follow the start of the dual write (a time in seconds)
                    sleep(1);
                    break;
                case StorageState::DUALWRITE:
                    $transitions->startBackfill($table, $this->attestation(), $adminId);
                    break;
                case StorageState::BACKFILLING:
                    $reason = $this->runToEnd(app(StorageBackfill::class), $table, 'backfill', false);
                    if ($reason !== null) {
                        return $this->cancel($table, $adminId, $reason);
                    }
                    $transitions->startVerification($table, $adminId);
                    break;
                case StorageState::VERIFYING:
                    $reason = $this->runToEnd(app(StorageVerifier::class), $table, 'verification', true);
                    if ($reason !== null) {
                        return $this->cancel($table, $adminId, $reason);
                    }
                    $transitions->awaitConfirmation($table, $adminId);
                    break;
                case StorageState::AWAITING_CONFIRMATION:
                    // the confirmation and the attestation must follow the end of the verification (a time in seconds)
                    sleep(1);
                    $run = StorageRunRepository::latest((int)$table->id, StorageRunRepository::KIND_VERIFY, $storage->generation());
                    if (!$run) {
                        return $this->cancel($table, $adminId, 'no verification of the current generation');
                    }
                    $transitions->cutover($table, new CutoverConfirmation($adminId, (int)$run->id, (int)$run->generation,
                        StorageL5Report::fromRun($run)->version(), new \DateTimeImmutable()), $this->attestation(), $adminId);
                    $this->line('  cutover: the typed columns are read');
                    break;
                default:
                    return "refused: the state is {$storage->mode()}/{$state}";
            }
            System::clearCache();
        }
        return 'stopped: the conversion did not end in its steps (state ' . TableStorage::fresh($table)->state() . ')';
    }

    /**
     * Run a backfill or a verification to its end.
     *
     * @return string|null why it did not pass, null when it passed
     */
    private function runToEnd(StorageRunner $runner, CustomTable $table, string $what, bool $verification): ?string
    {
        $started = microtime(true);
        $status = $runner->run($table, StorageRunner::DEFAULT_BATCH);
        $counts = $status['counts'] ?? [];
        $this->line("  {$what}: " . strval($status['status'] ?? '-') . '/' . strval($status['result'] ?? '-')
            . ', rows ' . intval($counts['rows'] ?? 0) . ', pending ' . intval($status['pending'] ?? 0)
            . ' (' . number_format(microtime(true) - $started, 1) . ' s)');
        $passed = ($status['status'] ?? null) === StorageRunRepository::STATUS_COMPLETED && intval($status['pending'] ?? 0) === 0
            && (!$verification || ($status['result'] ?? null) === StorageRunRepository::RESULT_PASSED);
        if ($passed) {
            return null;
        }
        $examples = [];
        foreach (StorageRunRepository::pending(intval($status['run_id'] ?? 0), 20) as $pending) {
            $examples[] = "row {$pending->row_id}: {$pending->reason} " . strval($pending->columns ?? '');
        }
        foreach ($examples as $example) {
            $this->error("  {$example}");
        }
        return "{$what} did not pass (" . strval($status['status'] ?? '-') . '/' . strval($status['result'] ?? '-') . ', '
            . intval($status['pending'] ?? 0) . ' row(s) pending' . (!empty($status['error']) ? ', ' . strval($status['error']) : '') . ')';
    }

    /** Stop the dual write (back to provisioned: the JSON is read and written alone again) and say why. */
    private function cancel(CustomTable $table, int $adminId, string $reason): string
    {
        try {
            app(StorageTransitions::class)->cancel(self::fresh($table), $adminId);
            return $reason . '; the dual write was stopped (provisioned: the JSON is the only copy again); run the command again after the rows are repaired';
        } catch (\Throwable $ex) {
            return $reason . '; the dual write could not be stopped: ' . $ex->getMessage();
        }
    }

    /**
     * The System Administrator in whose name the cutover is confirmed: --admin (user code or id), or the user logged in.
     */
    private function adminId(): ?int
    {
        $admin = $this->option('admin');
        $id = null;
        if (is_string($admin) && $admin !== '') {
            $users = CustomTable::getEloquent(SystemTableName::USER);
            if ($users instanceof CustomTable) {
                $found = $users->getValueModel()->query()->where(ValueKey::of(SystemTableName::USER, 'user_code'), $admin)->value('id');
                if ($found === null && ctype_digit($admin)) {
                    $found = $users->getValueModel()->query()->where('id', intval($admin))->value('id');
                }
                $id = $found === null ? null : intval($found);
            }
        } elseif (\Exment::getUserId() !== null) {
            $id = intval(\Exment::getUserId());
        }
        if ($id === null) {
            $this->error('name the System Administrator who confirms the cutover: --admin=<user code or id>');
            return null;
        }
        if (!collect(System::system_admin_users())->contains($id)) {
            $this->error("--admin: the user {$id} is not a System Administrator");
            return null;
        }
        return $id;
    }

    private function attestation(): DrainAttestation
    {
        return new DrainAttestation(
            'exment:storage-convert-system',
            new \DateTimeImmutable(),
            array_fill_keys(DrainAttestation::REQUIRED, true),
            'the operator ran exment:storage-convert-system' . (boolval($this->option('force')) ? ' --force' : ' and confirmed')
        );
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
