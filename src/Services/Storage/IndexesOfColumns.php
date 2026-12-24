<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The indexes Exment names after a column of a value table: `index_<column>`, for a typed column (pcol_<suuid>), an index
 * column (column_<suuid>) and a numeric one (column_<suuid>_n). They begin with that column, and most have deleted_at and
 * the id after it.
 *
 * MySQL and MariaDB do not drop such an index with its column: they take the column out of it, and
 * `index_pcol_x (pcol_x, deleted_at, id)` stays as (deleted_at, id). Its name is taken then: the index cannot be made when
 * the table is converted again, and each one counts toward the 64 of a table. So the index is dropped before its column
 * (BuilderTrait::build(), which every change of a table by the schema builder goes through), one that was left is not taken for the
 * index of the column, and the ones left by an older version are removed (exment:update, exment:storage-reindex).
 *
 * An index of any other name, and one of that name somebody arranged in another way, is one of the administrator: never
 * touched.
 */
final class IndexesOfColumns
{
    /** The tables of the values (getDBTableName()). */
    private const VALUE_TABLE_PREFIX = 'exm__';

    /** exment:update makes the missing indexes of tables with up to this many records itself. */
    public const REMAKE_ON_UPDATE_ROWS = 100000;

    /**
     * Whether an index of this name and these columns has the name of a column that is not in it. One that has its column at
     * another place was arranged by somebody, and one on an expression (a column without a name) too: both stay.
     *
     * @param array<int, string> $columns
     */
    public static function isLeft(string $name, array $columns): bool
    {
        return preg_match('/^index_((?:' . PhysicalNaming::STAGING_PREFIX . '|' . PhysicalNaming::VIRTUAL_PREFIX . ')[0-9a-z]{1,40}(?:' . \Exceedone\Exment\Services\Search\NumericIndexColumn::SUFFIX . ')?)$/', $name, $m) === 1
            && !in_array('', $columns, true) && !in_array(strtolower($m[1]), array_map('strtolower', $columns), true);
    }

    /** Whether the table has the index, and it begins with the column. */
    public static function leads(string $db_table_name, string $index, string $column): bool
    {
        $columns = static::all($db_table_name)[$index] ?? null;
        return $columns !== null && strcasecmp(strval($columns[0] ?? ''), $column) === 0;
    }

    /**
     * Before these columns are dropped: the indexes named after them.
     *
     * @param array<int, string> $columns
     */
    public static function dropOf(string $db_table_name, array $columns): void
    {
        $names = array_map(fn ($column) => 'index_' . $column, array_filter($columns, fn ($column) => preg_match('/^(?:' . PhysicalNaming::STAGING_PREFIX . '|' . PhysicalNaming::VIRTUAL_PREFIX . ')/', $column) === 1));
        if (count($names) > 0) {
            static::drop($db_table_name, array_values(array_intersect($names, array_keys(static::all($db_table_name)))));
        }
    }

