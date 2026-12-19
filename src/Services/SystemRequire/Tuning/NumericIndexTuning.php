<?php

namespace Exceedone\Exment\Services\SystemRequire\Tuning;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Services\Search\NumericIndexColumn;

/**
 * Number columns (integer, decimal, currency) with the search index of large tables that have no
 * numeric index column (column_<suuid>_n, NumericIndexColumn): their sort and their range filters
 * read every row (CAST). Columns made before the version that makes them have none; an update does
 * not make them. "php artisan exment:index-numeric" makes them. Only tables of 10,000 rows or more
 * (as the statistics of the server count them): a small table is fast with the CAST.
 */
class NumericIndexTuning extends TuningBase
{
    /** the rows from which a table is told */
    public const MIN_ROWS = 10000;

    /** @var array<string>|null "table / column" without their numeric index column */
    protected $missing;

    protected function key(): string
    {
        return 'numeric_index';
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
        try {
            if (!NumericIndexColumn::engineSupported() || boolval(config('exment.sort_number_cast', false))) {
                return $this->missing;
            }
            foreach (CustomColumn::indexEnabled()->get() as $column) {
                if (!NumericIndexColumn::isTarget($column)) {
                    continue;
                }
                $table = $column->custom_table_cache;
                if (is_null($table) || \Exceedone\Exment\Services\Storage\ShadowlessQuery::appliesTo($table)
                    || !hasTable(getDBTableName($table)) || NumericIndexColumn::present($column)) {
                    continue;
                }
                if (NumericIndexColumn::estimatedRows($column) < static::MIN_ROWS) {
                    continue;
                }
                $this->missing[] = $table->table_view_name . ' / ' . $column->column_view_name;
            }
        } catch (\Throwable $e) {
            // before the install, there are no tables
        }
        return $this->missing;
    }

    public function checkResult(): string
    {
        return count($this->missing()) > 0 ? SystemRequireResult::WARNING : SystemRequireResult::OK;
    }

    public function getResultText(): ?string
    {
        $missing = $this->missing();
        return count($missing) == 0 ? exmtrans('tuning.item.numeric_index.ok') : implode(', ', $missing);
    }

    public function getFixText(): ?string
    {
        return "php artisan exment:index-numeric --all --dry-run\nphp artisan exment:index-numeric --all";
    }

    public function isServerWide(): bool
    {
        return false;
    }
}
