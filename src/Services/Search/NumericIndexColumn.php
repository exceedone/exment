<?php

namespace Exceedone\Exment\Services\Search;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\DdlLockTimeout;
use Exceedone\Exment\Services\Storage\TableStorage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The numeric index column of a number column (integer, decimal, currency) with the search index:
 * `column_<suuid>_n`, a VIRTUAL generated column that holds the value as a number, and its index
 * `index_column_<suuid>_n` on (column_<suuid>_n, deleted_at, id).
 *
 * Why: the search index column (column_<suuid>) holds text. A sort or a range filter of a number
 * column was `CAST(column_<suuid> AS signed / decimal)`, which cannot use an index: a sort of
 * 500,000 rows took 1.4 s, a count of a wide range 1.3-1.8 s. With this column the same queries
 * read the index only (6 ms, 10-16 ms; MySQL 8.0 and MariaDB 10.11). deleted_at and id are in the
 * index so that "deleted_at is null" and the order "column, id" are read from the index alone.
 *
 * The expression never stops a save: only text in the form of a number becomes a number, anything
 * else (an empty text, letters, "1,000", a number too large) is NULL. An integer column keeps the
 * part before the decimal point, as the CAST did. Integers are DECIMAL(30,0), not BIGINT: a 19 or
 * 20 digit value (not written by a save, the input stops at 13 digits) is still ordered as a number
 * (CAST(... AS signed) turned 9999999999999999999 into -8446744073709551617).
 *
 * When it is made:
 *  - when the search index column of a number column is newly made (the setting turned on, a new
 *    column, a new table, a template), except during "exment:update" (suspendAutoCreate);
 *  - by the command "exment:index-numeric" for the columns made before.
 * Never when a list is read, never by an update. It is read only where it is there (readableName);
 * elsewhere the CAST stays. `exment.sort_number_cast` (EXMENT_SORT_NUMBER_CAST=true) brings the CAST
 * back everywhere. Only MySQL 8.0+ and MariaDB 10.11+, only tables that keep their values as JSON
 * (not a table reading typed columns, hybrid storage); SQL Server keeps the CAST.
 */
final class NumericIndexColumn
{
    public const SUFFIX = '_n';

    public const KIND_INTEGER = 'integer';
    public const KIND_DECIMAL = 'decimal';

    /** the scale of the column of each kind (DECIMAL(30, scale)) */
    public const SCALES = [self::KIND_INTEGER => 0, self::KIND_DECIMAL => 8];

    /** the server cannot make the index in the online way (LOCK=NONE): ER_ALTER_OPERATION_NOT_SUPPORTED(_REASON) */
    private const ONLINE_REFUSED = [1845, 1846];

    /** the clause of the online way, added to the index statement */
    public const ONLINE_CLAUSE = ', algorithm=inplace, lock=none';

    /** @var bool whether a newly made search index column of a number column gets its numeric column */
    private static $autoCreate = true;

    /** @var bool|null whether the database can have it (null: not asked yet) */
    private static $engine;

    /** The name of the column: column_<suuid>_n. */
    public static function name(CustomColumn $column): string
    {
        return $column->getIndexColumnName(false) . self::SUFFIX;
    }

    /** The name of its index: index_column_<suuid>_n. */
    public static function indexName(CustomColumn $column): string
    {
        return 'index_' . static::name($column);
    }

    /** 'integer', 'decimal' (decimal and currency), or null for a column that is not a number. */
    public static function kind(CustomColumn $column): ?string
    {
        switch ($column->column_type) {
            case ColumnType::INTEGER:
                return self::KIND_INTEGER;
            case ColumnType::DECIMAL:
            case ColumnType::CURRENCY:
                return self::KIND_DECIMAL;
        }
        return null;
    }

