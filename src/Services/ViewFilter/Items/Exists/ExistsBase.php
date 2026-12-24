<?php

namespace Exceedone\Exment\Services\ViewFilter\Items\Exists;

use Exceedone\Exment\Services\ViewFilter\ViewFilterBase;

abstract class ExistsBase extends ViewFilterBase
{
    /**
     * If true, function "_compareValue" pass as array
     *
     * @var boolean
     */
    protected static $isConditionPassAsArray = true;

    /** The values are compared with the column (= / <> / in): on a typed column, as values of its type (ViewFilterBase::typedSearchValue). */
    protected static $comparesSearchValue = true;

    /**
     * The values of the search value: a list, or the JSON of one (as _setFilter() reads it).
     *
     * @param mixed $query_value
     * @return array<int, mixed>
     */
    protected function searchValues($query_value): array
    {
        return array_values((array)jsonToArray($query_value));
    }

    protected function searchValuesAreList(): bool
    {
        return true;
    }

    /**
     * A multi-value column is matched element by element.
     *
     * @return bool
     */
    protected function isContainsMatch(): bool
    {
        return (bool)$this->column_item->isMultipleEnabled();
    }

    protected function _setFilter($query, $method_name, $query_column, $query_value)
    {
        $isMultiple = $this->column_item->isMultipleEnabled();
        $query_value = jsonToArray($query_value);

        $isUseUnicode = \ExmentDB::isUseUnicodeMultipleColumn();
        // the element of a list as MariaDB writes it, and the text itself: a record saved while the column took one value has no list
        $query_value = collect($query_value)->flatMap(function ($val) use ($isMultiple, $isUseUnicode) {
            return $isMultiple && $isUseUnicode ? array_unique([json_list_item($val), $val]) : [$val];
        })->values()->toArray();
        if ($isMultiple) {
            $method_name_suffix = $this->isExists() ? 'InArrayString' : 'NotInArrayString';
            $query->{$method_name.$method_name_suffix}($query_column, $query_value);
        }
        // if default
        else {
            $mark = $this->isExists() ? '=' : '<>';
            $query->{$method_name . 'OrIn'}($query_column, $mark, $query_value);
        }
    }


    /**
     * compare 2 value
     *
     * @param mixed $value. *When this class, $value is array*
     * @param mixed $conditionValue condition value. Sometimes, this value is not set(Ex. check value is not null)
     * @return boolean is match, return true
     */
    protected function _compareValue($value, $conditionValue): bool
    {
        // if empty array, When isExists is true, return false. not isExists, return true.
        if (is_nullorempty($value)) {
            return false;
        }

        foreach ($value as $v) {
            if (isMatchString($v, $conditionValue)) {
                return true;
            }
        }
        return false;
    }

    abstract protected function isExists(): bool;
}
