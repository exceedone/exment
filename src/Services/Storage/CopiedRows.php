<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

/**
 * Looks at the rows themselves, before a step of the conversion that a record of an earlier run could let through
 * (an older backup imported over the database, all of it or a few tables): the records say what was done, the rows what is there.
 *
 * MySQL and MariaDB, all rows, the ones in the trash too. A row stops at the first condition that is not met, so the JSON is
 * read only where a typed column is empty.
 */
final class CopiedRows
{
    /** Columns of one statement. */
    private const GROUP = 30;

    /**
     * Before the screens read the typed columns: no row has a value in the JSON that is neither in the typed column nor in
     * value_original. Such a value would be shown empty.
     *
     * @throws StorageConversionException
     */
    public static function assertCopied(CustomTable $table): void
    {
        foreach (array_chunk(static::columns($table), self::GROUP, true) as $group) {
            $conditions = array_map(fn ($pcol) => static::notCopied($pcol, $group[$pcol]), array_keys($group));
            static::refuseWhere($table, implode(' or ', $conditions), 'message_rows_not_copied');
        }
    }

    /**
     * The values of the JSON that are neither in the typed column nor in value_original, counted by column.
     *
     * @param array<int, int>|null $ids these rows only
     * @return array<string, int> column_name => the number of records, the columns that have one
     */
    public static function countNotCopied(CustomTable $table, ?array $ids = null): array
    {
        $out = [];
        foreach (array_chunk(static::columns($table), self::GROUP, true) as $group) {
            $query = PhysicalSchemaManager::storedRows(getDBTableName($table));
            if ($ids !== null) {
                $query->whereIn('id', $ids);
            }
            foreach (array_keys($group) as $i => $pcol) {
                /** @phpstan-ignore argument.type (as refuseWhere()) */
                $query->selectRaw('sum(case when ' . static::notCopied($pcol, $group[$pcol]) . " then 1 else 0 end) as c$i");
            }
            $counts = (array)$query->first();
            foreach (array_values($group) as $i => $path) {
                $count = (int)($counts["c$i"] ?? 0);
                if ($count > 0) {
                    $out[substr($path, 4, -2)] = $count;
                }
            }
        }
        return $out;
    }

    private static function notCopied(string $pcol, string $path): string
    {
        $original = static::wrap(PhysicalNaming::VALUE_ORIGINAL);
        return '(' . static::wrap($pcol) . ' is null and json_type(json_extract(' . static::wrap('value') . ", $path)) <> 'NULL'"
            . " and ($original is null or json_contains_path($original, 'one', $path) = 0))";
    }

    /**
     * Before the JSON is copied to the typed columns: no row has its values in the typed columns alone. Copying would empty
     * them: the settings of the table are older than its rows (only some tables of a backup were imported).
     *
     * @throws StorageConversionException
     */
    public static function assertJsonHasTheValues(CustomTable $table): void
    {
        $columns = static::columns($table);
        if (count($columns) === 0) {
            return;
        }
        $filled = implode(' or ', array_map(fn ($pcol) => static::wrap($pcol) . ' is not null', array_keys($columns)));
        $value = static::wrap('value');
        static::refuseWhere($table, "($filled) and ($value is null or json_contains_path($value, 'one', " . implode(', ', $columns) . ') = 0)', 'message_values_typed_only');
    }

    private static function refuseWhere(CustomTable $table, string $condition, string $message): void
    {
        /** @phpstan-ignore argument.type (names of columns of the table, checked in columns(), not a text of a user) */
        $id = PhysicalSchemaManager::storedRows(getDBTableName($table))->whereRaw("($condition)")->limit(1)->value('id');
        if ($id !== null) {
            throw new StorageConversionException(strval(exmtrans('storage_conversion.' . $message, ['id' => strval($id)])), ['table' => $table->table_name, 'id' => (int)$id]);
        }
    }

    /**
     * The typed columns the table has, with the path of their value in the JSON as an SQL text.
     *
     * @return array<string, string>
     */
    private static function columns(CustomTable $table): array
    {
        if (!in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            return [];
        }
        $live = array_flip(DB::connection()->getSchemaBuilder()->getColumnListing(getDBTableName($table)));
        $out = [];
        foreach ($table->custom_columns()->get() as $column) {
            /** @var \Exceedone\Exment\Model\CustomColumn $column */
            $name = strval($column->column_name);
            if (PhysicalColumnType::of($column) === null || preg_match('/^[A-Za-z0-9_\-]+$/', $name) !== 1) {
                continue;
            }
            $pcol = PhysicalNaming::stagingColumn($column);
            if (isset($live[$pcol])) {
                $out[$pcol] = "'$.\"$name\"'";
            }
        }
        return $out;
    }

    private static function wrap(string $column): string
    {
        return DB::connection()->getQueryGrammar()->wrap($column);
    }
}
