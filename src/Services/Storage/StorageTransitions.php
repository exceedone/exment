<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

/**
 * Coordinator of the storage state transitions (02 §15.7, §15.14). The storage_conversion screen
 * (StorageConversionController) and its jobs call it. While ConversionAvailability is unavailable (the
 * production binding, UnavailableConversion) the steps forward are refused; the steps back to JSON
 * (cancel, rollback) are not, so a table can always be brought back (ISS00064 H-08).
 *
 *   provisioned --startDualWrite (gen+1)--> dualwrite
 *   dualwrite   --startBackfill(attestation)--> backfilling
 *   backfilling --startVerification (backfill run completed, nothing pending)--> verifying
 *   verifying   --awaitConfirmation (verification passed)--> awaiting_confirmation
 *   dualwrite | backfilling | verifying | awaiting_confirmation --cancel (gen+1)--> provisioned
 *   awaiting_confirmation --cutover (gen+1)--> physical_read;  physical_read --rollback (gen+1)--> dualwrite
 * The JSON copy of the single-valued columns (physical-only storage; explicit actions only, exment:storage-clean):
 *   physical_read --startCleanup (gen+1)--> cleaning --finishCleanup (the cleanup run passed)--> cleaned
 *   cleaning | cleaned --startRehydrate (gen+1)--> rehydrating --finishRehydrate (the rehydrate run passed)--> physical_read
 *   rehydrating --resumeCleanup (gen+1)--> cleaning
 * Not here: the staging cleanup (StagingCleanup), the return to json (PhysicalSchemaManager::deprovision), the
 * indexes (StorageAutoIndexer).
 *
 * Each transition: one transaction, EXCLUSIVE lock of the table's custom_tables row
 * (TableStorage::lockedForTransition - waits for every participating write holding the shared
 * lock), validation on the locked values, compare-and-set UPDATE, audit row; metadata caches
 * cleared after commit. The generation changes exactly when the write target changes
 * (start / stop of dual-write); runs of an older generation become stale.
 */
class StorageTransitions
{
    /** @var ConversionAvailability */
    private $availability;
    /** @var PhysicalSchemaManager */
    private $schema;

    public function __construct(ConversionAvailability $availability, PhysicalSchemaManager $schema)
    {
        $this->availability = $availability;
        $this->schema = $schema;
    }

    /** provisioned -> dualwrite: every participating write after this commit dual-writes. */
    public function startDualWrite(CustomTable $table, ?int $actorUserId = null): TableStorage
    {
        $this->assertAvailable();
        DriverSupport::require(DriverSupport::DUAL_WRITE_TRANSITION);
        $eligibility = ConversionEligibility::check($table, $plan = $this->schema->plan($table));
        if (!$eligibility->isEligible()) {
            throw new StorageConversionException('table is not eligible', ['blockers' => $eligibility->blockers()]);
        }
        if (!empty($plan->toAdd()) || ($plan->valueOriginal()['action'] ?? null) !== 'exists') {
            throw new StorageConversionException('physical schema is not fully provisioned', ['missing' => array_merge(
                array_map(function ($e) {
                    return $e['staging_column'];
                }, $plan->toAdd()),
                ($plan->valueOriginal()['action'] ?? null) === 'exists' ? [] : [PhysicalNaming::VALUE_ORIGINAL]
            )]);
        }
        // from the preparation on every write takes the lock, also in a process that began while the conversion was off
        TableStorage::waitForReaders((int)$table->id);
        // a conversion cancelled and not cleaned up leaves the values of then in the typed columns, and a record may have been
        // emptied since: the JSON is right there. Not when the table has records of a later number: these settings are older
        $storage = TableStorage::fresh($table);
        if (TableStorage::recordedGeneration($storage->tableId()) > $storage->generation()
            || !StorageConversionStatus::cleanupNeeded($storage->tableId(), $storage->generation(), null)) {
            CopiedRows::assertJsonHasTheValues($table);
        }
        return $this->transition($table, [StorageState::PROVISIONED], StorageMode::JSON, StorageState::DUALWRITE, StorageMode::JSON, true, $actorUserId, null, function (TableStorage $locked) {
            if (StorageRunRepository::running($locked->tableId(), StagingCleanup::KIND, $locked->generation())) {
                throw new StorageConversionException('dual-write refused: a staging cleanup of this generation is running', []);
            }
        });
    }

