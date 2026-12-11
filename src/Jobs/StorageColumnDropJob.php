<?php

namespace Exceedone\Exment\Jobs;

use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageAudit;
use Exceedone\Exment\Services\Storage\TableStorage;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Drops the typed column (pcol_<suuid>) of a column that was deleted (or switched to multi-valued) on a table that
 * reads physical, after the response was sent.
 *
 * Why a job: the DROP needs the metadata lock of the value table. While a long query or an open transaction holds the
 * table, the DROP waits and every query behind it waits too (measured on the staging RDS: 13 s). In a request that
 * stops a page; in a job nobody waits for it, and a wait that ends (DdlLockTimeout: 1 s x 8 tries by default) is tried again
 * later ($backoff) instead of failing the user's action.
 *
 * Safe to run late or twice (PhysicalColumnLifecycle: the metadata row is deleted FIRST, so no writer projects the
 * column any more; a typed column that is still there is an unreferenced orphan, never read):
 *  - the column is dropped only while no column owns it (a column switched to multi-valued and back to
 *    single-valued before the job ran owns the same name again: it is kept; dropColumnDdl refuses a generated one);
 *  - only a table that still reads physical is touched (a table that went back to JSON had its typed columns emptied
 *    or dropped by the conversion's own steps);
 *  - what a job does not reach (the queue is not running) stays an orphan that "reconcile" of the storage_conversion
 *    screen removes.
 * With QUEUE_CONNECTION=sync the job runs inside the request, as the DROP did before.
 */
class StorageColumnDropJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use JobTrait;

    /** @var int */
    public $tableId;
    /** @var string */
    public $suuid;
    /** @var int */
    public $generation;

    /** @var int seconds the uniqueness lock is kept if the job is never processed */
    public $uniqueFor = 3600;

    public function __construct(int $tableId, string $suuid, int $generation)
    {
        $this->tableId = $tableId;
        $this->suuid = $suuid;
        $this->generation = $generation;
        // not declared as properties: JobTrait declares them, and a class cannot give a trait property another value.
        // One DDL try already waits DdlLockTimeout seconds; the tries are spread over minutes (backoff()).
        $this->tries = 5;
        $this->timeout = 300;
        // the queue of the storage jobs (config exment.storage_queue), not behind the notification jobs
        $this->onQueue(\Exceedone\Exment\Services\Storage\StorageJobProgress::queueName());
    }

    /** @return array<int, int> seconds before the second, third... try of a table that stayed busy */
    public function backoff(): array
    {
        return [30, 120, 300, 600];
    }

    public function uniqueId(): string
    {
        return "exment_storage_column_drop_{$this->tableId}_{$this->suuid}";
    }

    public function handle(): void
    {
        $this->resetRequestSessionOnWorker();

        $table = CustomTable::getEloquent($this->tableId);
        if (!$table) {
            return;
        }
        $storage = TableStorage::fresh($table);
        if ($storage->state() !== StorageState::PHYSICAL_READ || $storage->mode() !== StorageMode::PHYSICAL) {
            return; // the table is not reading physical any more: nothing of this column is left to drop here
        }
        // the generation is not compared: it changes with every transition; the owner test below is what protects a column.
        // Read from the database, not from the request's cache (which can still hold the column that was just deleted).
        $owner = CustomColumn::where('custom_table_id', $this->tableId)->where('suuid', $this->suuid)->first();
        if ($owner && !$owner->isMultipleEnabled()) {
            return; // a column owns the typed column again (switched back to single-valued before this job ran)
        }
        app(PhysicalSchemaManager::class)->dropColumnDdl($table, $this->suuid);
    }

    /** All the tries failed: the typed column stays an orphan (never read); the audit tells, "reconcile" removes it. */
    public function failed(\Throwable $ex): void
    {
        try {
            StorageAudit::record($this->tableId, StorageState::PHYSICAL_READ, StorageState::PHYSICAL_READ, $this->generation, $this->generation,
                ['operation' => 'column_drop_failed', 'column' => PhysicalNaming::STAGING_PREFIX . $this->suuid, 'error' => get_class($ex)]);
        } catch (\Throwable $ignored) {
            // recording must not hide the failure
        }
    }
}
