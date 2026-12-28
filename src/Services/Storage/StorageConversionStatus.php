<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

/**
 * Read-only status of the conversion of one table, for the management screen (Stage B block 5).
 *
 * Reads only: no lock, no DDL, no transition, no availability requirement. It reports the
 * preflight (ConversionEligibility + the physical schema plan) which is NOT the eligibility of
 * an action: every action re-checks its own preconditions in its service, under its own locks.
 * Counts, ids, column names and reason codes only - never a cell value.
 */
final class StorageConversionStatus
{
    /** @var PhysicalSchemaManager */
    private $schema;
    /** @var ConversionAvailability */
    private $availability;

    public function __construct(PhysicalSchemaManager $schema, ConversionAvailability $availability)
    {
        $this->schema = $schema;
        $this->availability = $availability;
    }

    /**
     * Whether a queued job runs inside the request that dispatches it (QUEUE_CONNECTION=sync): the
     * backfill and the verification dispatch their next part from the job, so on this driver the
     * whole run would be one HTTP request (ISS00064 H-09).
     */
    public static function queueRunsInline(): bool
    {
        return strval(config('queue.default')) === 'sync';
    }

    /** @return array{available: bool, missing: array<int, string>, driver: string, installed: bool, queue_inline: bool, worker_queues: string} */
    public function execution(): array
    {
        return [
            'available' => $this->availability->isAvailable(),
            'queue_inline' => static::queueRunsInline(),
            // the --queue of a worker that runs the conversion jobs (they have their own queue)
            'worker_queues' => StorageJobProgress::workerQueues(),
            'missing' => $this->availability->missing(),
            'driver' => PhysicalSchemaManager::driverFamily(),
            'installed' => TableStorage::installed() && DB::connection()->getSchemaBuilder()->hasTable(StorageRunRepository::RUNS),
        ];
    }

    /**
     * Business tables (R6: system tables are listed separately as not convertible).
     *
     * @return array<int, array<string, mixed>>
     */
    public function tables(): array
    {
        $rows = [];
        $plugins = PluginTableStorage::plugins();
        $started = microtime(true);
        // a queued step that failed and waits for "again": the list says so (the state alone reads "in progress")
        $failures = StorageJobFailure::latestOfTables();
        foreach (CustomTable::allRecords() as $table) {
            $storage = $this->storage($table);
            $rows[] = [
                'id' => (int)$table->id,
                'table_name' => (string)$table->table_name,
                'table_view_name' => (string)$table->table_view_name,
                'system_table' => ConversionEligibility::isSystemTable($table),
                // created by a plugin that has not declared it is ready for the typed columns
                'plugin_warning' => PluginTableStorage::warning($table, $plugins),
                'storage' => $storage ? $storage->toArray() : null,
                'failure' => $failures[(int)$table->id] ?? null,
                // rows with a value out of the range of its typed column (UnfitCells; kept a while for this list)
                'out_of_range' => static::listsUnfitRows($storage)
                    ? UnfitCells::outOfRangeRowsCached($table, microtime(true) - $started < UnfitCells::LIST_SCAN_SECONDS) : null,
            ];
        }
        return $rows;
    }

