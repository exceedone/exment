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
 *                Then, as a statement of its own, the same for the generated index columns (column_<suuid>) that
 *                lead an index: the filters of string columns (select, ...) read them (PhysicalQueryRouting, D-6), and
 *                MariaDB had no histogram of them. A failure of this second statement keeps the first one's work.
 *  - SQL Server: UPDATE STATISTICS t
 * MariaDB makes a histogram only when the session's histogram_size is not 0 (0 is the default before 10.4, and a
 * server may be set so): for the ANALYZE ... PERSISTENT statements the session gets histogram_size =
 * DEFAULT_HISTOGRAM_SIZE when it is 0, and its value back afterwards. use_stat_tables needs no change for the
 * collection (PERSISTENT FOR collects with any value); whether the optimizer of the other sessions reads the
 * statistics is the server's setting (exment:storage-reindex shows it).
 * ANALYZE TABLE reports a failure as a result row (Msg_type 'error'), not as an error of the statement: on MariaDB
 * the rows are read, and a statement whose rows have an error, or a PERSISTENT statement without the row
 * "Engine-independent statistics collected", counts as failed. On MySQL the rows are not judged (as before).
 * Only the columns that lead an index are named: a typed column without an index (a select column such as a
 * status: its filter reads the generated index column, PhysicalQueryRouting, D-6) gets no histogram; its
 * generated index column does.
 * What the last refresh of a table did is kept for the process (lastReport(); exment:storage-reindex prints it,
 * with what mysql.column_stats holds when the user of the app may read it - collected()).
 * When: right after the cutover (the read switch), and again after the last automatic index of the table was made.
 * A failure is only logged (error class and code, never a message): the statistics are a help, not a step of the
 * conversion. Off with config exment.storage_analyze_after_conversion = false.
 */
final class StorageStatistics
{
    /** The histogram_size given to the session for the ANALYZE ... PERSISTENT statements when it is 0 (MariaDB). */
    public const DEFAULT_HISTOGRAM_SIZE = 254;

    /** @var array<int, array<string, mixed>> table id => the report of its last refresh in this process */
    private static $reports = [];

    /**
     * Refresh the statistics of the value table of $table.
     *
     * @return string 'analyzed' | 'disabled' | 'in_transaction' | 'no_table' | 'failed'
     */
    public static function refresh(CustomTable $table, string $when): string
    {
        return (string)static::refreshReport($table, $when)['outcome'];
    }

