<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Search\NumericIndexColumn;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Make (or drop with --drop) the numeric index columns of the number columns of a site
 * (column_<suuid>_n and its index (column_<suuid>_n, deleted_at, id), NumericIndexColumn).
 *
 * An update never makes them: a site makes them with this command, when it chooses (a quiet time
 * for a large table). Columns: integer, decimal and currency columns with the search index, single
 * valued, of tables that keep their values as JSON; MySQL 8.0+ and MariaDB 10.11+ only.
 *
 * One column at a time: the column is added (VIRTUAL: only its definition), then its index is made
 * in place with writes allowed (ALGORITHM=INPLACE, LOCK=NONE; it reads every row: about 130,000
 * rows a second were measured). Each statement waits at most a short time for the lock of the
 * table (DdlLockTimeout: a busy table is told "try again later" and the next column goes on). When
 * the index cannot be made, the column added is dropped again. Safe to run again: a column that has
 * both is told "exists". --dry-run tells what would be done, the rows and the time to expect, and
 * changes nothing. --drop drops the index and the column (the values are not touched): the sort
 * and the filters go back to the CAST.
 *
 * While an index is made, MySQL 8 shows its progress in performance_schema.events_stages_current
 * (stage/innodb/alter table (read PK and internal sort), WORK_COMPLETED / WORK_ESTIMATED).
 */
class IndexNumericCommand extends Command
{
    /** rows read in a second when the index is made (500,000 rows in 3.7 s, measured) */
    public const ROWS_PER_SECOND = 130000;

    /**
     * @var string
     */
    protected $signature = 'exment:index-numeric
        {table? : table name or id (or --all)}
        {--column=* : column name (more than once); default: every number column with the search index of the table}
        {--all : every table}
        {--dry-run : only tell what would be done, the rows and the time to expect}
        {--drop : drop the numeric index columns (the sort goes back to the CAST)}
        {--allow-lock : when the server refuses to make the index with writes allowed, make it with the table locked (a quiet time)}';

    /**
     * @var string
     */
    protected $description = 'Make the numeric index columns that sort and filter number columns with an index (or drop them with --drop).';

    public function handle(): int
    {
        $drop = boolval($this->option('drop'));
        $dryRun = boolval($this->option('dry-run'));

        if (!$drop && !NumericIndexColumn::engineSupported()) {
            $this->error('This database cannot have them: MySQL 8.0 or later, or MariaDB 10.11 or later, is needed (SQL Server: the sort keeps the CAST). Nothing was changed.');
            return 1;
        }
        if (\Exment::isSqlServer()) {
            $this->info('SQL Server: there are none. Nothing was changed.');
            return 0;
        }

        $tables = $this->tables();
        if ($tables === null) {
            return 1;
        }
        $names = array_map('strval', (array)$this->option('column'));

        $failed = 0;
        $done = 0;
        foreach ($tables as $table) {
            $changed = false;
            foreach ($this->columns($table, $names, $drop) as $column) {
                $outcome = $drop ? $this->dropOne($table, $column, $dryRun) : $this->createOne($table, $column, $dryRun);
                if ($outcome === 'failed') {
                    $failed++;
                } elseif (in_array($outcome, ['created', 'dropped'], true)) {
                    $changed = true;
                    $done++;
                }
            }
            if ($changed) {
                $this->analyze($table);
            }
        }
        System::clearCache();

        if ($dryRun) {
            $this->info('dry run: nothing was changed');
        }
        Log::info('exment:index-numeric', ['drop' => $drop, 'dry_run' => $dryRun, 'changed' => $done, 'failed' => $failed]);
        return $failed > 0 ? 1 : 0;
    }

    /**
     * The tables named (null: none, told).
     *
     * @return array<int, CustomTable>|null
     */
    protected function tables(): ?array
    {
        $name = $this->argument('table');
        if (boolval($this->option('all'))) {
            return CustomTable::query()->orderBy('id')->get()->all();
        }
        if (is_nullorempty($name)) {
            $this->error('Name a table, or give --all.');
            return null;
        }
        $name = strval($name);
        $table = CustomTable::getEloquent(ctype_digit($name) ? intval($name) : $name);
        if (!($table instanceof CustomTable)) {
            $this->error("No table: {$name}");
            return null;
        }
        return [$table];
    }