    /**
     * The indexes of a table that were left when their column was dropped.
     *
     * @return array<string, array<int, string>> name => the columns it has now
     */
    public static function left(string $db_table_name): array
    {
        return array_filter(static::all($db_table_name), fn ($columns, $name) => static::isLeft(strval($name), $columns), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Drop the left indexes of a table: all of them, or the one of this name (whose place is needed).
     *
     * @return array<int, string> the names dropped
     */
    public static function dropLeft(string $db_table_name, ?string $only = null): array
    {
        $names = array_map('strval', array_keys(static::left($db_table_name)));
        $names = $only === null ? $names : array_values(array_intersect($names, [$only]));
        static::drop($db_table_name, $names);
        if (count($names) > 0) {
            Log::info('storage: indexes left without their column were dropped', ['table' => $db_table_name, 'indexes' => $names]);
        }
        return $names;
    }

    /**
     * exment:update: the left indexes of every table are dropped, and a table that reads its typed columns gets the ones it
     * could not make because of them (up to REMAKE_ON_UPDATE_ROWS records; the others are told). A table in use is left as
     * it is and tried again at the next update.
     *
     * @return array{dropped: int, names: array<int, string>, tables: array<int, string>} how many, their names (table.index), and
     *     the names of the tables exment:storage-reindex is to be run for
     */
    public static function dropLeftOnUpdate(): array
    {
        $out = ['dropped' => 0, 'names' => [], 'tables' => []];
        foreach (static::tablesWithLeft() as $db_table_name) {
            try {
                $dropped = static::dropLeft($db_table_name);
                if (count($dropped) === 0) {
                    continue;
                }
                $out['dropped'] += count($dropped);
                $table = CustomTable::where('suuid', substr($db_table_name, strlen(self::VALUE_TABLE_PREFIX)))->first();
                foreach ($dropped as $index) {
                    $out['names'][] = ($table instanceof CustomTable ? strval($table->table_name) : $db_table_name) . '.' . $index;
                }
                if (!($table instanceof CustomTable) || !TableStorage::installed() || !TableStorage::fresh($table)->readsPhysical()) {
                    continue;
                }
                if (DB::table($db_table_name)->offset(self::REMAKE_ON_UPDATE_ROWS)->limit(1)->exists()) {
                    $out['tables'][] = strval($table->table_name);
                } else {
                    app(StorageAutoIndexer::class)->ensureSearchIndexes($table);
                }
            } catch (\Throwable $ex) {
                Log::warning('storage: indexes left without their column were not dropped (' . get_class($ex) . '); exment:storage-reindex does it', ['table' => $db_table_name]);
            }
        }
        return $out;
    }

    /**
     * @return array<int, string> the tables of the values that may have an index that was left: by its first column alone,
     *                            dropLeft() looks at all of them
     */
    private static function tablesWithLeft(): array
    {
        if (!in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            return []; // SQL Server refuses to drop a column of an index
        }
        $prefix = DB::connection()->getTablePrefix();
        $rows = DB::select("select table_name as t, index_name as i, column_name as c from information_schema.statistics"
            . " where table_schema = database() and seq_in_index = 1 and index_name like 'index\\_%'");
        $tables = [];
        foreach ($rows as $row) {
            $name = substr(strval($row->t), strlen($prefix));
            if (str_starts_with(strval($row->t), $prefix . self::VALUE_TABLE_PREFIX) && static::isLeft(strval($row->i), [strval($row->c)])) {
                $tables[$name] = $name;
            }
        }
        return array_values($tables);
    }

    /** @return array<string, array<int, string>> name => columns ('' for an expression), without the primary key */
    private static function all(string $db_table_name): array
    {
        $out = [];
        if (in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            // getIndexes() leaves an expression out without a word
            foreach (DB::select("select index_name as i, column_name as c from information_schema.statistics"
                . " where table_schema = database() and table_name = ? and index_name <> 'PRIMARY' order by index_name, seq_in_index", [DB::connection()->getTablePrefix() . $db_table_name]) as $row) {
                $out[strval($row->i)][] = strval($row->c);
            }
            return $out;
        }
        foreach (DB::connection()->getSchemaBuilder()->getIndexes($db_table_name) as $index) {
            if (empty($index['primary'])) {
                $out[strval($index['name'])] = array_map('strval', $index['columns']);
            }
        }
        return $out;
    }

    /** @param array<int, string> $names */
    private static function drop(string $db_table_name, array $names): void
    {
        if (count($names) === 0) {
            return;
        }
        DdlLockTimeout::run(function () use ($db_table_name, $names) {
            if (in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
                // one statement: only the definition of the table changes, its rows are not read
                $grammar = DB::connection()->getQueryGrammar();
                DB::statement('ALTER TABLE ' . $grammar->wrapTable($db_table_name) . ' ' . implode(', ', array_map(fn ($name) => 'DROP INDEX ' . $grammar->wrap($name), $names)));
                return;
            }
            DB::connection()->getSchemaBuilder()->table($db_table_name, function (Blueprint $blueprint) use ($names) {
                foreach ($names as $name) {
                    $blueprint->dropIndex($name);
                }
            });
        });
    }
}