    /** @return array<string, mixed> */
    public function table(CustomTable $table): array
    {
        $storage = $this->storage($table);
        $plan = null;
        $planError = null;
        try {
            $plan = $this->schema->plan($table);
        } catch (\Throwable $ex) {
            $planError = get_class($ex);
        }
        $eligibility = TableStorage::installed() ? ConversionEligibility::check($table, $plan) : null;

        $generation = $storage ? $storage->generation() : 0;
        $runs = [];
        $l5 = null;
        if ($storage && DB::connection()->getSchemaBuilder()->hasTable(StorageRunRepository::RUNS)) {
            foreach ([StorageRunRepository::KIND_BACKFILL, StorageRunRepository::KIND_VERIFY, StagingCleanup::KIND] as $kind) {
                $run = StorageRunRepository::latest((int)$table->id, $kind, $generation);
                if ($run) {
                    $runs[$kind] = [
                        'id' => (int)$run->id,
                        'status' => $run->status,
                        'result' => $run->result,
                        'boundary_id' => (int)$run->boundary_id,
                        'checkpoint_id' => (int)$run->checkpoint_id,
                        'pending' => StorageRunRepository::pendingCount((int)$run->id),
                        'counts' => StorageRunRepository::counts($run),
                        'error' => $run->error,
                        'started_at' => $run->started_at,
                        'finished_at' => $run->finished_at,
                    ];
                    if ($kind === StorageRunRepository::KIND_VERIFY && $run->status === StorageRunRepository::STATUS_COMPLETED) {
                        $l5 = StorageL5Report::fromRun($run)->toArray();
                    }
                }
            }
        }

        // provisioning is complete only when the live schema has every planned column
        $provisionComplete = $plan !== null && empty($plan->toAdd()) && ($plan->valueOriginal()['action'] ?? null) === 'exists' && $plan->isProvisionable();

        $autoIndex = null;
        $indexOutcomes = [];
        try {
            $autoIndex = app(StorageAutoIndexer::class)->plan($table);
        } catch (\Throwable $ex) {
            $autoIndex = ['error' => get_class($ex)];
        }
        if (DB::connection()->getSchemaBuilder()->hasTable(StorageRunRepository::RUNS)) {
            $indexOutcomes = DB::table(StorageRunRepository::RUNS)->where('custom_table_id', $table->id)->where('kind', StorageAutoIndexer::KIND)
                ->orderByDesc('id')->limit(10)->get()->map(function ($run) {
                    $c = Projection::decode($run->counts) ?? [];
                    return ['status' => $run->status, 'result' => $run->result, 'index_name' => $c['index_name'] ?? null,
                        'column' => $c['column'] ?? null, 'reason' => $c['reason'] ?? null, 'finished_at' => $run->finished_at];
                })->all();
        }

        $state = $storage ? $storage->state() : null;
        return [
            // the queued step that failed last, while nothing came after it (StorageJobFailure)
            'failure' => StorageJobFailure::latest((int)$table->id),
            // the queued step: waiting for a worker or running, with a hint after a while (StorageJobProgress)
            'job' => StorageJobProgress::status((int)$table->id),
            // the state as the page says it: a step whose work is done says so, not "...ing" (ISS00064)
            'display_state' => static::displayState($state, $runs),
            'provision_complete' => $provisionComplete,
            'auto_index' => $autoIndex,
            'index_outcomes' => $indexOutcomes,
            'storage' => $storage ? $storage->toArray() : null,
            'plugin_warning' => PluginTableStorage::warning($table),
            'plugin_unknown_warning' => PluginTableStorage::unknownWarning($table),
            'preflight' => [
                'eligible' => $eligibility ? $eligibility->isEligible() : false,
                'blockers' => $eligibility ? $eligibility->blockers() : [['code' => 'storage_not_installed']],
                'warnings' => $eligibility ? $eligibility->warnings() : [],
                'dependencies' => $eligibility ? $eligibility->dependencies() : ConversionEligibility::DEPENDENCIES,
                'plan_error' => $planError,
            ],
            'plan' => $plan ? $plan->toArray() : null,
            'runs' => $runs,
            'l5_report' => $l5,
            'transitions' => $this->transitions((int)$table->id),
            // rows that differ in some columns, found by LateRows and left
            'late_rows' => LateRows::left()[(int)$table->id] ?? null,
            'created_physical' => $state === \Exceedone\Exment\Enums\StorageState::PHYSICAL_READ && static::createdPhysical((int)$table->id),
            // back in provisioned by a cancel of this generation, and the staging cleanup of it not finished: the typed
            // columns may still hold values, so the return to JSON (deprovision) waits for the cleanup
            'cleanup_needed' => $state === \Exceedone\Exment\Enums\StorageState::PROVISIONED
                && static::cleanupNeeded((int)$table->id, $generation, $runs[StagingCleanup::KIND] ?? null),
            // the rows whose values do not fit the typed columns: ids, columns and reasons, never a value (UnfitCells)
            'unfit' => static::listsUnfitRows($storage) ? UnfitCells::summary($table) : null,
        ];
    }

    /**
     * Whether the rows of the table are projected to typed columns (the states from dual-write on): only then can a
     * value not fit its typed column.
     */
    private static function listsUnfitRows(?TableStorage $storage): bool
    {
        if ($storage === null) {
            return false;
        }
        return in_array($storage->state(), [
            \Exceedone\Exment\Enums\StorageState::DUALWRITE,
            \Exceedone\Exment\Enums\StorageState::BACKFILLING,
            \Exceedone\Exment\Enums\StorageState::VERIFYING,
            \Exceedone\Exment\Enums\StorageState::AWAITING_CONFIRMATION,
            \Exceedone\Exment\Enums\StorageState::PHYSICAL_READ,
        ], true);
    }

    /**
     * Whether the table reads physical because it was created so (PhysicalTableInitializer: initializing -> physical_read),
     * not because it was converted (awaiting_confirmation -> physical_read by the cutover). The last step into
     * physical_read of the history says it; no history: not known, false.
     */
    public static function createdPhysical(int $tableId): bool
    {
        if (!DB::connection()->getSchemaBuilder()->hasTable('custom_table_storage_transitions')) {
            return false;
        }
        $from = DB::table('custom_table_storage_transitions')->where('custom_table_id', $tableId)
            ->where('to_state', \Exceedone\Exment\Enums\StorageState::PHYSICAL_READ)
            ->whereColumn('from_state', '<>', 'to_state')
            ->orderByDesc('id')->value('from_state');
        return $from === \Exceedone\Exment\Enums\StorageState::INITIALIZING;
    }

