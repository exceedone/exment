<?php

namespace Exceedone\Exment\Services\Search;

use Exceedone\Exment\Model\CustomTable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The GROUP BY of a summary view (the summary list and the chart of a summary view) on MariaDB:
 * `IGNORE INDEX (<the index of deleted_at alone>)` on the table it reads.
 *
 * A summary reads every row that is not deleted. MariaDB read them through the index of deleted_at
 * (custom_values_deleted_at_index, `deleted_at IS NULL`: type range) and looked each row up by its primary key,
 * which is slower than reading the table in the order of the primary key. 100,000 rows, MariaDB 10.11, 2026-12-19
 * (a summary "month x select", the median of 5): 2,741 ms -> 1,759 ms with the hint (type ALL).
 *
 * The result is the same: the hint changes how the rows are read, not which. Only the main table of the query
 * (not a joined table, not the subquery of a child table), only on MariaDB (MySQL, SQL Server: as before), only
 * when the table has an index on deleted_at alone. Any trouble: no hint.
 */
final class SummaryIndexHint
{
    public const SOFT_DELETE_COLUMN = 'deleted_at';

    /** @var array<string, string|null> table => the name of its index on deleted_at alone (per process) */
    private static $deletedAtIndexes = [];

    /** @var bool|null whether the connection is MariaDB (per process) */
    private static $mariadb;

    /**
     * Put the hint on the query of a summary of $table, when it applies.
     *
     * @param mixed $query the query of the summary: an Eloquent or a query builder, or the model of the grid
     *     (ExmentAdminCore\Admin\Grid\Model, which passes the call on to the builder of the table)
     * @return string|null the index ignored, or null
     */
    public static function apply($query, CustomTable $table): ?string
    {
        try {
            if (!static::isMariaDB()) {
                return null;
            }
            return static::applyOn($query, $table);
        } catch (\Throwable $ex) {
            return null;
        }
    }

    /**
     * The hint itself, whatever the database (apply() asks for MariaDB first). Public for the tests, which run on
     * MySQL too: MySQL reads the same hint.
     *
     * @param mixed $query
     */
    public static function applyOn($query, CustomTable $table): ?string
    {
        $db_table_name = getDBTableName($table);
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : ($query instanceof QueryBuilder ? $query : null);
        if ($base !== null && (isset($base->indexHint) || $base->from !== $db_table_name)) {
            return null;
        }
        $index = static::deletedAtIndex($db_table_name);
        if ($index === null) {
            return null;
        }
        $query->ignoreIndex($index);
        return $index;
    }

    /** Whether the connection is MariaDB (asked once per process). */
    public static function isMariaDB(): bool
    {
        if (!isset(self::$mariadb)) {
            $connection = DB::connection();
            $driver = $connection->getDriverName();
            if ($driver === 'mariadb') {
                self::$mariadb = true;
            } elseif ($driver !== 'mysql') {
                self::$mariadb = false;
            } else {
                try {
                    // Exment's connection (ConnectionTrait) asks the server for its version
                    self::$mariadb = method_exists($connection, 'isMariaDB') && boolval($connection->isMariaDB());
                } catch (\Throwable $ex) {
                    return false; // not kept: asked again next time
                }
            }
        }
        return self::$mariadb;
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

    /** Forget what was found (tests, a table whose indexes changed). */
    public static function forget(): void
    {
        self::$deletedAtIndexes = [];
        self::$mariadb = null;
    }
}
