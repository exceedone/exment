<?php

namespace Exceedone\Exment\Services\Search;

use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageListIndexHint;
use Exceedone\Exment\Services\Storage\TableStorage;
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
 * On a table with typed columns also the indexes of the typed columns the summary groups by or adds up: MariaDB read the
 * rows in the order of the index of the group (type index) and looked each one up. 1,000,000 rows, MariaDB 10.11, buffer
 * pool 1 GB, 2026-12-22 (the count of a column by a choice): with the JSON copy (1.8 GB) 80 s -> 9 s, typed columns only
 * 2.5 s (26-40 s when not in memory) -> 0.65 s. Kept: an index that holds every column of the summary (the count of the
 * records by a choice is read from it alone), and the index of a column the query filters by - known only when the
 * statement is compiled, so the grammar leaves it out of the hint (withoutFiltered(), MySqlGrammar::compileIndexHint).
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
     * @param CustomView|null $view the summary view: the columns it groups by and adds up
     * @return string|null the indexes ignored (comma separated), or null
     */
    public static function apply($query, CustomTable $table, ?CustomView $view = null): ?string
    {
        try {
            if (PhysicalSchemaManager::driverFamily() !== 'mariadb') {
                return null;
            }
            return static::applyOn($query, $table, $view);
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
    public static function applyOn($query, CustomTable $table, ?CustomView $view = null): ?string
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
        $ignored = implode(',', array_merge([$index], $view === null ? [] : static::indexesOfTheSummary($table, $view)));
        $query->ignoreIndex($ignored);
        return $ignored;
    }

    /**
     * The indexes of the typed columns of $table the view groups by or adds up, but for one that holds all the summary needs.
     * A table that does not read its typed columns: none (its summary is read as before).
     *
     * @return array<int, string>
     */
    public static function indexesOfTheSummary(CustomTable $table, CustomView $view): array
    {
        if (!TableStorage::fromModel($table)->readsPhysical()) {
            return [];
        }
        $typed = [];
        $others = false;
        foreach ($view->custom_view_columns_cache->concat($view->custom_view_summaries_cache) as $item) {
            $column = isMatchString($item->view_column_type, ConditionType::COLUMN) && isMatchString($item->view_column_table_id, $table->id) ? $item->custom_column : null;
            if ($column instanceof CustomColumn && !$column->isMultipleEnabled() && PhysicalColumnType::of($column) !== null) {
                $typed[PhysicalNaming::stagingColumn($column)] = $column;
            } elseif (!(isMatchString($item->view_column_type, ConditionType::SYSTEM) && isMatchString($item->view_column_table_id, $table->id)
                && isMatchString($item->view_column_target_id, SystemColumn::getOption(['name' => SystemColumn::ID])['id'] ?? null))) {
                // the id is in every index; any other is not
                $others = true;
            }
        }
        $db_table_name = getDBTableName($table);
        $indexes = [];
        foreach ($typed as $pcol => $column) {
            // (column, deleted_at, id); of a long text its first characters only
            $holdsAll = count($typed) === 1 && !$others && PhysicalColumnType::of($column) !== PhysicalColumnType::MEDIUMTEXT;
            // read from the typed column (a text may still be read from the index column of the JSON)
            $read = $column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL) === $pcol;
            if ($read && !$holdsAll && \Schema::hasCustomIndex(\DB::connection()->getTablePrefix() . $db_table_name, $pcol, PhysicalNaming::stagingIndex($column))) {
                $indexes[] = PhysicalNaming::stagingIndex($column);
            }
        }
        return $indexes;
    }

    /**
     * An IGNORE INDEX of applyOn() without the indexes of the typed columns the statement filters by: named in the
     * conditions ($wheres, compiled), or in a join whose table the conditions name (or a join another such join needs).
     * The other joins only look something up for a record that is read anyway. Anything else is returned as it is.
     *
     * @param array<int, array{0: string|null, 1: string}> $joins the name (alias) of the joined table (null: a subquery,
     *     which always counts) and the compiled join
     */
    public static function withoutFiltered(string $indexes, string $wheres, array $joins = []): string
    {
        if (strpos($indexes, PhysicalNaming::STAGING_INDEX_PREFIX) === false) {
            return $indexes;
        }
        $filters = $wheres;
        do {
            $found = false;
            foreach ($joins as $i => [$name, $sql]) {
                if ($name === null || preg_match('/' . preg_quote($name, '/') . '`?\\./i', $filters) === 1) {
                    $filters .= ' ' . $sql;
                    unset($joins[$i]);
                    $found = true;
                }
            }
        } while ($found);
        $left = array_filter(explode(',', $indexes), function ($index) use ($filters) {
            return strpos($index, PhysicalNaming::STAGING_INDEX_PREFIX) !== 0
                || strpos($filters, substr($index, strlen('index_'))) === false;
        });
        // a hint of somebody else that names such an index alone
        return count($left) === 0 ? $indexes : implode(',', $left);
    }
}
