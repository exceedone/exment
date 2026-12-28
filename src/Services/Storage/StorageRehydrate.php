<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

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
        $mismatch = self::mismatch($current, $copy, array_keys($typed));
        if (count($mismatch) > 0) {
            return ['mismatch', $mismatch];
        }
        $missing = array_diff_key($copy, $current);
        if (count($missing) === 0) {
            return ['unchanged', null];
        }
        return ['write', $current + $missing];
    }

    /**
     * The single-valued columns whose key in the JSON says another value than the typed column.
     *
     * @param array<string, mixed> $json
     * @param array<string, mixed> $copy the copy the row would have
     * @param array<int, string> $names
     * @return array<int, string>
     */
    private static function mismatch(array $json, array $copy, array $names): array
    {
        return array_values(array_filter(array_map('strval', $names), fn ($name) => array_key_exists($name, $json) && !static::same($json[$name], $copy[$name] ?? null)));
    }

    /** How many rows notAgreeing() looks for: there may be more */
    public const LISTED_ROWS = 20;

    /**
     * The rows the copy cannot be written back into: their JSON has a key of a single-valued column with another value than
     * the typed column (written around Exment, by an SQL of a plugin). Reads only, no lock.
     *
     * @return array<int, array<int, string>> id => the names of the columns; the first $limit rows
     */
    public static function notAgreeing(CustomTable $table, int $limit = self::LISTED_ROWS): array
    {
        $names = array_map(fn ($entry) => strval($entry[1]), Projection::plan($table));
        $db = getDBTableName($table);
        $found = [];
        DB::table($db)->select(['id', 'value'])->orderBy('id')->chunkById(1000, function ($rows) use ($table, $db, $names, $limit, &$found) {
            // few rows have such a key at all: the typed columns are read for these only
            $ids = [];
            foreach ($rows as $row) {
                $value = Projection::decode($row->value) ?? [];
                if (count(array_intersect_key($value, array_flip($names))) > 0) {
                    $ids[] = intval($row->id);
                }
            }
            // both sides of one reading: the row may have been saved since the first one
            foreach (count($ids) > 0 ? DB::table($db)->whereIn('id', $ids)->orderBy('id')->get() : [] as $row) {
                $columns = self::mismatch(Projection::decode($row->value) ?? [], PublicValueResolver::copyOfStored($table, (array)$row), $names);
                if (count($columns) > 0) {
                    $found[intval($row->id)] = $columns;
                }
                if (count($found) >= $limit) {
                    return false;
                }
            }
            return true;
        });
        return $found;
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