    /**
     * Refresh the statistics of the value table of $table, and say what was done: the outcome as refresh(), the SET
     * statements run before (session), and per statement its kind ('table' | 'typed' | 'generated'), the columns it
     * names, whether it ran without error (ok), whether MariaDB reported the engine-independent statistics collected,
     * the error (a database code, 'result_error' or 'not_collected') and, when it failed, its result rows.
     *
     * @return array{outcome: string, when: string, session: array<int, string>, statements: array<int, array{kind: string, columns: array<int, string>, ok: bool, collected: bool, error: string|null, messages: array<int, string>}>}
     */
    public static function refreshReport(CustomTable $table, string $when): array
    {
        $report = ['outcome' => 'failed', 'when' => $when, 'session' => [], 'statements' => []];
        if (!boolval(config('exment.storage_analyze_after_conversion', true))) {
            $report['outcome'] = 'disabled';
            return $report;
        }
        if (DB::transactionLevel() > 0) {
            // ANALYZE TABLE commits the open transaction on MySQL / MariaDB: never inside one
            $report['outcome'] = 'in_transaction';
            return $report;
        }
        $db_table_name = getDBTableName($table);
        $restore = [];
        try {
            if (!DB::connection()->getSchemaBuilder()->hasTable($db_table_name)) {
                $report['outcome'] = 'no_table';
                return $report;
            }
            $family = PhysicalSchemaManager::driverFamily();
            $plan = static::plan($table, $db_table_name);
            $persistent = array_filter($plan, function (array $p): bool {
                return $p['kind'] !== 'table';
            });
            if (!empty($persistent)) {
                [$set, $restore] = static::sessionSettings($family, static::currentSession());
                foreach ($set as $sql) {
                    DB::statement($sql);
                }
                $report['session'] = $set;
            }
            $start = microtime(true);
            foreach ($plan as $i => $p) {
                $entry = ['kind' => $p['kind'], 'columns' => $p['columns'], 'ok' => false, 'collected' => false, 'error' => null, 'messages' => []];
                try {
                    $rows = static::run($p['sql']);
                    if ($family === 'mariadb') {
                        $result = static::readResult($rows, $p['kind'] !== 'table');
                        $entry['collected'] = $result['collected'];
                        $entry['error'] = $result['error'];
                        if ($result['error'] !== null) {
                            $entry['messages'] = $result['messages'];
                        }
                    }
                } catch (\Illuminate\Database\QueryException $ex) {
                    $entry['error'] = PhysicalSchemaManager::dbErrorCode($ex);
                    if ($i === 0) {
                        $report['statements'][] = $entry;
                        throw $ex;
                    }
                }
                $entry['ok'] = $entry['error'] === null;
                $report['statements'][] = $entry;
                if (!$entry['ok']) {
                    if ($i === 0) {
                        // the statistics of the table were not refreshed
                        throw new \RuntimeException('ANALYZE: ' . $entry['error']);
                    }
                    // the histograms of the generated index columns: only a help on top of the first statement
                    Log::warning('storage: the histograms of the index columns were not collected', ['table_id' => $table->id, 'when' => $when, 'code' => $entry['error']]);
                }
            }
            Log::info('storage: statistics refreshed', ['table_id' => $table->id, 'when' => $when, 'ms' => (int)round((microtime(true) - $start) * 1000)]);
            $report['outcome'] = 'analyzed';
        } catch (\Throwable $ex) {
            $code = $ex instanceof \Illuminate\Database\QueryException ? PhysicalSchemaManager::dbErrorCode($ex) : ($report['statements'][0]['error'] ?? null);
            Log::warning('storage: the statistics of the table were not refreshed', ['table_id' => $table->id, 'when' => $when, 'error' => get_class($ex), 'code' => $code]);
            $report['outcome'] = 'failed';
        } finally {
            foreach ($restore as $sql) {
                try {
                    DB::statement($sql);
                } catch (\Throwable $ex) {
                    // the session keeps the value given for the statistics: it only shapes the next ANALYZE
                }
            }
        }
        static::$reports[(int)$table->id] = $report;
        return $report;
    }

    /**
     * The report of the last refresh of $table in this process (refreshReport()), or null.
     *
     * @return array<string, mixed>|null
     */
    public static function lastReport(CustomTable $table): ?array
    {
        return static::$reports[(int)$table->id] ?? null;
    }

    /**
     * The SET statements to run before the ANALYZE ... PERSISTENT statements, and those that put the values back.
     * MariaDB with histogram_size 0 gets DEFAULT_HISTOGRAM_SIZE (with 0 MariaDB collects no histogram); an unknown
     * value (null) leaves the session as it is. Other engines: nothing.
     *
     * @param array{histogram_size?: int|null} $current the session's values
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    public static function sessionSettings(string $family, array $current): array
    {
        if ($family !== 'mariadb') {
            return [[], []];
        }
        $size = $current['histogram_size'] ?? null;
        if ($size === null || $size > 0) {
            return [[], []];
        }
        return [
            ['SET SESSION histogram_size = ' . self::DEFAULT_HISTOGRAM_SIZE],
            ['SET SESSION histogram_size = ' . intval($size)],
        ];
    }

    /** @return array{histogram_size: int|null} */
    private static function currentSession(): array
    {
        if (PhysicalSchemaManager::driverFamily() !== 'mariadb') {
            return ['histogram_size' => null];
        }
        try {
            $row = DB::selectOne('SELECT @@SESSION.histogram_size AS histogram_size');
            return ['histogram_size' => isset($row->histogram_size) ? intval($row->histogram_size) : null];
        } catch (\Throwable $ex) {
            return ['histogram_size' => null];
        }
    }

