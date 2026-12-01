<?php

namespace Exceedone\Exment\Services\Document;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;

/**
 * The tables and columns of the site, for DocumentLayoutSchema (LayoutColumns).
 *
 * It answers what exists, not what a user may see: the permissions of the person who makes the
 * PDF (the rows, the columns) are checked when the PDF is made.
 */
class ExmentLayoutColumns implements LayoutColumns
{
    /**
     * The system columns a layout may show (not the deleted ones nor the workflow users).
     */
    public const SYSTEM_COLUMNS = [
        SystemColumn::ID,
        SystemColumn::SUUID,
        SystemColumn::PARENT_ID,
        SystemColumn::CREATED_AT,
        SystemColumn::UPDATED_AT,
        SystemColumn::CREATED_USER,
        SystemColumn::UPDATED_USER,
        SystemColumn::WORKFLOW_STATUS,
    ];

    public function tableExists(string $table): bool
    {
        return $this->table($table) !== null;
    }

    public function columnExists(string $table, string $column): bool
    {
        if ($this->table($table) === null) {
            return false;
        }
        return in_array($column, static::SYSTEM_COLUMNS, true) || $this->column($table, $column) !== null;
    }

    public function selectTargetTable(string $table, string $column): ?string
    {
        if (in_array($column, [SystemColumn::CREATED_USER, SystemColumn::UPDATED_USER], true)) {
            return SystemTableName::USER;
        }
        $custom_column = $this->column($table, $column);
        if ($custom_column === null) {
            return null;
        }
        if (!ColumnType::isSelectTable($custom_column->column_type)) {
            return null;
        }
        $target = $custom_column->select_target_table;
        return $target instanceof CustomTable ? $target->table_name : null;
    }

    public function isChildTable(string $parent, string $child): bool
    {
        $parentTable = $this->table($parent);
        $childTable = $this->table($child);
        if ($parentTable === null || $childTable === null) {
            return false;
        }
        return CustomRelation::getRelationByParentChild($parentTable, $childTable, RelationType::ONE_TO_MANY) !== null;
    }

    protected function table(string $table): ?CustomTable
    {
        $custom_table = CustomTable::getEloquent($table);
        return $custom_table instanceof CustomTable ? $custom_table : null;
    }

    protected function column(string $table, string $column): ?CustomColumn
    {
        $custom_column = CustomColumn::getEloquent($column, $table);
        return $custom_column instanceof CustomColumn ? $custom_column : null;
    }
}
