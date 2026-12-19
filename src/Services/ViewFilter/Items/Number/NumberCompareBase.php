<?php

namespace Exceedone\Exment\Services\ViewFilter\Items\Number;

use Exceedone\Exment\Services\ViewFilter\ViewFilterBase;

abstract class NumberCompareBase extends ViewFilterBase
{
    /**
     * If true, called setFilter function, append column name.
     * If append cast, please set false.
     *
     * @var boolean
     */
    protected static $isAppendDatabaseTable = false;

    /** The value is compared with the column: on a typed column, as a value of its type (ViewFilterBase::typedSearchValue). */
    protected static $comparesSearchValue = true;

    protected function _setFilter($query, $method_name, $query_column, $query_value)
    {
        // a number column with its numeric index column (column_<suuid>_n): compared as it is, so the index is used
        if ($this->readsJsonKey && $this->column_item instanceof \Exceedone\Exment\ColumnItems\CustomItem) {
            // a value that is not a number of the type (typedSearchValue): what a JSON table reads, its numeric index
            // column where it is there, else the cast of its search index column
            $name = \Exceedone\Exment\Services\Search\NumericIndexColumn::readableName($this->column_item->getCustomColumn());
            $numeric = is_string($name) ? \Exment::wrapColumn($this->column_item->getTableColumn($name)) : null;
        } else {
            $numeric = method_exists($this->column_item, 'getNumericIndexColumn') ? $this->column_item->getNumericIndexColumn() : null;
        }
        $query_column = is_string($numeric) ? $numeric : $this->column_item->getCastWrapTableColumn($query_column);
        $query->{$method_name}(\DB::raw($query_column), $this->getMark(), $query_value);
    }

    abstract protected function getMark(): string;
}
