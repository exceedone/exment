<?php

namespace Exceedone\Exment\Services\Search;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageListIndexHint;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The GROUP BY of a summary view (the summary list and the chart of a summary view) on MariaDB:
 * `IGNORE INDEX (<the index of deleted_at alone>)` on the table it reads.
 *
 * A summary reads every row that is not deleted. MariaDB read them through the index of deleted_at
 * (custom_values_deleted_at_index, `deleted_at IS NULL`: type range) and looked each row up by its primary key,
 * which is slower than reading the table in the order of the primary key. 100,000 rows, MariaDB 10.11, 2026-12-19
 * (a summary "month x select", the median of 5): JSON table 2,741 ms -> 1,759 ms, the same table with typed columns
 * 3,395 ms -> 2,168 ms with the hint (type ALL). The larger rows of a table with typed columns made the lookups
 * slower still (the table no longer fit the buffer pool).
 *
 * The result is the same: the hint changes how the rows are read, not which. Only the main table of the query
 * (not a joined table, not the subquery of a child table), only on MariaDB (MySQL, SQL Server: as before), only
 * when the table has an index on deleted_at alone (StorageListIndexHint::deletedAtIndex). Any trouble: no hint.
 */
final class SummaryIndexHint
{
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
            if (PhysicalSchemaManager::driverFamily() !== 'mariadb') {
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
        $index = StorageListIndexHint::deletedAtIndex($db_table_name);
        if ($index === null) {
            return null;
        }
        $query->ignoreIndex($index);
        return $index;
    }
}
