<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

/**
 * Adding or deleting a column of a large table on MariaDB: the others wait with their saves. (Deleting one on any database:
 * deleteMessage().)
 *
 * MariaDB copies the whole table for it while the table has an index on a virtual column - the index columns
 * (column_<suuid>) of a table in typed columns - and no save comes through until the copy is done. Measured on MariaDB
 * 10.11 with 1,000,000 records: 26 to 36 seconds without the JSON copy, 76 to 79 with it. MySQL and a JSON table change the
 * definition only. So the screens and the commands say it before, with the records and the seconds.
 *
 * The records are the estimate of the statistics (no count), and the schema of the table is read only for a large one.
 */
final class AlterWaitNotice
{
    /** From this many records on it is told: below, the wait is about three seconds. */
    public const ROWS = 100000;

    /** Seconds for 1,000,000 records. */
    private const SECONDS_TYPED_ONLY = 35;
    private const SECONDS_WITH_COPY = 80;
    /** The column a long text is sorted by (STORED), when its search index is turned on: 29 seconds measured. */
    private const SECONDS_SEARCH = 30;

    /** MariaDB copies a table without holding the saves from this version on (measured: 11.4, 11.8; not 10.11). */
    private const COPIES_ONLINE_FROM = '11.2';

    /**
     * The wait when a column of the table is added or deleted, or null when nobody waits.
     *
     * @return array{rows: int, seconds: int, with_copy: bool}|null
     */
    public static function of(CustomTable $table): ?array
    {
        try {
            if (PhysicalSchemaManager::driverFamily() !== 'mariadb' || !TableStorage::fromModel($table)->readsPhysical()) {
                return null;
            }
            $db_table_name = getDBTableName($table);
            $rows = static::estimatedRows([DB::connection()->getTablePrefix() . $db_table_name]);
            $rows = intval(reset($rows));
            if ($rows < static::rowsFrom() || !static::copiesTheTable($db_table_name)) {
                return null;
            }
            $withCopy = TableStorage::fromModel($table)->state() === StorageState::PHYSICAL_READ;
            return ['rows' => $rows, 'seconds' => static::seconds($rows, $withCopy), 'with_copy' => $withCopy];
        } catch (\Throwable $e) {
            // a notice only: never in the way of the page
            return null;
        }
    }

    /** What is told before a column of the table is added or deleted, or null. */
    public static function message(CustomTable $table): ?string
    {
        $wait = static::of($table);
        if ($wait === null) {
            return null;
        }
        $message = strval(exmtrans('storage_conversion.alter_wait', ['rows' => number_format($wait['rows']), 'seconds' => number_format($wait['seconds'])]));
        return $wait['with_copy'] ? $message . ' ' . exmtrans('storage_conversion.alter_wait_copy') : $message;
    }

