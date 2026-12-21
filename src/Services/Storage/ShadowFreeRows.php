<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

/**
 * The rows of a table read without the model (an archive), on a table whose JSON `value` keeps no copy of the
 * single-valued columns (CLEANED): their `value` is completed from the typed columns and value_original, in the
 * form the JSON copy has them (PublicValueResolver::completeStored; an encrypted column stays encrypted). What is
 * written out of such a table then holds every value, as the rows of a table with the copy do, and can be put back
 * into a table stored either way.
 */
final class ShadowFreeRows
{
    /**
     * Whether the rows of the table have no JSON copy of the single-valued columns (read now): the table reads its
     * typed columns and does not keep the copy (TableStorage::hasCompleteShadow false). Every other table: false.
     */
    public static function lackCopy(CustomTable $table): bool
    {
        if (!TableStorage::installed()) {
            return false;
        }
        $storage = TableStorage::fresh($table);
        return $storage->readsPhysical() && !$storage->hasCompleteShadow();
    }

    /**
     * The columns to read with `value` (DB::table()->get()) so that storedValue() has every single-valued column: on a
     * table without the JSON copy (lackCopy) value_original and the typed columns too; every other table `value` only.
     *
     * @return array<int, string>
     */
    public static function valueColumns(CustomTable $table, string $db_table_name): array
    {
        if (!static::lackCopy($table)) {
            return ['value'];
        }
        $select = ['value', PhysicalNaming::VALUE_ORIGINAL];
        foreach (Projection::plan($table) as [$pcol]) {
            if (hasColumn($db_table_name, $pcol)) {
                $select[] = $pcol;
            }
        }
        return $select;
    }

    /**
     * The stored JSON of a row read with valueColumns() (a row of DB::table()), decoded: on a table without the JSON
     * copy completed from the typed columns and value_original of the row in their stored form (an encrypted column
     * stays encrypted: PublicValueResolver::completeStored); else the JSON as stored.
     *
     * @param object|array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    public static function storedValue(CustomTable $table, $row): ?array
    {
        $row = (array)$row;
        $json = Projection::decode($row['value'] ?? null);
        if (!array_key_exists(PhysicalNaming::VALUE_ORIGINAL, $row)) {
            return $json;
        }
        return PublicValueResolver::completeStored($table, $json, $row);
    }

    /**
     * The rows with their `value` completed from the typed columns and value_original of the same rows (read in one
     * query). A row without an id, or no longer in the table, stays as it is.
     *
     * @param array<int, array<string, mixed>> $rows each with its id and its stored `value`
     * @return array<int, array<string, mixed>>
     */
    public static function withValues(CustomTable $table, string $db_table_name, array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (isset($row['id'])) {
                $ids[] = $row['id'];
            }
        }
        if (count($ids) === 0) {
            return $rows;
        }
        $select = ['id', PhysicalNaming::VALUE_ORIGINAL];
        foreach (Projection::plan($table) as [$pcol]) {
            if (hasColumn($db_table_name, $pcol)) {
                $select[] = $pcol;
            }
        }
        $stored = [];
        foreach (DB::table($db_table_name)->whereIn('id', $ids)->get($select) as $typed) {
            $typed = (array)$typed;
            $stored[strval($typed['id'])] = $typed;
        }
        foreach ($rows as $index => $row) {
            $raw = isset($row['id']) ? ($stored[strval($row['id'])] ?? null) : null;
            if ($raw === null) {
                continue;
            }
            $value = PublicValueResolver::completeStored($table, Projection::decode($row['value'] ?? null), $raw);
            // as the database gives a JSON text back (the search of an archive reads the text)
            $rows[$index]['value'] = $value === null ? null : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        return $rows;
    }
}
