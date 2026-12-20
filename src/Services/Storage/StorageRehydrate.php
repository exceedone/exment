<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;

/**
 * The rehydrate run (state rehydrating, physical-only storage): writes the JSON copy of the single-valued columns back
 * into the `value` of every row, from the typed columns and value_original, in batches (ShadowCopyRunner), in the form
 * the copy had (an encrypted column stays encrypted; value_original gives the exact JSON of the cells a typed column
 * cannot give back). After it the table can return to physical_read (StorageTransitions::finishRehydrate) and from
 * there to JSON by the usual rollback.
 *
 * A key the JSON has already is kept when it says what the typed column says (a row saved while rehydrating has the
 * whole copy already); one that says something else (written around Exment) is not overwritten: the row is recorded
 * pending and the run completes failed. Writing the same copy again gives the same row: the run can be repeated.
 *
 * A step back to JSON: it runs while the conversion is unavailable too (as the rollback, ISS00064 H-08).
 */
class StorageRehydrate extends ShadowCopyRunner
{
    public const KIND = 'rehydrate';

    protected function kind(): string
    {
        return self::KIND;
    }

    protected function requiredState(): string
    {
        return StorageState::REHYDRATING;
    }

    protected function requiresAvailability(): bool
    {
        return false;
    }

    protected function rewrite(CustomTable $table, ?array $json, array $copy, array $typed): array
    {
        $current = $json ?? [];
        $mismatch = [];
        foreach (array_keys($typed) as $name) {
            if (array_key_exists($name, $current) && !static::same($current[$name], $copy[$name] ?? null)) {
                $mismatch[] = (string)$name;
            }
        }
        if (count($mismatch) > 0) {
            return ['mismatch', $mismatch];
        }
        $missing = array_diff_key($copy, $current);
        if (count($missing) === 0) {
            return ['unchanged', null];
        }
        return ['write', $current + $missing];
    }

    protected function settledAfter(?array $json, array $copy, array $typed): bool
    {
        $json = $json ?? [];
        foreach ($copy as $name => $value) {
            if (!array_key_exists($name, $json) || !static::same($json[$name], $value)) {
                return false;
            }
        }
        return true;
    }
}