    /**
     * Whether the column has (or may have) a numeric index column: a number column with the search
     * index, single valued, of a table that keeps its values as JSON, on MySQL 8.0+ / MariaDB 10.11+.
     */
    public static function isTarget(CustomColumn $column): bool
    {
        if (static::kind($column) === null || !boolval($column->index_enabled) || boolval($column->getOption('multiple_enabled'))) {
            return false;
        }
        $table = $column->custom_table_cache;
        if (!($table instanceof CustomTable) || !TableStorage::fromModel($table)->isJson()) {
            return false;
        }
        return static::engineSupported();
    }

    /**
     * Whether a numeric index column of the column is read where it is there: a single valued number column
     * with the search index, of a table that reads its values from the JSON - a plain JSON table, and every
     * state of the hybrid storage that still reads the JSON (dual write, verifying, and after "back to reading
     * from the JSON"); not a table reading its typed columns (readsPhysical). The column is generated from the
     * JSON, so it is right whenever the JSON is read. Only for reading: what is made and dropped is isTarget().
     */
    public static function isReadable(CustomColumn $column): bool
    {
        if (static::kind($column) === null || !boolval($column->index_enabled) || boolval($column->getOption('multiple_enabled'))) {
            return false;
        }
        $table = $column->custom_table_cache;
        if (!($table instanceof CustomTable) || TableStorage::fromModel($table)->readsPhysical()) {
            return false;
        }
        return static::engineSupported();
    }

    /**
     * The numeric index column to read instead of the CAST (its name, not qualified), or null: the
     * setting asks for the CAST, the column is not read (isReadable), or the column is not there. No DDL.
     */
    public static function readableName(CustomColumn $column): ?string
    {
        if (boolval(config('exment.sort_number_cast', false)) || !static::isReadable($column)) {
            return null;
        }
        $table = $column->custom_table_cache;
        if (!($table instanceof CustomTable)) {
            return null;
        }
        $name = static::name($column);
        return hasColumn(getDBTableName($table), $name) ? $name : null;
    }

    /**
     * The column to sort a number column by and to compare a range of it with as numbers (its name, not
     * qualified), or null where there is none (the caller keeps the CAST, or the text of the API):
     *  - a table reading its typed columns (hybrid storage): the typed column `pcol_<suuid>` (BIGINT /
     *    DECIMAL(22,8)) - always there, already a number, on every database;
     *  - a table keeping its values as JSON: the numeric index column where it is there (readableName).
     * The one place that decides it for the API (orderby, query-column), the sort of a list and the range
     * filters of a view (NumberTrait::getNumericIndexColumn). Before, a table reading its typed columns had
     * neither, and the API sorted and compared the text of its search index column ('10' < '9').
     */
    public static function numberKey(CustomColumn $column): ?string
    {
        if (static::kind($column) !== null) {
            $typed = \Exceedone\Exment\Services\Storage\PhysicalQueryRouting::keyFor($column, CustomColumn::QUERY_PURPOSE_SORT);
            if ($typed !== null) {
                return $typed;
            }
        }
        return static::readableName($column);
    }

    /**
     * Whether the API compares and sorts the column with the cast of its value where it has no number key
     * (numberKey() null): a number column of a table between the forms of the hybrid storage that still reads the
     * JSON (not plain JSON, not reading its typed columns). A plain JSON table without its numeric index column
     * keeps the text, as before (the command "exment:index-numeric" makes the column) - but on SQL Server, which
     * never has that column: there the text was compared for good ('9' > '100').
     */
    public static function castsWithoutKey(CustomColumn $column): bool
    {
        if (static::kind($column) === null) {
            return false;
        }
        $table = $column->custom_table_cache;
        if (!($table instanceof CustomTable)) {
            return false;
        }
        $storage = TableStorage::fromModel($table);
        if ($storage->readsPhysical()) {
            return false;
        }
        return !$storage->isJson() || \Exment::isSqlServer();
    }