    /**
     * Judge the result rows of one ANALYZE statement (MariaDB): an error row ('result_error'), or - for a PERSISTENT
     * statement - no row saying the engine-independent statistics were collected ('not_collected').
     *
     * @param array<int, mixed> $rows the rows of the statement (objects or arrays with Msg_type, Msg_text)
     * @return array{error: string|null, collected: bool, messages: array<int, string>}
     */
    public static function readResult(array $rows, bool $persistent): array
    {
        $error = false;
        $collected = false;
        $messages = [];
        foreach ($rows as $row) {
            $row = array_change_key_case((array)$row, CASE_LOWER);
            $type = strtolower(strval($row['msg_type'] ?? ''));
            $text = strval($row['msg_text'] ?? '');
            $messages[] = $type . ': ' . $text;
            if ($type === 'error') {
                $error = true;
            }
            if (stripos($text, 'Engine-independent statistics collected') !== false) {
                $collected = true;
            }
        }
        return [
            'error' => $error ? 'result_error' : ($persistent && !$collected ? 'not_collected' : null),
            'collected' => $collected,
            'messages' => $messages,
        ];
    }

    /**
     * What the database holds about the histograms of the value table of $table (MariaDB: mysql.column_stats), for
     * exment:storage-reindex and the tests. null: not MariaDB, or the user of the app may not read
     * mysql.column_stats (GRANT SELECT ON mysql.column_stats to see it).
     *
     * @return array<string, array{histogram: bool, hist_type: string|null, hist_size: int}>|null column => its row
     */
    public static function collected(CustomTable $table): ?array
    {
        if (PhysicalSchemaManager::driverFamily() !== 'mariadb') {
            return null;
        }
        $name = DB::connection()->getTablePrefix() . getDBTableName($table);
        try {
            $rows = DB::select('SELECT column_name, hist_size, hist_type, histogram IS NOT NULL AS has_histogram FROM mysql.column_stats WHERE db_name = DATABASE() AND table_name = ?', [$name]);
        } catch (\Throwable $ex) {
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            $row = array_change_key_case((array)$row, CASE_LOWER);
            $size = intval($row['hist_size'] ?? 0);
            $out[strval($row['column_name'])] = [
                'histogram' => boolval($row['has_histogram'] ?? false) && $size > 0,
                'hist_type' => isset($row['hist_type']) ? strval($row['hist_type']) : null,
                'hist_size' => $size,
            ];
        }
        return $out;
    }

    /**
     * The settings of the server that decide whether the optimizer reads the statistics (MariaDB; for
     * exment:storage-reindex). Empty when not MariaDB or not readable.
     *
     * @return array<string, string>
     */
    public static function serverSettings(): array
    {
        if (PhysicalSchemaManager::driverFamily() !== 'mariadb') {
            return [];
        }
        try {
            $row = (array)DB::selectOne('SELECT @@version AS version, @@GLOBAL.use_stat_tables AS use_stat_tables, @@GLOBAL.optimizer_use_condition_selectivity AS optimizer_use_condition_selectivity, @@GLOBAL.histogram_size AS histogram_size, @@GLOBAL.histogram_type AS histogram_type');
        } catch (\Throwable $ex) {
            return [];
        }
        return array_map('strval', $row);
    }

    /**
     * One statement; ANALYZE returns a result set (Table, Op, Msg_type, Msg_text): read it, or the next query fails.
     *
     * @return array<int, mixed> the result rows (none on SQL Server)
     */
    private static function run(string $sql): array
    {
        return DdlLockTimeout::run(function () use ($sql) {
            if (PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
                DB::statement($sql);
                return [];
            }
            return DB::select($sql);
        });
    }

    /**
     * The first statement for the driver of the connection (see the class comment).
     */
    public static function statement(CustomTable $table, string $db_table_name): string
    {
        return static::statements($table, $db_table_name)[0];
    }

    /**
     * The statements for the driver of the connection, in order (see the class comment).
     *
     * @return array<int, string>
     */
    public static function statements(CustomTable $table, string $db_table_name): array
    {
        return array_column(static::plan($table, $db_table_name), 'sql');
    }

    /**
     * The statements with what they name (buildPlan()).
     *
     * @return array<int, array{sql: string, kind: string, columns: array<int, string>}>
     */
    private static function plan(CustomTable $table, string $db_table_name): array
    {
        $grammar = DB::connection()->getQueryGrammar();
        $family = PhysicalSchemaManager::driverFamily();
        [$typed, $typedIndexes, $generated, $generatedIndexes] = $family === 'mariadb'
            ? static::indexedColumns($table, $db_table_name) : [[], [], [], []];
        return static::buildPlan($family, $grammar->wrapTable($db_table_name), [$grammar, 'wrap'], $typed, $typedIndexes, $generated, $generatedIndexes);
    }

