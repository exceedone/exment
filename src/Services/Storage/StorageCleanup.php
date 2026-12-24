<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;

/**
 * The cleanup run (state cleaning, physical-only storage): takes the keys of the single-valued columns out of the JSON
 * `value` of every row, in batches (ShadowCopyRunner). The multi-valued columns and the keys that are not columns stay.
 *
 * A key is taken out only when it says what the typed column and value_original say (the JSON copy as Exment wrote
 * it): the public value of the row does not change, and each batch checks that before it commits. A row whose key
 * says something else (written around Exment) is left as it is and recorded pending; the run then completes failed and
 * the table stays in cleaning (StorageTransitions::finishCleanup needs a passed run).
 *
 * Started only by an explicit action (exment:storage-clean, or the queued step the administrator starts); it never
 * changes the state itself: finishCleanup does, after the run passed.
 */
class StorageCleanup extends ShadowCopyRunner
{
    public const KIND = 'shadow_cleanup';

    protected function kind(): string
    {
        return self::KIND;
    }

    protected function requiredState(): string
    {
        return StorageState::CLEANING;
    }

    /** Who still knows the state of before reads the copies: they stay until everybody had the time to see this one. */
    public function run(CustomTable $table, int $batchSize = self::DEFAULT_BATCH, int $maxBatches = PHP_INT_MAX, ?\Closure $continue = null): array
    {
        TableStorage::waitForReaders((int)$table->id);
        return parent::run($table, $batchSize, $maxBatches, $continue);
    }

    protected function rewrite(CustomTable $table, ?array $json, array $copy, array $typed): array
    {
        if ($json === null) {
            return ['unchanged', null];
        }
        $present = array_intersect_key($json, $typed);
        if (count($present) === 0) {
            return ['unchanged', null];
        }
        $mismatch = [];
        foreach ($present as $name => $value) {
            if (!static::same($value, $copy[$name] ?? null)) {
                $mismatch[] = (string)$name;
            }
        }
        if (count($mismatch) > 0) {
            return ['mismatch', $mismatch];
        }
        return ['write', Projection::withoutTyped($table, $json)];
    }

    protected function settledAfter(?array $json, array $copy, array $typed): bool
    {
        return count(array_intersect_key($json ?? [], $typed)) === 0;
    }
}