    /**
     * Whether the table came back to provisioned by a cancel (from a dual-write state) at this generation and the staging
     * cleanup of the generation has not completed: the typed columns of the rows written during dual-write still hold
     * values, and deprovision refuses until the cleanup emptied them. From the history alone (no scan of the table); a
     * table that never dual-wrote needs no cleanup. No history: false (the server still refuses a column with values).
     *
     * @param array<string, mixed>|null $cleanupRun the cleanup run of the generation, as in the status
     */
    public static function cleanupNeeded(int $tableId, int $generation, ?array $cleanupRun): bool
    {
        if ($cleanupRun !== null && $cleanupRun['status'] === StorageRunRepository::STATUS_COMPLETED) {
            return false;
        }
        if (!DB::connection()->getSchemaBuilder()->hasTable('custom_table_storage_transitions')) {
            return false;
        }
        return DB::table('custom_table_storage_transitions')->where('custom_table_id', $tableId)
            ->where('to_state', \Exceedone\Exment\Enums\StorageState::PROVISIONED)
            ->where('to_generation', $generation)
            ->whereIn('from_state', \Exceedone\Exment\Enums\StorageState::dualWriteStates())
            ->exists();
    }

    /**
     * The state for the page: the stored state, except that a state whose queued work is finished says so (the
     * backfill run completed with nothing pending: backfilled; the verification passed: verified). The state itself
     * changes only on the next action of the administrator.
     *
     * @param array<string, array<string, mixed>> $runs
     */
    public static function displayState(?string $state, array $runs): ?string
    {
        $done = function (string $kind) use ($runs) {
            $run = $runs[$kind] ?? null;
            return $run !== null && $run['status'] === StorageRunRepository::STATUS_COMPLETED && intval($run['pending']) === 0;
        };
        if ($state === \Exceedone\Exment\Enums\StorageState::BACKFILLING && $done(StorageRunRepository::KIND_BACKFILL)) {
            return 'backfilled';
        }
        if ($state === \Exceedone\Exment\Enums\StorageState::VERIFYING && $done(StorageRunRepository::KIND_VERIFY)
            && ($runs[StorageRunRepository::KIND_VERIFY]['result'] ?? null) === StorageRunRepository::RESULT_PASSED) {
            return 'verified';
        }
        return $state;
    }

    private function storage(CustomTable $table): ?TableStorage
    {
        if (!TableStorage::installed()) {
            return null;
        }
        try {
            return TableStorage::fresh($table);
        } catch (\InvalidArgumentException $ex) {
            return null;
        }
    }

    /** @return array<int, array<string, mixed>> the last transitions (no attestation text shown here) */
    private function transitions(int $tableId): array
    {
        if (!DB::connection()->getSchemaBuilder()->hasTable('custom_table_storage_transitions')) {
            return [];
        }
        return DB::table('custom_table_storage_transitions')->where('custom_table_id', $tableId)
            ->orderByDesc('id')->limit(20)
            ->get(['from_state', 'to_state', 'from_generation', 'to_generation', 'actor_user_id', 'created_at', 'attestation'])
            ->map(function ($r) {
                // of the details only the operation and its step (codes), for the rows that do not change the state
                $details = json_decode(strval($r->attestation ?? ''), true);
                $row = (array)$r;
                unset($row['attestation']);
                $row['operation'] = is_array($details) && is_string($details['operation'] ?? null) ? $details['operation'] : null;
                $row['step'] = is_array($details) && is_string($details['step'] ?? null) ? $details['step'] : null;
                return $row;
            })->all();
    }

    /**
     * What is told before a conversion begins (the keys storage_conversion.before_...): the programs that began before
     * the conversion was switched on (StorageWriteGate::skipsGate) and SQL written by hand always, the
     * databases where the locks between a conversion and the saves do not reach everybody only there.
     *
     * @return array<int, string>
     */
    public static function beforeYouBegin(): array
    {
        $lines = ['workers', 'sql'];
        try {
            if (PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
                $lines[] = 'sqlsrv';
            } elseif (strtoupper(strval(\Illuminate\Support\Facades\DB::selectOne("show variables like 'wsrep_on'")->Value ?? '')) === 'ON') {
                $lines[] = 'galera';
            }
        } catch (\Throwable $e) {
            // a notice only: never in the way of the page
        }
        return $lines;
    }
}
