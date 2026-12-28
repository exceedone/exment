<?php

namespace Exceedone\Exment\Jobs;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Exceptions\StorageStepWaitedException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\ConversionSwitch;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StagingCleanup;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\StorageBackfill;
use Exceedone\Exment\Services\Storage\StorageJobFailure;
use Exceedone\Exment\Services\Storage\StorageJobProgress;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageRunner;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\TableStorage;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Queued execution of one storage conversion operation of one table (Stage B block 5):
 * provision, backfill, verify or staging cleanup. It only invokes the storage services.
 *
 * - Reloads everything: the worker's request-session cache is dropped, the table and its
 *   storage row are read fresh; a job whose generation differs from the table's is stale and
 *   does nothing (an older queued job never acts on a newer conversion).
 * - Bounded work: up to BATCHES_PER_JOB batches of BATCH_SIZE rows, then the job re-dispatches
 *   itself while the run is still running (idle backfill - only conflicting hot rows left - is
 *   re-dispatched with a delay). Progress lives in the run row (durable checkpoint), never in
 *   the job.
 * - Duplicate delivery / retries: unique per table, operation and generation until processing
 *   starts; a duplicate that runs anyway is harmless - batches of a run are serialized by the
 *   run row lock and every batch is one transaction (an interrupted batch is redone from the
 *   unchanged checkpoint). Provisioning is idempotent. No job performs a state transition
 *   other than provisioning's json -> provisioned (itself idempotent); every other transition
 *   is an explicit administrative action - except the end of the two physical-only runs the administrator started
 *   (shadow_cleanup: cleaning -> cleaned, rehydrate: rehydrating -> physical_read), taken when the run passed; a run
 *   that failed leaves the table in its state, with the reason on the run.
 * - Failures: recorded on the run as an error class/code only (a database message can carry
 *   values, so it is never stored); an unavailable conversion or a refused precondition fails
 *   the job without retry. Every failed step is also kept in the storage history of the table
 *   (StorageJobFailure), so the conversion page says it failed, why, and offers to run it again.
 * - A worker keeps the configuration it was started with: the server switch
 *   (EXMENT_STORAGE_CONVERSION_ENABLED) the page saw is carried in the job, and a worker that still
 *   has it off fails with "restart the queue workers" instead of a bare "not available".
 * - Its own queue (config exment.storage_queue, default "exment-storage"; StorageJobProgress::queueName()), so a
 *   step does not wait behind the notification jobs of the default queue. A worker must listen to it
 *   (php artisan queue:work --queue=exment-storage,default); the page says so when no worker takes a step.
 *   Where a step is (queued, started, finished) is kept for the page (StorageJobProgress).
 * - A worker stopped in the middle of a step (killed, restarted) leaves the job reserved until retry_after of the
 *   connection; the page then offers to queue the step again. That is safe: every step continues from the
 *   database (provision from the live schema, each ADD COLUMN re-checked; a batch from its checkpoint under the
 *   run row lock), so a step that runs twice, or at the same time as the old delivery, does nothing twice.
 *   On top of that each queued job carries a delivery token ($delivery), and the newest token of the table is kept
 *   with its progress (StorageJobProgress): an old delivery that a worker picks up again after retry_after, or a
 *   process that was paused and goes on, sees that it was replaced and stops - before it starts, before each batch,
 *   and before it queues a next part - without touching anything. (A lost cache entry only loses this early stop;
 *   the database locks above still keep the work single.)
 * Requires a cache store with atomic locks for the uniqueness (operational prerequisite).
 */
class StorageConversionJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use JobTrait;

    public const OP_PROVISION = 'provision';
    public const OP_BACKFILL = 'backfill';
    public const OP_VERIFY = 'verify';
    public const OP_CLEANUP = 'cleanup';
    public const OP_INDEX = 'index';
    /** physical-only: take the JSON copy of the single-valued columns out of the rows (state cleaning, StorageCleanup) */
    public const OP_SHADOW_CLEANUP = 'shadow_cleanup';
    /** physical-only: write the JSON copy back into the rows (state rehydrating, StorageRehydrate) */
    public const OP_REHYDRATE = 'rehydrate';

    /** The steps back to JSON: they run while the conversion is unavailable too (ISS00064 H-08). */
    public const STEPS_BACK = [self::OP_CLEANUP, self::OP_REHYDRATE];

    public const BATCH_SIZE = 1000;
    public const BATCHES_PER_JOB = 20;
    public const IDLE_DELAY_SECONDS = 60;
    /** Seconds a job waits for a long process that writes to the table; then it is queued again (retry_after is often 90) */
    private const WAIT_IN_A_JOB = 20.0;
    private const WAIT_DELAY_SECONDS = 5;

    /** @var int */
    public $tableId;
    /** @var string */
    public $operation;
    /** @var int */
    public $generation;

    /** @var bool|null the server switch of the process that dispatched the step (null: an older job) */
    public $serverSwitch;

    /** @var string|null this delivery of the step; a newer one of the table replaces it (null: an older job) */
    public $delivery;

    /** @var int|null since when the step waits for a long process that writes to the table */
    public $waitingSince = null;

    /** @var int seconds the uniqueness lock is kept if the job is never processed */
    public $uniqueFor = 3600;

    public function __construct(int $tableId, string $operation, int $generation, ?bool $serverSwitch = null, ?string $delivery = null, ?int $waitingSince = null)
    {
        $this->waitingSince = $waitingSince;
        $this->tableId = $tableId;
        $this->operation = $operation;
        $this->generation = $generation;
        $this->delivery = $delivery;
        // made in the process that dispatches it (the page): its server switch, read from its .env
        $this->serverSwitch = $serverSwitch ?? ConversionSwitch::serverEnabled();
        $this->timeout = 600;
        $this->onQueue(StorageJobProgress::queueName());
    }

    /**
     * Queue a step (or its next part): the page follows it (StorageJobProgress) - recorded before the dispatch,
     * because on the sync driver the job runs (and finishes) inside dispatch().
     */
    public static function enqueue(int $tableId, string $operation, int $generation, ?bool $serverSwitch = null, int $delaySeconds = 0, ?int $waitingSince = null): void
    {
        $delivery = \Illuminate\Support\Str::random(20);
        StorageJobProgress::queued($tableId, $operation, $delaySeconds, $delivery);
        $pending = static::dispatch($tableId, $operation, $generation, $serverSwitch, $delivery, $waitingSince);
        if ($delaySeconds > 0) {
            $pending->delay(now()->addSeconds($delaySeconds));
        }
    }

    public function uniqueId(): string
    {
        return "exment_storage_conversion_{$this->tableId}_{$this->operation}_{$this->generation}";
    }

    public function handle(): void
    {
        TableStorage::waitingAtMost(self::WAIT_IN_A_JOB, fn () => $this->step());
    }

    private function step(): void
    {
        $this->resetRequestSessionOnWorker();
        if ($this->superseded()) {
            return; // replaced by a newer delivery ("queue the job again"): it is the one that runs
        }
        StorageJobProgress::started($this->tableId, $this->operation, $this->delivery);
        try {
            if (!in_array($this->operation, self::STEPS_BACK, true) && !app(ConversionAvailability::class)->isAvailable()) {
                // the page saw the server switch on, this worker has it off: it was started before .env changed
                $reason = ($this->serverSwitch === true && !ConversionSwitch::serverEnabled())
                    ? StorageJobFailure::REASON_WORKER_RESTART : StorageJobFailure::REASON_UNAVAILABLE;
                throw new StorageConversionException('conversion is not available', ['reason' => $reason]);
            }
            $table = CustomTable::getEloquent($this->tableId);
            if (!$table) {
                return;
            }
            $storage = TableStorage::fresh($table);
            if ($storage->generation() !== $this->generation) {
                return; // stale job
            }

            if ($this->operation === self::OP_PROVISION) {
                app(PhysicalSchemaManager::class)->provision($table);
                return;
            }
            if ($this->operation === self::OP_INDEX) {
                if ($storage->state() !== StorageState::PHYSICAL_READ) {
                    return; // automatic indexes only on a table reading physical
                }
                // at most one index per job; the next one in a new job
                $result = app(StorageAutoIndexer::class)->runOnce($table);
                if ($result['outcome'] === 'created' && $result['remaining'] > 0 && !$this->superseded()) {
                    static::enqueue($this->tableId, $this->operation, $this->generation, $this->serverSwitch);
                }
                if ($result['outcome'] === 'failed') {
                    // the page says so and offers to run it again; no job after this one
                    StorageJobFailure::record($this->tableId, $this->operation, StorageJobFailure::REASON_ERROR, strval($result['reason']));
                }
                return;
            }

            $runner = $this->runner();
            if (!in_array($storage->state(), $this->allowedStates(), true)) {
                return; // the conversion moved on; nothing to do
            }
            // before each batch: still this delivery (otherwise stop; the newer one goes on), and a sign of life for the page
            $status = $runner->run($table, self::BATCH_SIZE, self::BATCHES_PER_JOB, function () {
                if ($this->superseded()) {
                    return false;
                }
                StorageJobProgress::beat($this->tableId, $this->delivery);
                return true;
            });
            if (($status['status'] ?? null) === StorageRunRepository::STATUS_RUNNING && !$this->superseded()) {
                static::enqueue($this->tableId, $this->operation, $this->generation, $this->serverSwitch, ($status['idle'] ?? false) ? self::IDLE_DELAY_SECONDS : 0);
            }
            // the physical-only runs end their step when they passed (a failed run leaves the state as it is)
            if (($status['status'] ?? null) === StorageRunRepository::STATUS_COMPLETED && ($status['result'] ?? null) === StorageRunRepository::RESULT_PASSED) {
                if ($this->operation === self::OP_SHADOW_CLEANUP) {
                    app(\Exceedone\Exment\Services\Storage\StorageTransitions::class)->finishCleanup($table);
                    \Exceedone\Exment\Services\Storage\LateRows::lookDue(5.0);
                } elseif ($this->operation === self::OP_REHYDRATE) {
                    app(\Exceedone\Exment\Services\Storage\StorageTransitions::class)->finishRehydrate($table);
                    // the next step back asks for a verification of what was written (or for the JSON to be accepted as it is)
                    if (app(ConversionAvailability::class)->isAvailable() && !$this->superseded()) {
                        static::enqueue($this->tableId, self::OP_VERIFY, $this->generation, $this->serverSwitch);
                    }
                }
            }
        } catch (StorageStepWaitedException $ex) {
            $since = $this->waitingSince ?? time();
            if (time() - $since < TableStorage::waitSeconds()) {
                // the worker is free in between, and the step goes on where it is
                static::enqueue($this->tableId, $this->operation, $this->generation, $this->serverSwitch, self::WAIT_DELAY_SECONDS, $since);
                return;
            }
            StorageJobFailure::record($this->tableId, $this->operation, StorageJobFailure::REASON_REFUSED, get_class($ex));
            $this->fail($ex);
        } catch (StorageConversionException $ex) {
            $this->recordError($ex);
            $reason = strval($ex->details()['reason'] ?? StorageJobFailure::REASON_REFUSED);
            StorageJobFailure::record($this->tableId, $this->operation, $reason, get_class($ex));
            $this->fail($ex);
        } catch (\Throwable $ex) {
            $this->recordError($ex);
            throw $ex;
        } finally {
            // a next part queued above is what the page follows from now (finished() leaves it alone)
            StorageJobProgress::finished($this->tableId, $this->operation, $this->delivery);
        }
    }

    /**
     * Whether a newer delivery of the table replaced this one (StorageJobProgress::isSuperseded()): read each time.
     *
     * @phpstan-impure
     */
    private function superseded(): bool
    {
        if (!StorageJobProgress::isSuperseded($this->tableId, $this->delivery)) {
            return false;
        }
        \Illuminate\Support\Facades\Log::info('storage: a replaced delivery of a conversion step stopped', ['table_id' => $this->tableId, 'operation' => $this->operation]);
        return true;
    }

    /**
     * The job failed for good (its tries used up, a timeout, an error): kept in the storage history of the
     * table so the page shows it. A refusal (StorageConversionException) was kept by handle() already.
     */
    public function failed(?\Throwable $ex = null): void
    {
        if ($ex instanceof StorageConversionException) {
            return;
        }
        StorageJobFailure::record($this->tableId, $this->operation, StorageJobFailure::REASON_ERROR, $ex ? get_class($ex) : null);
    }

    private function runner(): StorageRunner
    {
        switch ($this->operation) {
            case self::OP_BACKFILL:
                return app(StorageBackfill::class);
            case self::OP_VERIFY:
                return app(StorageVerifier::class);
            case self::OP_CLEANUP:
                return app(StagingCleanup::class);
            case self::OP_SHADOW_CLEANUP:
                return app(\Exceedone\Exment\Services\Storage\StorageCleanup::class);
            case self::OP_REHYDRATE:
                return app(\Exceedone\Exment\Services\Storage\StorageRehydrate::class);
        }
        throw new StorageConversionException("unknown storage operation {$this->operation}", []);
    }

    /** @return array<int, string> */
    private function allowedStates(): array
    {
        switch ($this->operation) {
            case self::OP_BACKFILL:
                return [StorageState::BACKFILLING];
            case self::OP_VERIFY:
                return [StorageState::VERIFYING, StorageState::PHYSICAL_READ];
            case self::OP_CLEANUP:
                return [StorageState::PROVISIONED];
            case self::OP_SHADOW_CLEANUP:
                return [StorageState::CLEANING];
            case self::OP_REHYDRATE:
                return [StorageState::REHYDRATING];
        }
        return [];
    }

    /** The error class and code on the running run - never the message (it may carry values). */
    private function recordError(\Throwable $ex): void
    {
        $kind = [self::OP_BACKFILL => StorageRunRepository::KIND_BACKFILL, self::OP_VERIFY => StorageRunRepository::KIND_VERIFY, self::OP_CLEANUP => StagingCleanup::KIND,
            self::OP_INDEX => StorageAutoIndexer::KIND, self::OP_SHADOW_CLEANUP => \Exceedone\Exment\Services\Storage\StorageCleanup::KIND,
            self::OP_REHYDRATE => \Exceedone\Exment\Services\Storage\StorageRehydrate::KIND][$this->operation] ?? null;
        if ($kind === null) {
            return;
        }
        try {
            $run = StorageRunRepository::running($this->tableId, $kind, $this->generation);
            if ($run) {
                StorageRunRepository::update((int)$run->id, ['error' => substr(get_class($ex) . ' ' . (string)$ex->getCode(), 0, 1000)]);
            }
        } catch (\Throwable $ignored) {
            // recording the error must not hide the error itself
        }
    }
}
