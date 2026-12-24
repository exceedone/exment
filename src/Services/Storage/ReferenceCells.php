<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

/**
 * The references a release candidate of 8.0 left without an id in their typed column ("1.0": kept in value_original and
 * shown, but NULL in the typed column, so no filter, sort or summary found the record): the id written (ReferenceId), at
 * exment:update, or alone by exment:storage-late-rows --references. Nothing shown changes: the value stays in value_original as it was given. A table converted by this
 * version has none.
 */
final class ReferenceCells
{
    /** SQL Server: not made yet. */
    public static function supported(): bool
    {
        return TableStorage::installed() && in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true);
    }

    /**
     * @param float $seconds at most; what is left is done by the next update
     * @param bool $all whether every row was reached (set)
     * @return int the cells written
     */
    public static function fillAll(float $seconds, bool &$all = true): int
    {
        $all = true;
        if (!static::supported()) {
            return 0;
        }
        $end = microtime(true) + $seconds;
        $written = 0;
        foreach (DB::table('custom_tables')->where('storage_mode', 'physical')->orderBy('id')->pluck('id') as $id) {
            $table = CustomTable::getEloquent(intval($id));
            if (!$table instanceof CustomTable) {
                continue;
            }
            if (microtime(true) >= $end) {
                $all = false;
                break;
            }
            $written += static::fill($table, $end, $all);
        }
        return $written;
    }

    /**
     * @param float|null $end when to stop (null: at the end)
     * @param bool $all set to false when not every row was reached
     */
    public static function fill(CustomTable $table, ?float $end = null, bool &$all = true): int
    {
        if (!static::supported() || !UnfitCells::available($table)) {
            return 0;
        }
        $db = getDBTableName($table);
        $written = 0;
        foreach (Projection::plan($table) as [$pcol, $name, $type]) {
            if ($type !== PhysicalColumnType::UINT || !hasColumn($db, $pcol)) {
                continue;
            }
            DB::table($db)->whereNull($pcol)->whereNotNull(PhysicalNaming::VALUE_ORIGINAL)
                ->whereRaw('json_contains_path(' . PhysicalNaming::VALUE_ORIGINAL . ", 'one', ?) = 1", ['$."' . $name . '"'])
                ->select(['id', PhysicalNaming::VALUE_ORIGINAL])
                ->chunkById(500, function ($rows) use ($db, $pcol, $name, $end, &$written, &$all) {
                    foreach ($rows as $row) {
                        if (static::idOf($row->{PhysicalNaming::VALUE_ORIGINAL}, $name) !== null) {
                            $written += static::write($db, (int)$row->id, $pcol, $name);
                        }
                    }
                    if ($end !== null && microtime(true) >= $end) {
                        $all = false;
                        return false;
                    }
                    return true;
                });
        }
        return $written;
    }

    private static function write(string $db, int $id, string $pcol, string $name): int
    {
        $written = 0;
        $cell = function () use ($db, $id, $pcol, $name, &$written) {
            // the row again, locked: it may have been saved since it was read
            $row = DB::table($db)->where('id', $id)->whereNull($pcol)->lockForUpdate()->first([PhysicalNaming::VALUE_ORIGINAL]);
            $typed = $row === null ? null : static::idOf($row->{PhysicalNaming::VALUE_ORIGINAL}, $name);
            if ($typed !== null) {
                $written += DB::table($db)->where('id', $id)->update([$pcol => $typed]);
            }
            return $written;
        };
        // under the storage write protocol; a table that went back to JSON meanwhile is left
        StorageBulkWrite::run($db, fn () => 0, null, $cell, $cell);
        return $written;
    }

    /** @param mixed $original value_original as read */
    private static function idOf($original, string $name): ?int
    {
        $value = (Projection::decode($original) ?? [])[$name] ?? null;
        $typed = $value === null ? null : CellConverter::convertAs(PhysicalColumnType::UINT, $value)->typed();
        return is_int($typed) ? $typed : null;
    }
}
