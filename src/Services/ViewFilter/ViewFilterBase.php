<?php

namespace Exceedone\Exment\Services\ViewFilter;

use Exceedone\Exment\ColumnItems\CustomItem;
use Exceedone\Exment\ColumnItems\ItemInterface;
use Exceedone\Exment\Model\Condition;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Services\UserTimezone;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalQueryRouting;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\TypedComparison;

abstract class ViewFilterBase
{
    public const classNames = [
        Items\Eq::class,
        Items\Ne::class,
        Items\Like::class,
        Items\NotLike::class,

        Items\Null\NullClass::class,
        Items\Null\DayNull::class,
        Items\Null\UserNull::class,

        Items\NotNull\NotNull::class,
        Items\NotNull\DayNotNull::class,
        Items\NotNull\UserNotNull::class,

        Items\Number\NumberGt::class,
        Items\Number\NumberLt::class,
        Items\Number\NumberGte::class,
        Items\Number\NumberLte::class,

        Items\DayOn\DayOn::class,
        Items\DayOn\DayToday::class,
        Items\DayOn\DayTomorrow::class,
        Items\DayOn\DayYesterday::class,

        Items\DayMonth\DayThisMonth::class,
        Items\DayMonth\DayLastMonth::class,
        Items\DayMonth\DayNextMonth::class,

        Items\DayYear\DayThisYear::class,
        Items\DayYear\DayLastYear::class,
        Items\DayYear\DayNextYear::class,

        Items\DayBeforeAfter\DayLastXDayOrAfter::class,
        Items\DayBeforeAfter\DayLastXDayOrBefore::class,
        Items\DayBeforeAfter\DayNextXDayOrAfter::class,
        Items\DayBeforeAfter\DayNextXDayOrBefore::class,
        Items\DayBeforeAfter\DayOnOrAfter::class,
        Items\DayBeforeAfter\DayOnOrBefore::class,
        Items\DayBeforeAfter\DayTodayOrAfter::class,
        Items\DayBeforeAfter\DayTodayOrBefore::class,

        Items\TimeBeforeAfter\TimeOnOrAfter::class,
        Items\TimeBeforeAfter\TimeOnOrBefore::class,

        Items\Exists\SelectExists::class,
        Items\Exists\SelectNotExists::class,
        Items\Exists\UserEq::class,
        Items\Exists\UserNe::class,

        Items\UserEqUser\UserEqUser::class,
        Items\UserEqUser\UserNeUser::class,

        Items\WorkflowStatus\WorkflowStatusEq::class,
        Items\WorkflowStatus\WorkflowStatusNe::class,
        Items\WorkflowWorkUser::class,
    ];


    /**
     * column item.
     *
     * @var ItemInterface
     */
    protected $column_item;

    /**
     * Condition, for form priority, workflow, etc's match.
     *
     * @var Condition
     */
    protected $condition;

    /**
     * For condition value, if value is null or empty array, whether ignore the value.
     *
     * @var boolean
     */
    protected static $isConditionNullIgnore = true;

    /**
     * If true, function "_compareValue" pass as array
     *
     * @var boolean
     */
    protected static $isConditionPassAsArray = false;

    /**
     * If true, called setFilter function, append column name.
     * If append cast, please set false.
     *
     * @var boolean
     */
    protected static $isAppendDatabaseTable = true;

    /**
     * Whether this filter checks for an empty value ("is empty" / "is not empty").
     *
     * @var boolean
     */
    protected static $isNullCheck = false;

    /**
     * Whether _setFilter() compares the search value itself with the column (=, <>, <, >, IN): on a table reading
     * its typed columns, the value is then converted to the type of the column first (typedSearchValue()).
     *
     * @var boolean
     */
    protected static $comparesSearchValue = false;

    /**
     * The condition being set reads the JSON key of the column (its search index column or value->column), not its
     * typed column: the search value is not a value of the type (typedSearchValue()).
     *
     * @var boolean
     */
    protected $readsJsonKey = false;

    /**
     * Whether this query sets as or
     *
     * @var boolean
     */
    protected $or_option = false;

    // @phpstan-ignore-next-line
    public function __construct($column_item, array $options = [])
    {
        $this->column_item = $column_item;

        $options = array_merge(['or_option' => false], $options);
        $this->or_option = boolval($options['or_option']);
    }


    // @phpstan-ignore-next-line
    public function setCondition(Condition $condition)
    {
        $this->condition = $condition;
        return $this;
    }


    /**
     * Set filter
     *
     * @param \Illuminate\Database\Query\Builder|\Illuminate\Database\Schema\Builder $query
     * @param mixed $query_value
     * @return void
     */
    public function setFilter($query, $query_value)
    {
        // on a table reading its typed columns: the search value as a value of the type, or the JSON key when it is
        // not one (typedSearchValue())
        $typed = $this->typedSearchValue($query_value);
        $this->readsJsonKey = $typed !== null && !$typed['fits'];

        try {
            $column = $this->getQueryColumn();

            $method_name = $this->getQueryWhereName();

            $query_value = $this->column_item->convertFilterValue($query_value);
            if ($typed !== null && $typed['fits']) {
                $query_value = $typed['value'];
            }

            $this->_setFilter($query, $method_name, $column, $query_value);
        } finally {
            $this->readsJsonKey = false;
        }
    }