    /**
     * The value of a number column as a number, for the API where castsWithoutKey() says so (SQL, qualified and wrapped).
     *
     * On SQL Server a cast stops the whole query at a text that is not a number, and a number the caller sends as "0.5"
     * at an integer: TRY_CAST gives null for the text (no row, and first in the order), and a float takes any number.
     *
     * @return literal-string made of the wrapped name of the column and fixed SQL, no value of a person
     */
    public static function castExpression(CustomColumn $column): string
    {
        $item = $column->column_item;
        if (!\Exment::isSqlServer()) {
            /** @var literal-string $sql */
            $sql = $item->getCastWrapTableColumn();
            return $sql;
        }
        /** @var literal-string&non-falsy-string $sql */
        $sql = 'TRY_CAST(NULLIF(' . \Exment::wrapColumn($item->getTableColumn()) . ", '') AS float)";
        return $sql;
    }

    /** Whether the database can have the column: MySQL 8.0+ or MariaDB 10.11+ (never SQL Server). */
    public static function engineSupported(): bool
    {
        if (static::$engine !== null) {
            return static::$engine;
        }
        try {
            if (\Exment::isSqlServer()) {
                return static::$engine = false;
            }
            $row = DB::selectOne('select version() as v');
            return static::$engine = static::versionSupported(strval($row->v ?? ''));
        } catch (\Throwable $ex) {
            return false;
        }
    }

    /**
     * Whether a server version string is MySQL 8.0+ or MariaDB 10.11+ ('8.0.36',
     * '10.11.6-MariaDB-1:10.11.6+maria~ubu2204', '5.5.5-10.11.6-MariaDB').
     */
    public static function versionSupported(string $version): bool
    {
        $version = trim($version);
        $mariadb = stripos($version, 'mariadb') !== false;
        if ($mariadb && strpos($version, '5.5.5-') === 0) {
            $version = substr($version, 6);
        }
        if (!preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?/', $version, $m)) {
            return false;
        }
        $number = $m[1] . '.' . $m[2] . '.' . ($m[3] ?? '0');
        return version_compare($number, $mariadb ? '10.11.0' : '8.0.0', '>=');
    }

    /**
     * Stop making the column when a search index column is made (exment:update). Returns the
     * function that puts the setting back.
     *
     * @return \Closure(): void
     */
    public static function suspendAutoCreate(): \Closure
    {
        $before = static::$autoCreate;
        static::$autoCreate = false;
        return static function () use ($before) {
            static::$autoCreate = $before;
        };
    }

    /** Whether a newly made search index column of a number column gets its numeric column. */
    public static function autoCreates(): bool
    {
        return static::$autoCreate;
    }

    /**
     * After the search index column of the column was made (CustomColumn::alterColumn): make the
     * numeric index column too. A failure does not stop the save of the column: it is logged (the
     * code of the error only) and the sort keeps the CAST; the command can make it later.
     */
    public static function createAfterNewIndex(CustomColumn $column): void
    {
        if (!static::$autoCreate || !static::isTarget($column)) {
            return;
        }
        try {
            static::create($column);
        } catch (\Throwable $ex) {
            Log::warning('numeric index column not made (php artisan exment:index-numeric makes it later)', [
                'table' => strval($column->custom_table_cache->table_name ?? ''),
                'column' => strval($column->column_name),
                'code' => static::errorCode($ex),
            ]);
        }
    }

    /**
     * After a save of a column whose search index column was kept (CustomColumn::alterColumn): a
     * numeric index column that is there and no longer fits (the column is no longer a number, or
     * became multi valued: dropped; integer <-> decimal: made again for the new kind). Nothing is
     * made for a column that has none.
     */
    public static function syncAfterSave(CustomColumn $column): void
    {
        if (!static::present($column)) {
            return;
        }
        try {
            // no longer a single valued number column with the search index
            if (static::kind($column) === null || !boolval($column->index_enabled) || boolval($column->getOption('multiple_enabled'))) {
                static::drop($column);
                return;
            }
            // integer <-> decimal (a table reading typed columns is left as it is: it is not read there)
            if (static::isTarget($column) && static::state($column) === 'wrong_type') {
                static::drop($column);
                static::create($column);
            }
        } catch (\Throwable $ex) {
            // the save of the column goes on; the reads check that the column is there
            Log::warning('numeric index column not changed with its column (php artisan exment:index-numeric)', [
                'table' => strval($column->custom_table_cache->table_name ?? ''),
                'column' => strval($column->column_name),
                'code' => static::errorCode($ex),
            ]);
        }
    }

