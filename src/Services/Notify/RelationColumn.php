<?php

namespace Exceedone\Exment\Services\Notify;

use Illuminate\Support\Collection;
use Exceedone\Exment\Enums\SearchType;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\RelationTable;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\NotifyTarget;

/**
 * RelationColumn. extends column.
 * An email column, or a user or organization column, of the parent record (or of the record a
 * select table column points at).
 */
class RelationColumn extends Column
{
    /**
     * CustomColumn
     *
     * @var string|CustomColumn
     */
    protected $column;

    /**
     * RelationTable. Info about relation.
     *
     * @var RelationTable|null
     */
    protected $relationTable;

    // @phpstan-ignore-next-line
    public function __construct(Notify $notify, array $action_setting, $column)
    {
        $this->notify = $notify;
        $this->action_setting = $action_setting;
        $this->relationTable = RelationTable::getRelationTableByKey($column);

        $this->column = !is_nullorempty($column) ? CustomColumn::getEloquent(explode('?', $column)[0]) : null;
    }

    // @phpstan-ignore-next-line
    public function getModels(?CustomValue $custom_value, ?CustomTable $custom_table): Collection
    {
        $result = collect();
        if (!$this->relationTable || !$this->column) {
            return $result;
        }

        if (SearchType::isSelectTable($this->relationTable->searchType)) {
            // get pivot value
            $pivotValue = $custom_value->getValue($this->relationTable->selectTablePivotColumn);
        } else {
            $pivotValue = $custom_value->getParentValue($this->relationTable->relation);
        }

        if (is_nullorempty($pivotValue)) {
            return $result;
        }

        if (!is_list($pivotValue)) {
            $pivotValue = [$pivotValue];
        }

        foreach ($pivotValue as $value) {
            if (!$value instanceof CustomValue) {
                continue;
            }
            // a user or organization column of the parent (the person in charge of it): the users
            // it points at, as a column of the record itself is read (stored ids, whoever saved)
            if ($this->column instanceof CustomColumn && \Exceedone\Exment\Enums\ColumnType::isUserOrganization($this->column->column_type)) {
                $this->getSelectTableModels($value, $this->column)->filter()->each(function ($item) use (&$result) {
                    $result->push($item);
                });
                continue;
            }
            $email = $value->getValue($this->column);
            if (!is_nullorempty($email)) {
                $result->push(NotifyTarget::getModelAsEmail($email));
            }
        }
        return $result;
    }
}