    /**
     * What is told before the search index of a long text is turned on (or such a column is added with it) in a table
     * without the JSON copy, or null: the column it is sorted by keeps its text (PhysicalTextSearch::sortColumnStored()), and
     * MariaDB before 11.2 holds the saves while it is added.
     */
    public static function searchMessage(CustomTable $table): ?string
    {
        try {
            if (!PhysicalTextSearch::sortColumnStored() || TableStorage::fromModel($table)->state() !== StorageState::CLEANED) {
                return null;
            }
            $rows = static::estimatedRows([DB::connection()->getTablePrefix() . getDBTableName($table)]);
            $rows = intval(reset($rows));
            if ($rows < static::rowsFrom() || static::copiesOnline()) {
                return null;
            }
            return strval(exmtrans('storage_conversion.alter_wait_search', [
                'rows' => number_format($rows), 'seconds' => number_format(max(5, intval(ceil($rows / 1000000 * self::SECONDS_SEARCH / 5)) * 5)),
            ]));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * What is told before a column of a large table is deleted when there is no message(), or null. On every database and in
     * every form of storage: the value of the column is taken out of the rows with one UPDATE, and the others wait.
     */
    public static function deleteMessage(CustomTable $table): ?string
    {
        try {
            $rows = static::estimatedRows([DB::connection()->getTablePrefix() . getDBTableName($table)]);
            return intval(reset($rows)) < static::rowsFrom() ? null : strval(exmtrans('storage_conversion.alter_wait_delete'));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Whether the search index of an existing column, turned on, adds such a column: a single-valued long text without it. */
    public static function searchAddsColumn(CustomColumn $column): bool
    {
        $table = $column->custom_table_cache;
        return !boolval($column->index_enabled) && !$column->isMultipleEnabled() && $table instanceof CustomTable
            && (PhysicalColumnType::of($column) === PhysicalColumnType::MEDIUMTEXT
                || in_array(PhysicalNaming::stagingColumn($column), \Exceedone\Exment\Services\SchemaColumns::mediumtexts(getDBTableName($table)), true));
    }

    private static function copiesOnline(): bool
    {
        $version = strval(DB::selectOne('select version() as v')->v ?? '');
        return preg_match('/^(\d+\.\d+)/', $version, $m) === 1 && version_compare($m[1], self::COPIES_ONLINE_FROM, '>=');
    }

    /**
     * What is told before a template is imported (which table it adds columns to is not known yet): the tables of the site
     * that are so, or null when there is none.
     */
    public static function templateMessage(): ?string
    {
        try {
            if (PhysicalSchemaManager::driverFamily() !== 'mariadb') {
                return null;
            }
            $names = [];
            foreach (CustomTable::query()->whereIn('storage_state', [StorageState::PHYSICAL_READ, StorageState::CLEANED])->get() as $table) {
                $names[DB::connection()->getTablePrefix() . getDBTableName($table)] = $table;
            }
            $texts = [];
            foreach (static::estimatedRows(array_keys($names)) as $name => $rows) {
                $wait = $rows < static::rowsFrom() ? null : static::of($names[$name]);
                if ($wait !== null) {
                    $texts[] = strval(exmtrans('storage_conversion.alter_wait_table', [
                        'table' => strval($names[$name]->table_view_name), 'rows' => number_format($wait['rows']), 'seconds' => number_format($wait['seconds']),
                    ]));
                }
            }
            return count($texts) === 0 ? null : strval(exmtrans('storage_conversion.alter_wait_template', ['tables' => implode(', ', $texts)]));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** In steps of 5 seconds, upward. */
    private static function seconds(int $rows, bool $withCopy): int
    {
        return max(5, intval(ceil($rows / 1000000 * ($withCopy ? self::SECONDS_WITH_COPY : self::SECONDS_TYPED_ONLY) / 5)) * 5);
    }

    /** Tests: a smaller number. */
    private static function rowsFrom(): int
    {
        return intval(config('exment.storage_alter_wait_rows', self::ROWS));
    }

    /**
     * @param array<int, string> $tables the names in the database
     * @return array<string, int> name => the records of the statistics
     */
    private static function estimatedRows(array $tables): array
    {
        $out = [];
        foreach (array_chunk($tables, 500) as $part) {
            $rows = DB::select('select table_name as n, table_rows as r from information_schema.tables where table_schema = database() and table_name in ('
                . implode(', ', array_fill(0, count($part), '?')) . ')', $part);
            foreach ($rows as $row) {
                $row = array_change_key_case((array)$row, CASE_LOWER);
                $out[strval($row['n'])] = intval($row['r'] ?? 0);
            }
        }
        return $out;
    }

    /** Whether MariaDB copies the table to add a column: it has an index on a virtual column. */
    private static function copiesTheTable(string $db_table_name): bool
    {
        $schema = DB::connection()->getSchemaBuilder();
        $virtual = array_column(array_filter($schema->getColumns($db_table_name), fn ($c) => PhysicalSchemaManager::isVirtualGenerated($c)), 'name');
        foreach ($schema->getIndexes($db_table_name) as $index) {
            if (count(array_intersect($index['columns'], $virtual)) > 0) {
                return true;
            }
        }
        return false;
    }
}