    /**
     * Whether the column is there (from the kept listing of the columns: cheap, see hasColumn()).
     */
    public static function present(CustomColumn $column): bool
    {
        $table = $column->custom_table_cache;
        if (!($table instanceof CustomTable) || \Exment::isSqlServer()) {
            return false;
        }
        return hasColumn(getDBTableName($table), static::name($column));
    }

    /**
     * What the database has, read from information_schema (not from a cache):
     *  'none'        - no column
     *  'column_only' - the column without its index (a build that stopped)
     *  'wrong_type'  - a column of the other kind (integer <-> decimal)
     *  'ready'       - the column of the kind and its index
     */
    public static function state(CustomColumn $column): string
    {
        $kind = static::kind($column);
        $table = static::prefixedTable($column);
        $row = DB::selectOne(
            'select data_type as t, numeric_scale as s from information_schema.columns where table_schema = database() and table_name = ? and column_name = ?',
            [$table, static::name($column)]
        );
        if (!$row) {
            return 'none';
        }
        $row = array_change_key_case((array)$row, CASE_LOWER);
        if ($kind === null || strtolower(strval($row['t'])) !== 'decimal' || intval($row['s']) !== self::SCALES[$kind]) {
            return 'wrong_type';
        }
        return static::hasIndex($table, static::indexName($column)) ? 'ready' : 'column_only';
    }

    /**
     * The columns of the index of the column, in their order (empty when there is none).
     *
     * @return array<int, string>
     */
    public static function indexColumns(CustomColumn $column): array
    {
        $rows = DB::select(
            'select column_name as c from information_schema.statistics where table_schema = database() and table_name = ? and index_name = ? order by seq_in_index',
            [static::prefixedTable($column), static::indexName($column)]
        );
        return array_map(function ($row) {
            $row = array_change_key_case((array)$row, CASE_LOWER);
            return strtolower(strval($row['c']));
        }, $rows);
    }

    /**
     * The statements that make the column and its index (the grammar of the connection).
     *
     * @return array<int, string> [add the column, add the index]; empty where it is not made (SQL Server)
     */
    public static function statements(CustomColumn $column): array
    {
        $kind = static::kind($column);
        if ($kind === null) {
            return [];
        }
        return \Schema::numericIndexColumnStatements(
            getDBTableName($column->custom_table_cache),
            static::name($column),
            static::indexName($column),
            strval($column->column_name),
            $kind
        );
    }

    /**
     * Make the column and its index. Safe to run again ('exists'). Each statement waits a short time
     * for the lock of the table (DdlLockTimeout). When the index cannot be made, the column made here
     * is dropped again: nothing half made is left.
     *
     * @param bool $allowLock when the server refuses the online way (LOCK=NONE), make it with a lock
     * @return string 'created', 'exists' or 'not_target'
     * @throws \Throwable the change failed (the table is as before)
     */
    public static function create(CustomColumn $column, bool $allowLock = false): string
    {
        if (!static::isTarget($column)) {
            return 'not_target';
        }
        $table = $column->custom_table_cache;
        if (!($table instanceof CustomTable) || !hasTable(getDBTableName($table))) {
            return 'not_target';
        }
        $state = static::state($column);
        if ($state === 'ready') {
            return 'exists';
        }
        if ($state === 'wrong_type') {
            static::drop($column);
            $state = 'none';
        }
        $statements = static::statements($column);
        if (count($statements) < 2) {
            return 'not_target';
        }
        try {
            if ($state === 'none') {
                static::ddl($statements[0]);
            }
            try {
                static::ddl($statements[1]);
            } catch (QueryException $ex) {
                if (!$allowLock || !in_array(static::errorCode($ex), self::ONLINE_REFUSED, true)) {
                    throw $ex;
                }
                static::ddl(str_replace(self::ONLINE_CLAUSE, '', $statements[1]));
            }
        } catch (\Throwable $ex) {
            // the column without its index is not left (an index of that name the change did not make is not touched)
            try {
                static::dropColumnOnly($column);
            } catch (\Throwable $dropEx) {
                // the error of the change is the one told
            }
            System::clearCache();
            throw $ex;
        }
        System::clearCache();
        return 'created';
    }