    /**
     * dualwrite -> backfilling, on the operator's drain attestation made after dual-write started.
     */
    public function startBackfill(CustomTable $table, DrainAttestation $attestation, ?int $actorUserId = null): TableStorage
    {
        $this->assertAvailable();
        DriverSupport::require(DriverSupport::BACKFILL);
        $attestation->assertComplete();
        // a write that knows the table as JSON only is not seen by the run once its row was copied
        TableStorage::waitForReaders((int)$table->id);
        LateRows::lookBeforeTypedAreLost($table);
        return $this->transition($table, [StorageState::DUALWRITE], StorageMode::JSON, StorageState::BACKFILLING, StorageMode::JSON, false, $actorUserId, ['drain' => $attestation->toArray()], function (TableStorage $locked) use ($attestation) {
            $since = DB::table('custom_table_storage_transitions')
                ->where('custom_table_id', $locked->tableId())
                ->where('to_state', StorageState::DUALWRITE)
                ->where('to_generation', $locked->generation())
                ->orderByDesc('id')->value('created_at');
            if ($since === null) {
                throw new StorageConversionException('no recorded start of dual-write for the current generation', []);
            }
            if ($attestation->attestedAt() <= new \DateTimeImmutable((string)$since)) {
                throw new StorageConversionException('the drain attestation predates the start of dual-write; it cannot cover writers of the previous generation', []);
            }
        });
    }

    /** backfilling -> verifying: the backfill run of this generation completed with nothing pending. */
    public function startVerification(CustomTable $table, ?int $actorUserId = null): TableStorage
    {
        $this->assertAvailable();
        return $this->transition($table, [StorageState::BACKFILLING], StorageMode::JSON, StorageState::VERIFYING, StorageMode::JSON, false, $actorUserId, null, function (TableStorage $locked) {
            $run = StorageRunRepository::latest($locked->tableId(), StorageRunRepository::KIND_BACKFILL, $locked->generation());
            if (!$run || $run->status !== StorageRunRepository::STATUS_COMPLETED || StorageRunRepository::pendingCount((int)$run->id) > 0) {
                throw new StorageConversionException('backfill of the current generation is not complete', []);
            }
        });
    }

    /**
     * verifying -> awaiting_confirmation: a verification run of this generation, started after
     * the backfill completed, passed with no mismatch. Backfill completion alone never suffices.
     */
    public function awaitConfirmation(CustomTable $table, ?int $actorUserId = null): TableStorage
    {
        $this->assertAvailable();
        return $this->transition($table, [StorageState::VERIFYING], StorageMode::JSON, StorageState::AWAITING_CONFIRMATION, StorageMode::JSON, false, $actorUserId, null, function (TableStorage $locked) {
            $run = StorageRunRepository::latest($locked->tableId(), StorageRunRepository::KIND_VERIFY, $locked->generation());
            if (!$run || $run->status !== StorageRunRepository::STATUS_COMPLETED || $run->result !== StorageRunRepository::RESULT_PASSED) {
                throw new StorageConversionException('no passed verification of the current generation', []);
            }
        });
    }

    /**
     * Stop dual-write: back to provisioned (gen+1). Typed data stays; JSON is still complete.
     * A step back to JSON: allowed while the conversion is unavailable too (a restore is refused
     * until every table is JSON again, ISS00064 H-08).
     */
    public function cancel(CustomTable $table, ?int $actorUserId = null): TableStorage
    {
        TableStorage::waitForReaders((int)$table->id);
        LateRows::lookBeforeTypedAreLost($table);
        return $this->transition($table, StorageState::dualWriteStates(), StorageMode::JSON, StorageState::PROVISIONED, StorageMode::JSON, true, $actorUserId, null);
    }