    /**
     * The search value of a filter that compares it with the column (static::$comparesSearchValue), on a column that
     * a table reading its typed columns reads from its typed column (PhysicalQueryRouting: numbers, dates, times,
     * ids, yes/no): null when neither (nothing changes), else
     *  - fits true:  every value converts to the type (TypedComparison::equalTo); 'value' is the typed
     *                value (one, or the list of an "in" condition), compared with the typed column;
     *  - fits false: a value does not ('0' or 'x' for a time, '2026-02-30' for a date, 'abc' for a number, ''):
     *                the condition reads the JSON key of the column instead, the column a JSON table reads, so it
     *                finds what a JSON table finds. Compared with the typed column, the database would cast the text
     *                ('0' as the time 00:00:00, 'abc' as the number 0) and find other rows.
     *                On a table without the JSON copy that key is the typed column too: the query builder leaves
     *                out the values that do not fit (Query\ComparesTypedColumns).
     * A null value (no value: "= null" is the empty check) is left as it is.
     *
     * @param mixed $query_value
     * @return array{fits: bool, value: mixed}|null
     */
    protected function typedSearchValue($query_value): ?array
    {
        if (!static::$comparesSearchValue || is_null($query_value) || !($this->column_item instanceof CustomItem)) {
            return null;
        }
        $custom_column = $this->column_item->getCustomColumn();
        if (!($custom_column instanceof CustomColumn)
            || PhysicalQueryRouting::typedKeyFor($custom_column, CustomColumn::QUERY_PURPOSE_GENERAL) === null) {
            return null;
        }
        $type = PhysicalColumnType::of($custom_column);
        $values = $this->searchValues($query_value);
        if (count($values) === 0 || $type === null) {
            return null;
        }
        $typed = [];
        foreach ($values as $value) {
            if (is_null($value) || !is_scalar($value)) {
                return ['fits' => false, 'value' => null];
            }
            $converted = TypedComparison::equalTo($type, $value);
            if (is_null($converted)) {
                return ['fits' => false, 'value' => null];
            }
            $typed[] = $converted;
        }
        return ['fits' => true, 'value' => is_array($query_value) || $this->searchValuesAreList() ? $typed : $typed[0]];
    }

    /**
     * The values of the search value (a list for an "in" condition).
     *
     * @param mixed $query_value
     * @return array<int, mixed>
     */
    protected function searchValues($query_value): array
    {
        return is_array($query_value) ? array_values($query_value) : [$query_value];
    }

    /** Whether _setFilter() takes the search value as a list (an "in" condition). */
    protected function searchValuesAreList(): bool
    {
        return false;
    }


    /**
     * Column passed to _setFilter().
     * Empty-value filters (static::$isNullCheck) on a custom column resolve the key through
     * CustomColumn::QUERY_PURPOSE_NULL_CHECK; today it is the same string as getTableColumn().
     *
     * @return string
     */
    protected function getQueryColumn()
    {
        if ($this->readsJsonKey && $this->column_item instanceof CustomItem) {
            // the key a JSON table reads: the search index column, or value->column (typedSearchValue())
            $key = $this->column_item->getCustomColumn()->getQueryKey();
            return static::$isAppendDatabaseTable ? $this->column_item->getTableColumn($key) : $key;
        }
        if (static::$isNullCheck && static::$isAppendDatabaseTable && $this->column_item instanceof CustomItem) {
            return $this->column_item->getNullCheckTableColumn();
        }
        if ($this->isContainsMatch() && static::$isAppendDatabaseTable && $this->column_item instanceof CustomItem) {
            return $this->column_item->getContainsTableColumn();
        }
        return static::$isAppendDatabaseTable ? $this->column_item->getTableColumn() : $this->column_item->sqlname();
    }

    /**
     * On a typed column, the condition of a cell whose value the column cannot hold (an e-mail address of more than 255
     * characters, a number of 19 digits, "25:00:00"): the typed column is NULL and the value is kept in value_original,
     * and shown. [the SQL that is true when a value is kept there, its bindings]; null when the column is not read from
     * its typed column. Never NULL. Read only for the rows whose typed column is NULL (the caller asks that first).
     *
     * @param string $query_column the column of the filter (getQueryColumn())
     * @return array{0: string, 1: array<int, string>}|null
     */
    protected function keptOriginal(string $query_column): ?array
    {
        if (!($this->column_item instanceof CustomItem) || PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
            return null;
        }
        $custom_column = $this->column_item->getCustomColumn();
        if (!($custom_column instanceof CustomColumn) || PhysicalColumnType::of($custom_column) === null
            || !str_contains($query_column, PhysicalNaming::stagingColumn($custom_column))) {
            return null;
        }
        $original = \DB::getQueryGrammar()->wrap($this->column_item->getTableColumn(PhysicalNaming::VALUE_ORIGINAL));
        // an empty text, or a JSON null, is no value
        return ["({$original} is not null and coalesce(json_unquote(json_extract({$original}, ?)), '') not in ('', 'null'))", ['$."' . $custom_column->column_name . '"']];
    }