    /** Drop the column only (after its index could not be made). */
    private static function dropColumnOnly(CustomColumn $column): void
    {
        $prefixed = static::prefixedTable($column);
        $name = static::name($column);
        $exists = DB::selectOne(
            'select 1 as e from information_schema.columns where table_schema = database() and table_name = ? and column_name = ?',
            [$prefixed, $name]
        );
        if ($exists) {
            static::ddl('alter table ' . static::quote($prefixed) . ' drop column ' . static::quote($name));
        }
    }

    /**
     * Drop the index and the column (the index first). The values (the JSON) are not touched.
     *
     * @return bool whether something was dropped
     */
    public static function drop(CustomColumn $column): bool
    {
        $table = $column->custom_table_cache;
        if (!($table instanceof CustomTable) || \Exment::isSqlServer()) {
            return false;
        }
        $prefixed = static::prefixedTable($column);
        $name = static::name($column);
        $index = static::indexName($column);
        $dropped = false;
        if (static::hasIndex($prefixed, $index)) {
            static::ddl('alter table ' . static::quote($prefixed) . ' drop index ' . static::quote($index));
            $dropped = true;
        }
        $exists = DB::selectOne(
            'select 1 as e from information_schema.columns where table_schema = database() and table_name = ? and column_name = ?',
            [$prefixed, $name]
        );
        if ($exists) {
            static::ddl('alter table ' . static::quote($prefixed) . ' drop column ' . static::quote($name));
            $dropped = true;
        }
        if ($dropped) {
            System::clearCache();
        }
        return $dropped;
    }

    /** The number of rows of the table, as the statistics of the server say (an estimate, no count). */
    public static function estimatedRows(CustomColumn $column): int
    {
        try {
            $row = DB::selectOne(
                'select table_rows as r from information_schema.tables where table_schema = database() and table_name = ?',
                [static::prefixedTable($column)]
            );
            $row = array_change_key_case((array)$row, CASE_LOWER);
            return intval($row['r'] ?? 0);
        } catch (\Throwable $ex) {
            return 0;
        }
    }

    /** The code of a database error (1205, 1846...), or 0. */
    public static function errorCode(\Throwable $ex): int
    {
        if ($ex instanceof QueryException) {
            $info = $ex->errorInfo ?? null;
            if (is_array($info) && isset($info[1])) {
                return intval($info[1]);
            }
        }
        return 0;
    }

    /** Run a schema change with the short lock wait. */
    private static function ddl(string $sql): void
    {
        DdlLockTimeout::run(function () use ($sql) {
            DB::statement($sql);
        });
    }

    private static function hasIndex(string $prefixedTable, string $index): bool
    {
        return (bool)DB::selectOne(
            'select 1 as e from information_schema.statistics where table_schema = database() and table_name = ? and index_name = ? limit 1',
            [$prefixedTable, $index]
        );
    }

    private static function prefixedTable(CustomColumn $column): string
    {
        return DB::getTablePrefix() . getDBTableName($column->custom_table_cache);
    }

    private static function quote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
