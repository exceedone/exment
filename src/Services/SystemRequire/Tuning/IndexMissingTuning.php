<?php

namespace Exceedone\Exment\Services\SystemRequire\Tuning;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Model\CustomColumn;

/**
 * A column with "search index" has a column of its own in the table of the data
 * (column_<suuid>, made from the JSON) and an index on it (index_column_<suuid>) (ISS02823).
 * When one of them is missing (a restore, a failed change), filtering and sorting by the column
 * read every row although the setting says it is indexed. "exment:patchdata alter_index_all" makes them again.
 * SQL Server: Exment makes the column only, never the index (SqlServerGrammar::compileAlterIndexColumn), so only a column
 * that is missing is told.
 */
class IndexMissingTuning extends TuningBase
{
    /** @var array<string>|null "table / column" without their index */
    protected $missing;

    protected function key(): string
    {
        return 'index_missing';
    }

    /**
     * @return array<string>
     */
    public function missing(): array
    {
        if (isset($this->missing)) {
            return $this->missing;
        }
        $this->missing = [];
        // the names of the indexes of each table, read once per table (Schema::hasCustomIndex
        // asks the database whether the table exists and reads its indexes for every column)
        $indexes = [];
        // MySQL and MariaDB: the columns and the indexes of every table of the data in two
        // queries (a site has a table for each custom table: two queries for each was slow)
        $maps = static::schemaMaps();
        $withIndex = !\Exment::isSqlServer();
        try {
            foreach (CustomColumn::indexEnabled()->get() as $column) {
                $table = $column->custom_table_cache;
                // a table without the JSON copy of the single-valued columns searches its typed columns, not the
                // index columns (generated from the JSON)
                if (is_null($table) || \Exceedone\Exment\Services\Storage\ShadowlessQuery::appliesTo($table)) {
                    continue;
                }
                $dbTable = getDBTableName($table);
                $dbColumn = $column->getIndexColumnName(false);
                if (isset($maps)) {
                    $key = strtolower($dbTable);
                    // the table of the data is made with its first column: none yet, no rows to read
                    if (!isset($maps['columns'][$key])) {
                        continue;
                    }
                    if (!in_array(strtolower($dbColumn), $maps['columns'][$key], true)
                        || ($withIndex && !in_array(strtolower("index_{$dbColumn}"), $maps['indexes'][$key] ?? [], true))) {
                        $this->missing[] = $table->table_view_name . ' / ' . $column->column_view_name;
                    }
                    continue;
                }
                // the table of the data is made with its first column: none yet, no rows to read
                if (!hasTable($dbTable)) {
                    continue;
                }
                if (!hasColumn($dbTable, $dbColumn)) {
                    $this->missing[] = $table->table_view_name . ' / ' . $column->column_view_name;
                    continue;
                }
                if (!$withIndex) {
                    continue;
                }
                if (!isset($indexes[$dbTable])) {
                    $indexes[$dbTable] = array_map(function ($index) {
                        return strtolower(strval($index['name'] ?? ''));
                    }, \Schema::getIndexes($dbTable));
                }
                if (!in_array(strtolower("index_{$dbColumn}"), $indexes[$dbTable], true)) {
                    $this->missing[] = $table->table_view_name . ' / ' . $column->column_view_name;
                }
            }
        } catch (\Throwable $e) {
            // before the install, there are no tables
        }
        return $this->missing;
    }

    /**
     * The columns and the index names of the tables of the data (exm__...), lower-cased, by
     * table: two queries of information_schema. Null on another database (each table is read).
     *
     * @return array{columns: array<string, array<int, string>>, indexes: array<string, array<int, string>>}|null
     */
    protected static function schemaMaps(): ?array
    {
        try {
            if (!in_array(\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                return null;
            }
            $out = ['columns' => [], 'indexes' => []];
            $like = 'exm\_\_%';
            foreach (\DB::select('select table_name as t, column_name as c from information_schema.columns where table_schema = database() and table_name like ?', [$like]) as $row) {
                $row = array_change_key_case((array) $row, CASE_LOWER);
                $out['columns'][strtolower(strval($row['t']))][] = strtolower(strval($row['c']));
            }
            foreach (\DB::select('select distinct table_name as t, index_name as i from information_schema.statistics where table_schema = database() and table_name like ?', [$like]) as $row) {
                $row = array_change_key_case((array) $row, CASE_LOWER);
                $out['indexes'][strtolower(strval($row['t']))][] = strtolower(strval($row['i']));
            }
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function checkResult(): string
    {
        return count($this->missing()) > 0 ? SystemRequireResult::WARNING : SystemRequireResult::OK;
    }

    public function getResultText(): ?string
    {
        $missing = $this->missing();
        return count($missing) == 0 ? exmtrans('tuning.item.index_missing.ok') : implode(', ', $missing);
    }

    public function getFixText(): ?string
    {
        return 'php artisan exment:patchdata alter_index_all';
    }

    public function isServerWide(): bool
    {
        return false;
    }
}
