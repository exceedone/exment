<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The page of a list of a converted table on MariaDB: `IGNORE INDEX (<the index of deleted_at alone>)` (ISS00064).
 *
 * 1,000,000 rows, MariaDB 10.11.19, 2026-12-12, after the indexes became (column, deleted_at, id) (#2911): a
 * filter on three columns (status, owner, amount) still read 40,000-125,000 rows by an index_merge (intersect) of
 * the index of deleted_at alone (custom_values_deleted_at_index, 2 values) and (column_<status>, deleted_at, id):
 * 0.78 s for the page. InnoDB estimates `deleted_at IS NULL` at about half of the table, so MariaDB believes the
 * intersection halves the rows; that index has the shortest key, so it is tried first. The page without that index
 * (IGNORE INDEX, or index_merge_intersection=off): 0.001 s - the primary key read backwards or the index of the
 * filter, stopping after the page.
 *
 * Only for the page (the ids of the page, ExtendedBuilder::executeQuery), not the count: the count without that
 * index became a scan of the table (2.9 s against 0.78 s), so the count is left to the optimizer. Only when:
 *  - the database is MariaDB (MySQL does not intersect them: its pages took 0.3 s with or without);
 *  - the table reads its typed columns (converted, TableStorage::readsPhysical): every index of a filter there has
 *    deleted_at in it, so the index of deleted_at alone serves no filter of a page;
 *  - the query reads the rows not deleted (`deleted_at IS NULL`) and has at least one other condition, and no other
 *    condition on deleted_at (the trash, `deleted_at IS NOT NULL`, keeps the index);
 *  - the table has an index on deleted_at alone.
 *
 * And, on MySQL too, for a page of the whole table sorted by a column (readsSortedByAnIndex()): "order by day desc, id asc",
 * which the API writes, is no order of an index, so the database sorts every row, and it read the rows through the index
 * of deleted_at, looking each one up. 1,000,000 rows, 2026-12-22: 1.7 s on a JSON table and in 7.3, 5.6-7.9 s on a table with
 * typed columns and the JSON copy that does not fit in the memory (MySQL 8.4, 1 GB). Without that index the whole
 * page is read from the index of the column (column, deleted_at, id): 0.3 s, the same rows in the same order.
 *
 * And the index of the column a page is sorted by is not walked when it would meet few of the records of the page
 * (indexesNotToWalk()): with a condition that few records meet, it looks up nearly every record of the table one by one.
 * 100,000 rows with typed columns and the JSON copy (288 MB, MariaDB 10.11, buffer pool 256 MB), 2026-12-25: a word of 5
 * records, sorted by a day: 4.4 s, and 2.1 s without that index (7.3: 2.0 s).
 *
 * The index of the time of change (CHANGED_TIME_INDEX) is for the list without any other condition: how many records meet a
 * condition does not say where they are. The ids of a page of 20, the same table: 100 to 1,000 records spread over it took
 * 0.04-0.7 s with the index and 1.2-1.9 s without; as many, all among the ones changed the longest ago ("the finished ones
 * only"), 2.2-3.6 s with it and 1.5-1.7 s without.
 */
final class StorageListIndexHint
{
    public const SOFT_DELETE_COLUMN = 'deleted_at';

    /** The index of a table with typed columns and the JSON copy for its list sorted by the time of change (StorageAutoIndexer::ensureChangedTimeIndex()). */
    public const CHANGED_TIME_INDEX = 'custom_values_updated_at_index';

    /**
     * How many times the records up to the end of the page must meet the conditions for the index of the sort to be
     * walked: it looks up about (records of the table) * (records to the end of the page) / (records that meet them).
     */
    public const FEW_RECORDS_FACTOR = 3;

    /** @var array<string, string|null> table => the name of its index on deleted_at alone (per process) */
    private static $deletedAtIndexes = [];

    /**
     * Put the hint on the query of the ids of a page of $table, when it applies (see the class comment).
     *
     * @param int|null $total how many records meet the conditions, when it is known (they were counted for the page links)
     * @param int $upTo how many of them are read to the end of the page
     * @return string|null the indexes ignored (comma separated), or null
     */
    public static function apply(Builder $query, CustomTable $table, ?int $total = null, int $upTo = 0): ?string
    {
        if (isset($query->indexHint) || !is_string($query->from) || $query->from !== getDBTableName($table)) {
            return null;
        }
        $family = PhysicalSchemaManager::driverFamily();
        if (!in_array($family, ['mysql', 'mariadb'], true)) {
            return null;
        }
        $physical = TableStorage::fromModel($table)->readsPhysical();
        $ignored = static::indexesNotToWalk($query, $query->from, $physical, $total, $upTo);
        $sorted = $physical && static::readsSortedByAnIndex($query, $query->from);
        if ($sorted || ($physical && $family === 'mariadb' && static::readsLiveRowsWithAFilter($query, $query->from))) {
            $index = static::deletedAtIndex($query->from);
            if ($index !== null) {
                array_unshift($ignored, $index);
            }
        }
        if (count($ignored) === 0) {
            return null;
        }
        $ignored = implode(',', $ignored);
        $query->ignoreIndex($ignored);
        if ($sorted && $family === 'mariadb') {
            // every record, but said of the sorted column: MariaDB then reads its index as a range. Without it, it read the
            // table all the same now and then (1,000,000 rows, the same statement: 0.3 s and 5 s).
            $column = $query->orders[0]['column'];
            $query->where(function ($query) use ($column) {
                $query->whereNull($column)->orWhereNotNull($column);
            });
        }
        return $ignored;
    }

    /** The column of the table a query is sorted by first, or null (an expression). The list writes it as SQL: "`table`.`column` desc". */
    private static function firstSortedColumn(Builder $query, string $table): ?string
    {
        $order = array_values((array)$query->orders)[0] ?? [];
        $column = $order['column'] ?? null;
        if ($column === null && preg_match('/^\s*((?:`?\w+`?\.)?`?\w+`?)(?:\s+(?:asc|desc))?\s*(?:,|$)/i', strval($order['sql'] ?? ''), $m) === 1) {
            $column = $m[1];
        }
        if (!is_string($column)) {
            return null;
        }
        $parts = explode('.', str_replace('`', '', $column));
        return count($parts) === 1 || (count($parts) === 2 && $parts[0] === $table) ? end($parts) : null;
    }

    /**
     * The indexes that begin with the column a page is sorted by, when the page has a condition on something else:
     *  - the index of the time of change, on any table and however many records meet the conditions (see the class comment);
     *  - another one when few records meet the conditions ($total, FEW_RECORDS_FACTOR), on a table that reads its typed
     *    columns, and no condition is on the sorted column itself (the index finds the records then).
     *
     * @return array<int, string>
     */
    public static function indexesNotToWalk(Builder $query, string $table, bool $physical, ?int $total, int $upTo): array
    {
        $column = static::firstSortedColumn($query, $table);
        if ($column === null || $column === 'id' || !empty($query->groups) || !empty($query->unions)) {
            return [];
        }
        $conditions = array_filter((array)$query->wheres, fn (array $where): bool => !static::isDeletedAt($where, $table));
        if (count($conditions) === 0 && empty($query->joins)) {
            return [];
        }
        $changedTime = $column === 'updated_at'
            && (!empty($query->joins) || count(array_filter($conditions, fn (array $where): bool => !static::isOnlyOn($where, $table, $column))) > 0);
        $few = $physical && $total !== null && $upTo > 0 && $total <= $upTo * self::FEW_RECORDS_FACTOR
            && stripos($query->getGrammar()->compileWheres($query), $column) === false;
        if (!$changedTime && !$few) {
            return [];
        }
        $names = [];
        foreach (static::indexesOf($table) as $name => $columns) {
            if ($columns[0] === $column && ($name === self::CHANGED_TIME_INDEX ? $changedTime : $few) && preg_match('/^[A-Za-z0-9_$]+$/', $name)) {
                $names[] = $name;
            }
        }
        return $names;
    }

    /**
     * Whether a condition is on this column and nothing else (a nested one: every one in it).
     *
     * @param array<string, mixed> $where
     */
    private static function isOnlyOn(array $where, string $table, string $column): bool
    {
        if (($where['type'] ?? null) === 'Nested') {
            foreach ((array)$where['query']->wheres as $inner) {
                if (!static::isOnlyOn($inner, $table, $column)) {
                    return false;
                }
            }
            return true;
        }
        $on = $where['column'] ?? null;
        return is_string($on) && in_array(str_replace('`', '', $on), [$column, $table . '.' . $column], true);
    }

    /**
     * Whether the query has `deleted_at IS NULL` at its top level, at least one other condition, and no other
     * condition on deleted_at at any level.
     */
    public static function readsLiveRowsWithAFilter(Builder $query, string $table): bool
    {
        $live = false;
        $others = 0;
        foreach ((array)$query->wheres as $where) {
            if (static::isDeletedAt($where, $table)) {
                if (($where['type'] ?? null) !== 'Null' || ($where['boolean'] ?? 'and') !== 'and') {
                    return false;
                }
                $live = true;
                continue;
            }
            if (static::mentionsDeletedAt($where, $table)) {
                return false;
            }
            $others++;
        }
        return $live && $others > 0;
    }

    /**
     * Whether the query is a page (a limit, only the id selected) of every row that is not deleted, sorted by one column
     * and then by the id, and an index of the table holds all it needs: it begins with that column and has deleted_at
     * (the id is in every index). A query with any other condition, with a join or a group is left to the optimizer: its
     * condition may read an index of its own.
     */
    public static function readsSortedByAnIndex(Builder $query, string $table): bool
    {
        $orders = array_values((array)$query->orders);
        if ($query->limit === null || !empty($query->joins) || !empty($query->groups) || !empty($query->unions) || count($orders) === 0 || count($orders) > 2
            || count((array)$query->wheres) !== 1) {
            return false;
        }
        $where = array_values((array)$query->wheres)[0];
        if (!static::isDeletedAt($where, $table) || ($where['type'] ?? null) !== 'Null') {
            return false;
        }
        $plain = fn ($name): ?string => is_string($name) ? (strpos($name, $table . '.') === 0 ? substr($name, strlen($table) + 1) : $name) : null;
        foreach ((array)$query->columns as $column) {
            if (preg_replace('/ as \w+$/i', '', strval($plain($column))) !== 'id') {
                return false;
            }
        }
        $sorted = $plain($orders[0]['column'] ?? null);
        if ($sorted === null || $sorted === 'id' || (isset($orders[1]) && $plain($orders[1]['column'] ?? null) !== 'id')) {
            return false;
        }
        foreach (static::indexesOf($table) as $columns) {
            if ($columns[0] === $sorted && in_array(self::SOFT_DELETE_COLUMN, $columns, true)) {
                return true;
            }
        }
        return false;
    }

    /** @var array<string, array<string, array<int, string>>> table => name => the columns of each of its indexes (per process) */
    private static $indexColumns = [];

    /**
     * The columns of each index of a table, without the ones that begin with a mediumtext: they hold its first characters
     * only.
     *
     * @return array<string, array<int, string>> name => columns
     */
    private static function indexesOf(string $table): array
    {
        if (!isset(self::$indexColumns[$table])) {
            $schema = DB::connection()->getSchemaBuilder();
            $types = array_column($schema->getColumns($table), 'type_name', 'name');
            $found = [];
            foreach ($schema->getIndexes($table) as $index) {
                $columns = array_map('strval', (array)$index['columns']);
                if (count($columns) > 0 && strtolower(strval($types[$columns[0]] ?? '')) !== 'mediumtext') {
                    $found[strval($index['name'])] = $columns;
                }
            }
            self::$indexColumns[$table] = $found;
        }
        return self::$indexColumns[$table];
    }

    /** The name of the index of $table on deleted_at alone, or null. */
    public static function deletedAtIndex(string $table): ?string
    {
        if (!array_key_exists($table, self::$deletedAtIndexes)) {
            $found = null;
            try {
                foreach (DB::connection()->getSchemaBuilder()->getIndexes($table) as $index) {
                    $columns = array_map('strval', (array)$index['columns']);
                    if ($columns === [self::SOFT_DELETE_COLUMN] && empty($index['primary']) && empty($index['unique'])
                        && preg_match('/^[A-Za-z0-9_$]+$/', strval($index['name']))) {
                        $found = strval($index['name']);
                        break;
                    }
                }
            } catch (\Throwable $ex) {
                return null; // not kept: asked again next time
            }
            self::$deletedAtIndexes[$table] = $found;
        }
        return self::$deletedAtIndexes[$table];
    }

    /** Forget the indexes found (tests, a table whose indexes changed). */
    public static function forget(): void
    {
        self::$deletedAtIndexes = [];
        self::$indexColumns = [];
    }

    /**
     * @param array<string, mixed> $where
     */
    private static function isDeletedAt(array $where, string $table): bool
    {
        $column = $where['column'] ?? null;
        return is_string($column) && in_array(str_replace('`', '', $column), [self::SOFT_DELETE_COLUMN, $table . '.' . self::SOFT_DELETE_COLUMN], true);
    }

    /**
     * Whether a condition (a nested one included) is on deleted_at, or cannot be read (raw SQL naming it).
     *
     * @param array<string, mixed> $where
     */
    private static function mentionsDeletedAt(array $where, string $table): bool
    {
        if (static::isDeletedAt($where, $table)) {
            return true;
        }
        if (isset($where['query']) && $where['query'] instanceof Builder && ($where['type'] ?? null) === 'Nested') {
            foreach ((array)$where['query']->wheres as $inner) {
                if (static::mentionsDeletedAt($inner, $table)) {
                    return true;
                }
            }
        }
        if (isset($where['sql']) && is_string($where['sql']) && stripos($where['sql'], self::SOFT_DELETE_COLUMN) !== false) {
            return true;
        }
        return false;
    }
}
