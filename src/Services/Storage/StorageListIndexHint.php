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
        if (!TableStorage::fromModel($table)->readsPhysical() || PhysicalSchemaManager::driverFamily() !== 'mariadb') {
            return null;
        }
        if (!static::readsLiveRowsWithAFilter($query, $query->from)) {
            return null;
        }
        $index = static::deletedAtIndex($query->from);
        if ($index === null) {
            return null;
        }
        $query->ignoreIndex($index);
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

    /** The name of the index of $table on deleted_at alone, or null. */
    public static function deletedAtIndex(string $table): ?string
    {
        if (!array_key_exists($table, self::$deletedAtIndexes)) {
            $found = null;
            try {
                foreach (DB::connection()->getSchemaBuilder()->getIndexes($table) as $index) {
                    $columns = array_map('strval', (array)($index['columns'] ?? []));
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