    /**
     * The columns of a table to look at: the number columns with the search index (--drop: every
     * column that has a numeric index column), only those named with --column when it is given.
     *
     * @param array<int, string> $names
     * @return array<int, CustomColumn>
     */
    protected function columns(CustomTable $table, array $names, bool $drop): array
    {
        $out = [];
        foreach ($table->custom_columns_cache as $column) {
            if (!empty($names) && !in_array(strval($column->column_name), $names, true)) {
                continue;
            }
            if ($drop) {
                if (NumericIndexColumn::kind($column) !== null || NumericIndexColumn::present($column)) {
                    $out[] = $column;
                }
                continue;
            }
            if (NumericIndexColumn::kind($column) !== null && boolval($column->index_enabled)) {
                $out[] = $column;
            }
        }
        if (!empty($names) && empty($out)) {
            $this->warn("{$table->table_name}: no number column with the search index named " . implode(', ', $names));
        }
        return $out;
    }

    /**
     * @return string 'created', 'exists', 'skipped', 'would_create', 'failed'
     */
    protected function createOne(CustomTable $table, CustomColumn $column, bool $dryRun): string
    {
        $label = "{$table->table_name} / {$column->column_name}";
        if (!NumericIndexColumn::isTarget($column)) {
            $this->line("{$label}: skipped (multi valued, or the table reads typed columns)");
            return 'skipped';
        }
        if (!hasTable(getDBTableName($table))) {
            $this->line("{$label}: skipped (no data yet: made with the table)");
            return 'skipped';
        }
        $state = NumericIndexColumn::state($column);
        $rows = NumericIndexColumn::estimatedRows($column);
        $expect = static::expectedSeconds($rows);
        if ($state === 'ready') {
            $this->line("{$label}: exists (" . NumericIndexColumn::name($column) . ')');
            return 'exists';
        }
        $what = $state === 'column_only' ? 'the index' : 'the column and the index';
        if ($state === 'wrong_type') {
            $what = 'the column (of the other type, dropped first) and the index';
        }
        if ($dryRun) {
            $this->line("{$label}: would make {$what} " . NumericIndexColumn::name($column) . " - about {$rows} rows, about {$expect} s");
            return 'would_create';
        }

        $started = microtime(true);
        try {
            $outcome = NumericIndexColumn::create($column, boolval($this->option('allow-lock')));
        } catch (\Throwable $ex) {
            $code = NumericIndexColumn::errorCode($ex);
            $took = round(microtime(true) - $started, 1);
            $this->error("{$label}: failed after {$took} s (database error {$code}); nothing of it is left. " . static::adviceFor($code));
            Log::warning('exment:index-numeric failed', ['table' => strval($table->table_name), 'column' => strval($column->column_name), 'code' => $code]);
            return 'failed';
        }
        $took = round(microtime(true) - $started, 1);
        $this->info("{$label}: {$outcome} - about {$rows} rows, expected about {$expect} s, took {$took} s");
        return $outcome;
    }

    /**
     * @return string 'dropped', 'none', 'would_drop', 'failed'
     */
    protected function dropOne(CustomTable $table, CustomColumn $column, bool $dryRun): string
    {
        $label = "{$table->table_name} / {$column->column_name}";
        if (!hasTable(getDBTableName($table)) || NumericIndexColumn::state($column) === 'none') {
            $this->line("{$label}: none");
            return 'none';
        }
        if ($dryRun) {
            $this->line("{$label}: would drop " . NumericIndexColumn::name($column) . ' and its index');
            return 'would_drop';
        }
        try {
            NumericIndexColumn::drop($column);
        } catch (\Throwable $ex) {
            $code = NumericIndexColumn::errorCode($ex);
            $this->error("{$label}: failed (database error {$code}). " . static::adviceFor($code));
            return 'failed';
        }
        $this->info("{$label}: dropped");
        return 'dropped';
    }

    /** Fresh statistics of the table after its indexes changed. */
    protected function analyze(CustomTable $table): void
    {
        try {
            DB::select('analyze table `' . str_replace('`', '``', DB::getTablePrefix() . getDBTableName($table)) . '`');
        } catch (\Throwable $ex) {
            $this->warn("{$table->table_name}: the statistics were not refreshed (ANALYZE TABLE)");
        }
    }

    /** The seconds to expect for an index of $rows rows. */
    public static function expectedSeconds(int $rows): float
    {
        return round(max(0, $rows) / self::ROWS_PER_SECOND, 1);
    }

    protected static function adviceFor(int $code): string
    {
        switch ($code) {
            case 1205:
                return 'The table was busy (a long query or transaction): run the command again later.';
            case 1799:
                return 'Too many writes while the index was made (innodb_online_alter_log_max_size): run it again when fewer rows are written.';
            case 1845:
            case 1846:
                return 'The server cannot make it with writes allowed: run it again with --allow-lock at a quiet time.';
        }
        return 'See the log of the database.';
    }
}
