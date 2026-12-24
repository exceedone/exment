<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

/**
 * The runs that take the JSON copy of the single-valued columns out of `value` (StorageCleanup, state cleaning) or
 * write it back (StorageRehydrate, state rehydrating), row by row (physical-only storage).
 *
 * Resumable and idempotent (StorageRunner): batches by id with a durable checkpoint, one transaction per batch, the
 * shared lock of the table's storage row held by the batch (a transition waits for it, and then makes the run stale).
 * Each batch locks its rows (FOR UPDATE) and reads them again, so a save of a user waits for the batch or the batch
 * waits for it; a row is changed by one UPDATE of `value` only (never the typed columns, never value_original).
 *
 * A row whose JSON key of a single-valued column says something else than its typed column (written around Exment) is
 * not changed: it is recorded pending ('mismatch', with the column names, never a value) and checked again after the
 * range; the run completes passed (nothing pending) or failed (the table stays in its state; the command and the page
 * show the rows).
 *
 * Each batch is verified before it commits: the public value of every changed row (PublicValueResolver, the value the
 * screens, the API and the CSV show) read again after the UPDATE must equal the one before it. Any difference rolls the
 * whole batch back and the run is closed as failed with the reason 'batch_verification' and the row ids.
 */
abstract class ShadowCopyRunner extends StorageRunner
{
    /** The reason of a failed run whose batch changed a public value (the batch was rolled back). */
    public const ERROR_BATCH_VERIFICATION = 'batch_verification';

    /**
     * The new JSON of one row, or why it is not changed.
     *
     * @param array<string, mixed>|null $json the decoded `value` of the locked row
     * @param array<string, mixed> $copy the copy the row would have (PublicValueResolver::copyOfStored)
     * @param array<string, string> $typed column_name => staging column, the single-valued columns
     * @return array{0: string, 1: array<string, mixed>|array<int, string>|null} ['unchanged', null] | ['write', new JSON] | ['mismatch', column names]
     */
    abstract protected function rewrite(CustomTable $table, ?array $json, array $copy, array $typed): array;

    /**
     * After the UPDATE, inside the batch: whether the stored row is what the run made it (besides the public value).
     *
     * @param array<string, mixed>|null $json the decoded `value` read again
     * @param array<string, mixed> $copy the copy the row would have
     * @param array<string, string> $typed
     */
    abstract protected function settledAfter(?array $json, array $copy, array $typed): bool;

    protected function capability(): string
    {
        return DriverSupport::BACKFILL;
    }

    protected function completesWithPending(): bool
    {
        return true;
    }

    /** Rows inserted after the start are written by the state's own writes; still reached, as the verification does. */
    protected function extendsBoundary(): bool
    {
        return true;
    }

    /**
     * A failed run may be run again (after the rows were repaired); only a passed one is settled.
     *
     * @param \stdClass $run
     */
    protected function isSettled($run): bool
    {
        return $run->status === StorageRunRepository::STATUS_COMPLETED && $run->result === StorageRunRepository::RESULT_PASSED;
    }

    protected function columns(CustomTable $table): array
    {
        return ['id'];
    }

    /**
     * One batch; a batch whose verification failed is rolled back and the run is closed as failed with the reason.
     *
     * @return array<string, mixed>
     */
    public function step(CustomTable $table, int $runId, int $batchSize = self::DEFAULT_BATCH): array
    {
        try {
            return parent::step($table, $runId, $batchSize);
        } catch (ShadowCopyBatchMismatch $ex) {
            DB::transaction(function () use ($runId, $ex) {
                $run = StorageRunRepository::lock($runId);
                if ($run && $run->status === StorageRunRepository::STATUS_RUNNING) {
                    StorageRunRepository::update($runId, [
                        'status' => StorageRunRepository::STATUS_COMPLETED,
                        'result' => StorageRunRepository::RESULT_FAILED,
                        'finished_at' => now(),
                        'error' => substr(self::ERROR_BATCH_VERIFICATION . ': rows ' . implode(',', $ex->rowIds()), 0, 1000),
                    ]);
                }
            });
            \Log::warning('storage: a batch of the ' . $this->kind() . ' run changed a public value and was rolled back', ['table_id' => $table->id, 'run_id' => $runId, 'rows' => $ex->rowIds()]);
            $run = StorageRunRepository::lock($runId);
            return $run ? $this->status($run) : ['status' => null];
        }
    }

    protected function processRows(CustomTable $table, $rows, array &$counts, bool $retry): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int)$row->id;
        }
        if (count($ids) === 0) {
            return [];
        }
        $db = getDBTableName($table);
        $typed = [];
        foreach (Projection::plan($table) as [$pcol, $name]) {
            $typed[$name] = $pcol;
        }
        DualWriter::assertColumnsExist($db, array_values($typed), false);
        $select = array_merge(['id', 'value', PhysicalNaming::VALUE_ORIGINAL], array_values($typed));

        $locked = [];
        foreach (DB::table($db)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get($select) as $row) {
            $locked[(int)$row->id] = (array)$row;
        }

        $outcomes = [];
        $before = [];
        foreach ($ids as $id) {
            if (!isset($locked[$id])) {
                $outcomes[$id] = 'deleted';
                continue;
            }
            $raw = $locked[$id];
            $json = Projection::decode($raw['value']);
            $copy = PublicValueResolver::copyOfStored($table, $raw);
            [$action, $result] = $this->rewrite($table, $json, $copy, $typed);
            if ($action === 'mismatch') {
                $outcomes[$id] = ['pending', 'mismatch', is_array($result) ? array_values(array_map('strval', $result)) : []];
                continue;
            }
            $outcomes[$id] = 'settled';
            if ($action !== 'write') {
                $counts['unchanged']++;
                continue;
            }
            $before[$id] = PublicValueResolver::publicOfStored($table, $raw);
            // an object also when no key is left ({}), letters as they are, not \uXXXX (MariaDB keeps the text given)
            // the copy itself: the typed columns stay as they are
            ValuePath::asItIs(function () use ($db, $id, $result) {
                return DB::table($db)->where('id', $id)->update(['value' => is_array($result) ? Projection::encodeObject($result) : null]);
            });
            $counts['written']++;
        }

        // the batch is verified before it commits: the same public value, and the row as the run made it
        if (count($before) > 0) {
            $wrong = [];
            foreach (DB::table($db)->whereIn('id', array_keys($before))->get($select) as $row) {
                $raw = (array)$row;
                $id = (int)$raw['id'];
                $after = PublicValueResolver::publicOfStored($table, $raw);
                if (!static::samePublic($before[$id], $after)
                    || !$this->settledAfter(Projection::decode($raw['value']), PublicValueResolver::copyOfStored($table, $raw), $typed)) {
                    $wrong[] = $id;
                }
            }
            if (count($wrong) > 0) {
                throw new ShadowCopyBatchMismatch($wrong);
            }
        }
        return $outcomes;
    }

    /**
     * Same JSON value (type and representation), as the verification compares a cell.
     *
     * @param mixed $a
     * @param mixed $b
     */
    protected static function same($a, $b): bool
    {
        return json_encode($a) === json_encode($b);
    }

    /**
     * Same public value of a row: the same keys with the same values, in any order of the keys (taking a key out of the
     * JSON and reading it from its typed column puts it at the end).
     *
     * @param array<string, mixed>|null $a
     * @param array<string, mixed>|null $b
     */
    public static function samePublic(?array $a, ?array $b): bool
    {
        $a = $a ?? [];
        $b = $b ?? [];
        ksort($a);
        ksort($b);
        return json_encode($a) === json_encode($b);
    }
}
