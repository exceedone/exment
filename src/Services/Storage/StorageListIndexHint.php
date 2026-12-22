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
 */
final class StorageListIndexHint
{
    public const SOFT_DELETE_COLUMN = 'deleted_at';

    /** @var array<string, string|null> table => the name of its index on deleted_at alone (per process) */
    private static $deletedAtIndexes = [];

    /**
     * Put the hint on the query of the ids of a page of $table, when it applies (see the class comment).
     *
     * @return string|null the index ignored, or null
     */
    public static function apply(Builder $query, CustomTable $table): ?string
    {
        if (isset($query->indexHint) || !is_string($query->from) || $query->from !== getDBTableName($table)) {
            return null;
        }
        $family = PhysicalSchemaManager::driverFamily();
        if (!TableStorage::fromModel($table)->readsPhysical() || !in_array($family, ['mysql', 'mariadb'], true)) {
            return null;
        }
        $sorted = static::readsSortedByAnIndex($query, $query->from);
        if (!$sorted && !($family === 'mariadb' && static::readsLiveRowsWithAFilter($query, $query->from))) {
            return null;
        }
        $index = static::deletedAtIndex($query->from);
        if ($index === null) {
            return null;
        }
        $query->ignoreIndex($index);
        if ($sorted && $family === 'mariadb') {
            // every record, but said of the sorted column: MariaDB then reads its index as a range. Without it, it read the
            // table all the same now and then (1,000,000 rows, the same statement: 0.3 s and 5 s).
            $column = $query->orders[0]['column'];
            $query->where(function ($query) use ($column) {
                $query->whereNull($column)->orWhereNotNull($column);
            });
        }
        return $index;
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

    /** @var array<string, array<int, array<int, string>>> table => the columns of each of its indexes (per process) */
    private static $indexColumns = [];

    /**
     * The columns of each index of a table, without the ones that begin with a mediumtext: they hold its first characters
     * only.
     *
     * @return array<int, array<int, string>>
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
                    $found[] = $columns;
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