    /**
     * awaiting_confirmation -> physical_read (storage_mode physical, gen+1): typed columns become
     * the read source of the routed query purposes and of the public value; writes keep the
     * complete JSON shadow. Every prerequisite is re-checked under the exclusive lock:
     *  - the backfill run of the current generation completed, nothing pending;
     *  - the verification run of the current generation passed, nothing pending, started after
     *    the backfill finished, and is the run whose L5 report was confirmed;
     *  - the physical schema is complete and unchanged (no column to add, value_original present,
     *    no blocker);
     *  - the System Administrator's confirmation matches run, generation and report version and
     *    was made after the verification finished;
     *  - the operator attests, after the verification finished, that raw writers stay excluded
     *    (attestation is an operational prerequisite, not technical enforcement).
     */
    public function cutover(CustomTable $table, CutoverConfirmation $confirmation, DrainAttestation $rawWriterExclusion, ?int $actorUserId = null): TableStorage
    {
        $this->assertAvailable();
        DriverSupport::require(DriverSupport::VERIFY);
        $rawWriterExclusion->assertComplete();
        // the rows themselves, not only the runs; before the lock: a row written from now on is written to both
        CopiedRows::assertCopied($table);
        $next = $this->transition($table, [StorageState::AWAITING_CONFIRMATION], StorageMode::JSON, StorageState::PHYSICAL_READ, StorageMode::PHYSICAL, true, $actorUserId,
            ['raw_writer_exclusion' => $rawWriterExclusion->toArray(), 'confirmation' => $confirmation->toArray()],
            function (TableStorage $locked) use ($table, $confirmation, $rawWriterExclusion) {
                $generation = $locked->generation();
                $backfill = StorageRunRepository::latest($locked->tableId(), StorageRunRepository::KIND_BACKFILL, $generation);
                if (!$backfill || $backfill->status !== StorageRunRepository::STATUS_COMPLETED || StorageRunRepository::pendingCount((int)$backfill->id) > 0) {
                    throw new StorageConversionException('cutover refused: backfill of the current generation is not complete', []);
                }
                $verify = StorageRunRepository::latest($locked->tableId(), StorageRunRepository::KIND_VERIFY, $generation);
                if (!$verify || $verify->status !== StorageRunRepository::STATUS_COMPLETED || $verify->result !== StorageRunRepository::RESULT_PASSED
                    || StorageRunRepository::pendingCount((int)$verify->id) > 0) {
                    throw new StorageConversionException('cutover refused: no passed verification of the current generation', []);
                }
                if ((string)$verify->started_at < (string)$backfill->finished_at) {
                    throw new StorageConversionException('cutover refused: the verification started before the backfill finished', []);
                }
                $confirmation->assertMatches(StorageL5Report::fromRun($verify), $generation);
                $verified = new \DateTimeImmutable((string)$verify->finished_at);
                if ($confirmation->confirmedAt() <= $verified || $rawWriterExclusion->attestedAt() <= $verified) {
                    throw new StorageConversionException('cutover refused: confirmation and attestation must follow the verification', []);
                }
                $plan = $this->schema->plan($table);
                if (!$plan->isProvisionable() || !empty($plan->toAdd()) || ($plan->valueOriginal()['action'] ?? null) !== 'exists') {
                    throw new StorageConversionException('cutover refused: physical schema incomplete or blocked', ['blockers' => $plan->blockers()]);
                }
            });
        // the queries now read the typed columns the backfill filled: fresh statistics for the optimizer, after the
        // switch committed (ANALYZE commits implicitly). Only a help: a failure is logged, the cutover stands.
        StorageStatistics::refresh($table, 'cutover');
        return $next;
    }

