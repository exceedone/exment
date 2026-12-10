<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Fresh optimizer statistics of a converted value table (ISS00064, the 1,000,000-row measurement of 2026-12-10).
 *
 * The typed columns are filled by the backfill (hundreds of thousands of UPDATEs) and their indexes made after the
 * cutover. Until the engine samples the table again, the optimizer plans the queries of the typed columns with the
 * statistics of before (columns all NULL, a new index sampled once while it was built). MariaDB then chose the index
 * of a column with few values (status, assignee) and a filter took 1-4 s where MySQL took 0.3 s.
 *
 * What runs (outside any transaction: ANALYZE commits implicitly on MySQL / MariaDB; inside one it is skipped):
 *  - MySQL:      ANALYZE TABLE t                (InnoDB persistent statistics of the table and every index)
 *  - MariaDB:    ANALYZE TABLE t PERSISTENT FOR COLUMNS (typed columns that have an index) INDEXES (their indexes)
 *                - the InnoDB statistics as on MySQL, and the engine-independent statistics with a histogram of
 *                those columns (MariaDB 10.4+ uses them for queries, use_stat_tables=PREFERABLY_FOR_QUERIES, but
 *                collects them only when asked). Limited to the indexed typed columns: collecting reads the table.
 *  - SQL Server: UPDATE STATISTICS t
 * When: right after the cutover (the read switch), and again after the last automatic index of the table was made.
 * A failure is only logged (error class and code, never a message): the statistics are a help, not a step of the
 * conversion. Off with config exment.storage_analyze_after_conversion = false.
 */
final class StorageStatistics
{
    /**
     * Refresh the statistics of the value table of $table.
     *
     * @return string 'analyzed' | 'disabled' | 'in_transaction' | 'no_table' | 'failed'
     */
    public static function refresh(CustomTable $table, string $when): string
    {
        if (!boolval(config('exment.storage_analyze_after_conversion', true))) {
            return 'disabled';
        }
        if (DB::transactionLevel() > 0) {
            // ANALYZE TABLE commits the open transaction on MySQL / MariaDB: never inside one
            return 'in_transaction';
        }
        $db_table_name = getDBTableName($table);
        try {
            if (!DB::connection()->getSchemaBuilder()->hasTable($db_table_name)) {
                return 'no_table';
            }
            $sql = static::statement($table, $db_table_name);
            $start = microtime(true);
            DdlLockTimeout::run(function () use ($sql) {
                if (PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
                    DB::statement($sql);
                } else {
                    // ANALYZE returns a result set (Table, Op, Msg_type, Msg_text): read it, or the next query fails
                    DB::select($sql);
                }
            });
            Log::info('storage: statistics refreshed', ['table_id' => $table->id, 'when' => $when, 'ms' => (int)round((microtime(true) - $start) * 1000)]);
            return 'analyzed';
        } catch (\Throwable $ex) {
            $code = $ex instanceof \Illuminate\Database\QueryException ? PhysicalSchemaManager::dbErrorCode($ex) : null;
            Log::warning('storage: the statistics of the table were not refreshed', ['table_id' => $table->id, 'when' => $when, 'error' => get_class($ex), 'code' => $code]);
            return 'failed';
        }
    }

    /**
     * The statement for the driver of the connection (see the class comment).
     */
    public static function statement(CustomTable $table, string $db_table_name): string
    {
        $grammar = DB::connection()->getQueryGrammar();
        $family = PhysicalSchemaManager::driverFamily();
        if ($family === 'sqlsrv') {
            return 'UPDATE STATISTICS ' . $grammar->wrapTable($db_table_name);
        }
        $sql = 'ANALYZE TABLE ' . $grammar->wrapTable($db_table_name);
        if ($family !== 'mariadb') {
            return $sql;
        }
        [$columns, $indexes] = static::indexedTypedColumns($table, $db_table_name);
        if (empty($columns)) {
            return $sql;
        }
        return $sql . ' PERSISTENT FOR COLUMNS (' . implode(', ', array_map([$grammar, 'wrap'], $columns)) . ')'
            . ' INDEXES (' . implode(', ', array_map([$grammar, 'wrap'], $indexes)) . ')';
    }

    /**
     * The typed columns of the table that lead an index, and those indexes.
     *
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private static function indexedTypedColumns(CustomTable $table, string $db_table_name): array
    {
        $typed = [];
        foreach ($table->custom_columns_cache as $column) {
            if (PhysicalColumnType::of($column) !== null) {
                $typed[PhysicalNaming::stagingColumn($column)] = true;
            }
        }
        $columns = [];
        $indexes = [];
        foreach (DB::connection()->getSchemaBuilder()->getIndexes($db_table_name) as $index) {
            $first = (string)($index['columns'][0] ?? '');
            if (!empty($index['primary']) || !isset($typed[$first])) {
                continue;
            }
            $columns[$first] = $first;
            $indexes[] = (string)$index['name'];
        }
        return [array_values($columns), $indexes];
    }
}