    /**
     * Whether _setFilter() matches the column element by element (whereInArrayString), so the key
     * is resolved through CustomColumn::QUERY_PURPOSE_CONTAINS.
     *
     * @return bool
     */
    protected function isContainsMatch(): bool
    {
        return false;
    }

    protected function getQueryWhereName(): string
    {
        $where = $this->or_option ? 'orWhere' : 'where';

        return $where;
    }


    /**
     * Create instance, for view filter
     *
     * @param string|int $view_filter_condition
     * @return ViewFilterBase|null
     */
    // @phpstan-ignore-next-line
    public static function make($view_filter_condition, $column_item, array $options = []): ?ViewFilterBase
    {
        $classNames = static::classNames;

        foreach ($classNames as $className) {
            if (isMatchString($view_filter_condition, $className::getFilterOption())) {
                // @phpstan-ignore-next-line
                return new $className($column_item, $options);
            }
        }

        return null;
    }

    /**
     * Create instance, for condition
     *
     * @param Condition $condition
     * @return ViewFilterBase|null
     */
    // @phpstan-ignore-next-line
    public static function makeForCondition(Condition $condition, array $options = []): ?ViewFilterBase
    {
        $classNames = static::classNames;

        foreach ($classNames as $className) {
            if (isMatchString($condition->condition_key, $className::getFilterOption())) {
                $instance = new $className(null, $options);
                // @phpstan-ignore-next-line
                $instance->setCondition($condition);
                // @phpstan-ignore-next-line
                return $instance;
            }
        }

        return null;
    }


    /**
     * compare 2 value
     *
     * @param mixed $value
     * @param mixed $conditionValue condition value. Sometimes, this value is not set(Ex. check value is not null)
     * @return boolean is match, return true
     */
    public function compareValue($value, $conditionValue): bool
    {
        if (!is_list($value)) {
            $value = [$value];
        }
        if (!is_list($conditionValue)) {
            $conditionValue = [$conditionValue];
        }

        $value = collect($value)->filter(function ($value) {
            if (static::$isConditionNullIgnore && is_nullorempty($value)) {
                return false;
            }
            return true;
        });

        // a date and time is compared as a time of the user ("today" etc. are the days of the user, ISS02835)
        // (some conditions, the workflow ones, have no column item)
        // @phpstan-ignore-next-line
        if (isset($this->column_item) && $this->column_item->isDateTime() && UserTimezone::differs()) {
            $value = $value->map(function ($value) {
                return UserTimezone::localString($value);
            });
        }

        return collect($conditionValue)->contains(function ($conditionValue) use ($value) {
            if (static::$isConditionPassAsArray) {
                return $this->_compareValue($value, $conditionValue);
            }

            return collect($value)->contains(function ($value) use ($conditionValue) {
                return $this->_compareValue($value, $conditionValue);
            });
        });
    }


    /**
     * Whether this condition is number.
     * If number, compare "eq" and "ne" is as number.
     *
     * @return boolean
     */
    public function isNumeric(): bool
    {
        // @phpstan-ignore-next-line
        if (!$this->condition) {
            return false;
        }

        if (!isMatchString($this->condition->condition_type, ConditionType::COLUMN)) {
            return false;
        }

        $custom_column = CustomColumn::getEloquent($this->condition->target_column_id);
        if (!$custom_column) {
            return false;
        }

        return ColumnType::isCalc($custom_column->column_type)
            || in_array($custom_column->column_type, [ColumnType::YESNO, ColumnType::BOOLEAN]);
    }

    /**
     * Whether these two values are compared as numbers ("eq" and "ne").
     * The values of a true/false (boolean) column are what its settings say, and may be text
     * (e.g. "checked" and "unchecked"): compared as numbers only when both are numbers, else as text.
     * As numbers, any two texts would both be 0 and always match.
     *
     * @param mixed $value
     * @param mixed $conditionValue
     * @return boolean
     */
    protected function isNumericCompare($value, $conditionValue): bool
    {
        if (!$this->isNumeric()) {
            return false;
        }

        $custom_column = CustomColumn::getEloquent($this->condition->target_column_id);
        if ($custom_column && isMatchString($custom_column->column_type, ColumnType::BOOLEAN)) {
            return is_numeric($value) && is_numeric($conditionValue);
        }

        return true;
    }


    /**
     * Set filter to query
     *
     * @param \Illuminate\Database\Query\Builder|\Illuminate\Database\Schema\Builder $query
     * @param string $method_name 'where' or 'orWhere'
     * @param string $query_column query target name
     * @param mixed $query_value
     * @return void
     */
    abstract protected function _setFilter($query, $method_name, $query_column, $query_value);



    /**
     * compare 2 value
     *
     * @param mixed $value
     * @param mixed $conditionValue condition value. Sometimes, this value is not set(Ex. check value is not null)
     * @return boolean is match, return true
     */
    abstract protected function _compareValue($value, $conditionValue): bool;


    /**
     * Get Filter Option.
     *
     * @return string|int
     */
    abstract public static function getFilterOption();
}