    /**
     * Fast rollback: physical_read -> dualwrite (storage_mode json, gen+1). Reads return to the
     * JSON shadow; writes keep projecting; typed columns and value_original are kept (never
     * dropped here). Conditions (02 §15.7 "Quay lại ngay"), under the exclusive lock:
     *  1. no cleanup ever started (state physical_read; cleanup is not implemented);
     *  2. every write since cutover kept the shadow - participating writes do by protocol; raw
     *     writers: the operator's attestation;
     *  3. no schema change JSON cannot represent (column changes are refused in this state;
     *     restore is refused) - the physical schema must still be complete;
     *  4. reconciliation: a passed verification run of the current (physical) generation with
     *     nothing pending, OR the explicit acceptance that the JSON shadow is the source
     *     ($acceptJsonAsSource, recorded).
     * In-flight writes finish under the previous state (the exclusive lock waits for them); runs
     * of the physical generation become stale.
     */
    public function rollback(CustomTable $table, DrainAttestation $rawWriterExclusion, bool $acceptJsonAsSource, ?int $actorUserId = null): TableStorage
    {
        // allowed while the conversion is unavailable too: a step back to JSON, which a restore needs
        // (ISS00064 H-08). The attestation of the raw writers is still required.
        $rawWriterExclusion->assertComplete();
        $back = $this->transition($table, [StorageState::PHYSICAL_READ], StorageMode::PHYSICAL, StorageState::DUALWRITE, StorageMode::JSON, true, $actorUserId,
            ['raw_writer_exclusion' => $rawWriterExclusion->toArray(), 'accept_json_as_source' => $acceptJsonAsSource],
            function (TableStorage $locked) use ($table, $acceptJsonAsSource) {
                if (!$acceptJsonAsSource) {
                    $verify = StorageRunRepository::latest($locked->tableId(), StorageRunRepository::KIND_VERIFY, $locked->generation());
                    if (!$verify || $verify->status !== StorageRunRepository::STATUS_COMPLETED || $verify->result !== StorageRunRepository::RESULT_PASSED
                        || StorageRunRepository::pendingCount((int)$verify->id) > 0) {
                        throw new StorageConversionException('rollback refused: no passed reconciliation of the current generation and JSON not accepted as source', []);
                    }
                }
                $plan = $this->schema->plan($table);
                if (!$plan->isProvisionable() || !empty($plan->toAdd()) || ($plan->valueOriginal()['action'] ?? null) !== 'exists') {
                    throw new StorageConversionException('rollback refused: physical schema changed', ['blockers' => $plan->blockers()]);
                }
            });
        // the index of the time of change is for the state that is left; a failure is logged (deprovision() tries again)
        app(StorageAutoIndexer::class)->ensureChangedTimeIndex($table);
        return $back;
    }

    /**
     * physical_read -> cleaning (gen+1): from now on writes keep no JSON copy of the single-valued columns, and the
     * cleanup run (StorageCleanup) takes the copy out of the rows written before. Under the exclusive lock:
     *  - MySQL or MariaDB (the copy is not taken out on SQL Server: not verified there);
     *  - a passed verification (StorageVerifier) of the current generation, nothing pending, made in physical_read
     *    (every row's JSON copy equals its typed columns; value_original holds what they cannot give back);
     *  - the physical schema complete (no column to add, value_original present);
     *  - no active plugin that uses the table without "storage_physical_only_ready" (PhysicalOnlyPlugins);
     *  - the operator's attestation that no writer outside Exment writes `value->` of the table.
     */
    public function startCleanup(CustomTable $table, DrainAttestation $rawWriterExclusion, ?int $actorUserId = null): TableStorage
    {
        $this->assertAvailable();
        static::assertCleanupDriver();
        $rawWriterExclusion->assertComplete();
        $notReady = PhysicalOnlyPlugins::notReady($table);
        if (count($notReady) > 0) {
            throw new StorageConversionException('cleanup refused: plugins use the table and have not declared ' . PhysicalOnlyPlugins::READY_KEY, ['plugins' => $notReady]);
        }
        TableStorage::waitForReaders((int)$table->id);
        return $this->transition($table, [StorageState::PHYSICAL_READ], StorageMode::PHYSICAL, StorageState::CLEANING, StorageMode::PHYSICAL, true, $actorUserId,
            ['raw_writer_exclusion' => $rawWriterExclusion->toArray(), 'operation' => 'cleanup_start'],
            function (TableStorage $locked) use ($table) {
                $verify = StorageRunRepository::latest($locked->tableId(), StorageRunRepository::KIND_VERIFY, $locked->generation());
                if (!$verify || $verify->status !== StorageRunRepository::STATUS_COMPLETED || $verify->result !== StorageRunRepository::RESULT_PASSED
                    || StorageRunRepository::pendingCount((int)$verify->id) > 0) {
                    throw new StorageConversionException('cleanup refused: no passed verification of the current generation (run the verification in physical_read first)', []);
                }
                $this->assertSchemaComplete($table, 'cleanup');
            });
    }