    /**
     * The statements from names (no database access).
     *  - sqlsrv:  UPDATE STATISTICS t
     *  - mysql:   ANALYZE TABLE t
     *  - mariadb: ANALYZE TABLE t [PERSISTENT FOR COLUMNS (typed) INDEXES (their indexes)], and when there are
     *             any, ANALYZE TABLE t PERSISTENT FOR COLUMNS (generated) INDEXES (their indexes)
     *
     * @param callable(string): string $wrap
     * @param array<int, string> $typed
     * @param array<int, string> $typedIndexes
     * @param array<int, string> $generated
     * @param array<int, string> $generatedIndexes
     * @return array<int, string>
     */
    public static function buildStatements(string $family, string $wrappedTable, callable $wrap, array $typed, array $typedIndexes, array $generated, array $generatedIndexes): array
    {
        return array_column(static::buildPlan($family, $wrappedTable, $wrap, $typed, $typedIndexes, $generated, $generatedIndexes), 'sql');
    }

    /**
     * buildStatements() with what each statement names: kind 'table' (the table and its indexes only), 'typed' (also
     * the histograms of the typed columns) or 'generated' (the histograms of the generated index columns), and the
     * columns.
     *
     * @param callable(string): string $wrap
     * @param array<int, string> $typed
     * @param array<int, string> $typedIndexes
     * @param array<int, string> $generated
     * @param array<int, string> $generatedIndexes
     * @return array<int, array{sql: string, kind: string, columns: array<int, string>}>
     */
    public static function buildPlan(string $family, string $wrappedTable, callable $wrap, array $typed, array $typedIndexes, array $generated, array $generatedIndexes): array
    {
        if ($family === 'sqlsrv') {
            return [['sql' => 'UPDATE STATISTICS ' . $wrappedTable, 'kind' => 'table', 'columns' => []]];
        }
        $sql = 'ANALYZE TABLE ' . $wrappedTable;
        if ($family !== 'mariadb') {
            return [['sql' => $sql, 'kind' => 'table', 'columns' => []]];
        }
        $out = [empty($typed)
            ? ['sql' => $sql, 'kind' => 'table', 'columns' => []]
            : ['sql' => static::persistentFor($sql, $wrap, $typed, $typedIndexes), 'kind' => 'typed', 'columns' => array_values($typed)]];
        if (!empty($generated)) {
            $out[] = ['sql' => static::persistentFor($sql, $wrap, $generated, $generatedIndexes), 'kind' => 'generated', 'columns' => array_values($generated)];
        }
        return $out;
    }

    /**
     * @param callable(string): string $wrap
     * @param array<int, string> $columns
     * @param array<int, string> $indexes
     */
    private static function persistentFor(string $sql, callable $wrap, array $columns, array $indexes): string
    {
        return $sql . ' PERSISTENT FOR COLUMNS (' . implode(', ', array_map($wrap, $columns)) . ')'
            . ' INDEXES (' . implode(', ', array_map($wrap, $indexes)) . ')';
    }

    /**
     * The typed columns of the table that lead an index and those indexes, then the same for the generated index
     * columns (column_<suuid>) of the table's columns.
     *
     * @return array{0: array<int, string>, 1: array<int, string>, 2: array<int, string>, 3: array<int, string>}
     */
    private static function indexedColumns(CustomTable $table, string $db_table_name): array
    {
        $typed = [];
        $generated = [];
        foreach ($table->custom_columns_cache as $column) {
            if (PhysicalColumnType::of($column) !== null) {
                $typed[PhysicalNaming::stagingColumn($column)] = true;
            }
            $generated[PhysicalNaming::virtualColumn($column)] = true;
        }
        $typedColumns = [];
        $typedIndexes = [];
        $generatedColumns = [];
        $generatedIndexes = [];
        foreach (DB::connection()->getSchemaBuilder()->getIndexes($db_table_name) as $index) {
            $first = (string)($index['columns'][0] ?? '');
            if (!empty($index['primary'])) {
                continue;
            }
            if (isset($typed[$first])) {
                $typedColumns[$first] = $first;
                $typedIndexes[] = (string)$index['name'];
            } elseif (isset($generated[$first])) {
                $generatedColumns[$first] = $first;
                $generatedIndexes[] = (string)$index['name'];
            }
        }
        return [array_values($typedColumns), $typedIndexes, array_values($generatedColumns), $generatedIndexes];
    }
}