    /** cleaning -> cleaned: the cleanup run of this generation passed (every row without the copy, nothing pending). */
    public function finishCleanup(CustomTable $table, ?int $actorUserId = null): TableStorage
    {
        $cleaned = $this->transition($table, [StorageState::CLEANING], StorageMode::PHYSICAL, StorageState::CLEANED, StorageMode::PHYSICAL, false, $actorUserId,
            ['operation' => 'cleanup_finish'], function (TableStorage $locked) {
                $this->assertRunPassed($locked, StorageCleanup::KIND, 'cleanup');
            });
        app(StorageAutoIndexer::class)->ensureChangedTimeIndex($table);
        // the index columns made from the JSON that is gone are empty now: away with the ones nothing sorts by
        try {
            $this->schema->dropNeedlessIndexColumns($table);
        } catch (\Throwable $ex) {
            \Illuminate\Support\Facades\Log::info("storage: the empty index columns of table {$table->id} were left (" . $ex->getMessage() . '); exment:update takes them away');
        }
        // the index columns of the long texts were made from the JSON that is gone: from the typed columns now, to sort by.
        // A failure is logged and changes no answer (exment:storage-reindex makes them).
        app(StorageAutoIndexer::class)->ensureSearchIndexes($table);
        return $cleaned;
    }

    /**
     * cleaning | cleaned -> rehydrating (gen+1): from now on writes keep the whole JSON copy again, and the rehydrate run
     * (StorageRehydrate) writes it back into the rows without it. A step back to JSON: allowed while the conversion is
     * unavailable too (ISS00064 H-08). Refused, with nothing changed, when a row has another value in its JSON than in its
     * typed column (StorageRehydrate::notAgreeing). From cleaning it abandons the cleanup (the rows it reached get the copy back).
     */
    public function startRehydrate(CustomTable $table, ?int $actorUserId = null): TableStorage
    {
        // the index columns made from the typed columns: from the JSON again, first (a refusal leaves the table as it is)
        if (in_array(TableStorage::fresh($table)->state(), [StorageState::CLEANING, StorageState::CLEANED], true)) {
            // the run would stop at these rows, with the table between the two forms: said now, while nothing is changed
            $rows = StorageRehydrate::notAgreeing($table);
            if (count($rows) > 0) {
                throw new StorageConversionException(strval(exmtrans('storage_conversion.message_json_written_around', [
                    'rows' => implode(', ', array_map(fn ($id, $columns) => $id . ' (' . implode(', ', $columns) . ')', array_keys($rows), $rows)) . (count($rows) >= StorageRehydrate::LISTED_ROWS ? ', ...' : ''),
                    'command' => "php artisan exment:storage-clean {$table->table_name} --repair --take=typed --rows=" . implode(',', array_keys($rows)) . ' --dry-run',
                ])), []);
            }
            $this->schema->restoreIndexColumns($table);
        }
        return $this->transition($table, [StorageState::CLEANING, StorageState::CLEANED], StorageMode::PHYSICAL, StorageState::REHYDRATING, StorageMode::PHYSICAL, true, $actorUserId,
            ['operation' => 'rehydrate_start'], function (TableStorage $locked) use ($table) {
                $this->assertSchemaComplete($table, 'rehydrate');
            });
    }

    /**
     * rehydrating -> physical_read: the rehydrate run of this generation passed (every row has its whole JSON copy
     * again, equal to its typed columns). From there the rollback to JSON works as before (it asks for a verification
     * of the physical_read generation, or for the JSON to be accepted as the source).
     */
    public function finishRehydrate(CustomTable $table, ?int $actorUserId = null): TableStorage
    {
        return $this->transition($table, [StorageState::REHYDRATING], StorageMode::PHYSICAL, StorageState::PHYSICAL_READ, StorageMode::PHYSICAL, false, $actorUserId,
            ['operation' => 'rehydrate_finish'], function (TableStorage $locked) {
                $this->assertRunPassed($locked, StorageRehydrate::KIND, 'rehydrate');
            });
    }

    /** rehydrating -> cleaning (gen+1): the rehydrate is abandoned; the cleanup run takes the copy out again. */
    public function resumeCleanup(CustomTable $table, DrainAttestation $rawWriterExclusion, ?int $actorUserId = null): TableStorage
    {
        $this->assertAvailable();
        static::assertCleanupDriver();
        $rawWriterExclusion->assertComplete();
        $notReady = PhysicalOnlyPlugins::notReady($table);
        if (count($notReady) > 0) {
            throw new StorageConversionException('cleanup refused: plugins use the table and have not declared ' . PhysicalOnlyPlugins::READY_KEY, ['plugins' => $notReady]);
        }
        TableStorage::waitForReaders((int)$table->id);
        return $this->transition($table, [StorageState::REHYDRATING], StorageMode::PHYSICAL, StorageState::CLEANING, StorageMode::PHYSICAL, true, $actorUserId,
            ['raw_writer_exclusion' => $rawWriterExclusion->toArray(), 'operation' => 'cleanup_resume'], function (TableStorage $locked) use ($table) {
                $this->assertSchemaComplete($table, 'cleanup');
            });
    }

    /** The copy is taken out on MySQL and MariaDB only. */
    public static function assertCleanupDriver(): void
    {
        $family = PhysicalSchemaManager::driverFamily();
        if (!in_array($family, ['mysql', 'mariadb'], true)) {
            throw new StorageConversionException("cleanup refused: driver $family is not supported (MySQL and MariaDB only)", []);
        }
    }

    private function assertSchemaComplete(CustomTable $table, string $what): void
    {
        $plan = $this->schema->plan($table);
        if (!$plan->isProvisionable() || !empty($plan->toAdd()) || ($plan->valueOriginal()['action'] ?? null) !== 'exists') {
            throw new StorageConversionException("$what refused: physical schema incomplete or blocked", ['blockers' => $plan->blockers()]);
        }
    }

    private function assertRunPassed(TableStorage $locked, string $kind, string $what): void
    {
        $run = StorageRunRepository::latest($locked->tableId(), $kind, $locked->generation());
        if (!$run || $run->status !== StorageRunRepository::STATUS_COMPLETED || $run->result !== StorageRunRepository::RESULT_PASSED
            || StorageRunRepository::pendingCount((int)$run->id) > 0) {
            throw new StorageConversionException("$what of the current generation has not passed", ['run' => $run ? (int)$run->id : null]);
        }
    }

    /**
     * @param array<int, string> $from
     * @param array<string, mixed>|null $audit
     * @param \Closure|null $check (TableStorage $locked) extra validation under the lock
     */
    private function transition(CustomTable $table, array $from, string $fromMode, string $to, string $toMode, bool $bumpGeneration, ?int $actorUserId, ?array $audit, ?\Closure $check = null): TableStorage
    {
        if (\Exceedone\Exment\Services\BackupRestore\BackupRuns::restoringStatus() !== null) {
            throw new \Exceedone\Exment\Exceptions\StorageStepWaitedException(strval(exmtrans('storage_conversion.message_restore_runs')), []);
        }
        $before = null;
        $changed = DB::transaction(function () use ($table, $from, $fromMode, $to, $toMode, $bumpGeneration, $actorUserId, $audit, $check, &$before) {
            $locked = TableStorage::lockedForTransition((int)$table->id);
            $before = $locked->state();
            if (!in_array($locked->state(), $from, true) || $locked->mode() !== $fromMode) {
                throw new StorageConversionException("transition to $to refused: storage is {$locked->mode()}/{$locked->state()}", []);
            }
            if ($check) {
                $check($locked);
            }
            $next = $locked->transitionTo($to, $toMode, $bumpGeneration);
            if ($next === null) {
                throw new StorageConversionException('storage state changed concurrently', []);
            }
            DB::table('custom_table_storage_transitions')->insert([
                'custom_table_id' => $locked->tableId(),
                'from_state' => $locked->state(),
                'to_state' => $to,
                'from_generation' => $locked->generation(),
                'to_generation' => $next->generation(),
                'attestation' => $audit === null ? null : \Illuminate\Database\Eloquent\Casts\Json::encode($audit),
                'actor_user_id' => $actorUserId,
                'created_at' => now(),
            ]);
            return $next;
        });
        TableStorage::changedHere($table, $changed);
        LateRows::watch($changed, strval($before));
        return $changed;
    }

    private function assertAvailable(): void
    {
        if (!$this->availability->isAvailable()) {
            throw new StorageConversionException('conversion is not available', ['missing' => $this->availability->missing()]);
        }
    }
}
