<?php

namespace Exceedone\Exment\Services\Mcp;

use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\FilterType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewColumn;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\CustomViewSort;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;

/**
 * A list view made from the MCP server (ISS02962), as a table is (TableBuilder): first the plan
 * (plan_view: checked, nothing made), shown to the person; then create_view with the same request
 * and the confirmation of the plan. A new view only (a view that is there is not changed): a list
 * for everyone (a system view) of the columns of a table people made, with filters of the
 * conditions the view page offers for each type and a sort. Kept in the operation log.
 */
class ViewBuilder
{
    public const MAX_COLUMNS = 30;
    public const MAX_FILTERS = 10;
    public const MAX_SORTS = 3;

    /**
     * The conditions an AI names, and the condition of each type of filter (as the view page
     * offers them, FilterOption::FILTER_OPTIONS).
     */
    public const CONDITIONS = [
        'eq' => [FilterType::DEFAULT => FilterOption::EQ, FilterType::NUMBER => FilterOption::EQ, FilterType::YESNO => FilterOption::EQ],
        'ne' => [FilterType::DEFAULT => FilterOption::NE, FilterType::NUMBER => FilterOption::NE],
        'like' => [FilterType::DEFAULT => FilterOption::LIKE],
        'not_like' => [FilterType::DEFAULT => FilterOption::NOT_LIKE],
        'gt' => [FilterType::NUMBER => FilterOption::NUMBER_GT],
        'lt' => [FilterType::NUMBER => FilterOption::NUMBER_LT],
        'gte' => [FilterType::NUMBER => FilterOption::NUMBER_GTE],
        'lte' => [FilterType::NUMBER => FilterOption::NUMBER_LTE],
        'in' => [FilterType::SELECT => FilterOption::SELECT_EXISTS],
        'not_in' => [FilterType::SELECT => FilterOption::SELECT_NOT_EXISTS],
        'on' => [FilterType::DAY => FilterOption::DAY_ON],
        'on_or_after' => [FilterType::DAY => FilterOption::DAY_ON_OR_AFTER],
        'on_or_before' => [FilterType::DAY => FilterOption::DAY_ON_OR_BEFORE],
        'today' => [FilterType::DAY => FilterOption::DAY_TODAY],
        'this_month' => [FilterType::DAY => FilterOption::DAY_THIS_MONTH],
        'this_year' => [FilterType::DAY => FilterOption::DAY_THIS_YEAR],
        'empty' => [FilterType::DEFAULT => FilterOption::NULL, FilterType::NUMBER => FilterOption::NULL, FilterType::SELECT => FilterOption::NULL, FilterType::FILE => FilterOption::NULL, FilterType::DAY => FilterOption::DAY_NULL, FilterType::USER => FilterOption::USER_NULL],
        'not_empty' => [FilterType::DEFAULT => FilterOption::NOT_NULL, FilterType::NUMBER => FilterOption::NOT_NULL, FilterType::SELECT => FilterOption::NOT_NULL, FilterType::FILE => FilterOption::NOT_NULL, FilterType::DAY => FilterOption::DAY_NOT_NULL, FilterType::USER => FilterOption::USER_NOT_NULL],
    ];

    /** The conditions without a value. */
    public const NO_VALUE = ['today', 'this_month', 'this_year', 'empty', 'not_empty'];

    /**
     * The request as a plan, checked (a ToolError says what is wrong).
     *
     * @param array<string, mixed> $args
     * @return array{table: string, name: string, columns: array<int, string>, filters: array<int, array{column: string, condition: string, value: string|array<int, string>|null}>, sorts: array<int, array{column: string, direction: string}>}
     */
    public static function plan(CustomTable $table, array $args): array
    {
        if (in_array($table->table_name, SystemTableName::arrays(), true)) {
            throw new ToolError('Views are made here for the tables made by people, not for the tables of the system.');
        }
        $name = trim(strval($args['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 40) {
            throw new ToolError('name: 1 to 40 characters.');
        }
        if (CustomView::query()->where('custom_table_id', $table->id)->where('view_view_name', $name)->exists()) {
            throw new ToolError("The table has a view \"$name\" already: only a new view is made here, a view that is there is not changed.");
        }
        $columnsOf = static::columnsOf($table);
        $columns = static::list($args['columns'] ?? null, 'columns', 1, static::MAX_COLUMNS);
        $names = [];
        foreach ($columns as $i => $column) {
            $column = strval($column);
            if (!isset($columnsOf[$column])) {
                throw new ToolError("columns[$i]: the table has no column \"$column\" (get_table gives its columns).");
            }
            if (in_array($column, $names, true)) {
                throw new ToolError("columns[$i]: \"$column\" twice.");
            }
            $names[] = $column;
        }
        $filters = [];
        foreach (static::list($args['filters'] ?? [], 'filters', 0, static::MAX_FILTERS) as $i => $filter) {
            $filter = is_array($filter) ? $filter : [];
            $column = strval($filter['column'] ?? '');
            if (!isset($columnsOf[$column])) {
                throw new ToolError("filters[$i].column: the table has no column \"$column\".");
            }
            $condition = strval($filter['condition'] ?? '');
            $type = $columnsOf[$column]->column_item->getViewFilterType();
            if (!isset(static::CONDITIONS[$condition][$type])) {
                $can = array_keys(array_filter(static::CONDITIONS, fn ($byType) => isset($byType[$type])));
                throw new ToolError("filters[$i].condition: for the column \"$column\", one of " . implode(', ', $can) . '.');
            }
            $value = null;
            if (!in_array($condition, static::NO_VALUE, true)) {
                $value = static::value($filter['value'] ?? null, $condition, $type, "filters[$i].value");
            }
            $filters[] = ['column' => $column, 'condition' => $condition, 'value' => $value];
        }
        $sorts = [];
        foreach (static::list($args['sorts'] ?? [], 'sorts', 0, static::MAX_SORTS) as $i => $sort) {
            $sort = is_array($sort) ? $sort : [];
            $column = strval($sort['column'] ?? '');
            if (!isset($columnsOf[$column])) {
                throw new ToolError("sorts[$i].column: the table has no column \"$column\".");
            }
            // as the view page offers: a column with a search index, of one value (a sort by
            // another column is not applied to the list)
            if (!$columnsOf[$column]->column_item->sortable()) {
                throw new ToolError("sorts[$i].column: a view sorts only by a column with a search index and one value; \"$column\" has no search index (a system administrator can give it one in the settings of the column) or has more than one value.");
            }
            $direction = strval($sort['direction'] ?? 'asc');
            if (!in_array($direction, ['asc', 'desc'], true)) {
                throw new ToolError("sorts[$i].direction: asc or desc.");
            }
            $sorts[] = ['column' => $column, 'direction' => $direction];
        }
        return ['table' => strval($table->table_name), 'name' => $name, 'columns' => $names, 'filters' => $filters, 'sorts' => $sorts];
    }

    /**
     * Make the view of a plan, and keep it in the operation log.
     *
     * @param array{table: string, name: string, columns: array<int, string>, filters: array<int, array{column: string, condition: string, value: string|array<int, string>|null}>, sorts: array<int, array{column: string, direction: string}>} $plan
     */
    public static function create(CustomTable $table, array $plan, LoginUser $user): CustomView
    {
        $columnsOf = static::columnsOf($table);
        $view = null;
        \DB::transaction(function () use ($table, $plan, $columnsOf, &$view) {
            $view = new CustomView();
            $view->custom_table_id = $table->id;
            $view->view_view_name = $plan['name'];
            $view->view_type = ViewType::SYSTEM;
            $view->view_kind_type = ViewKindType::DEFAULT;
            $view->save();
            foreach ($plan['columns'] as $i => $name) {
                $column = new CustomViewColumn();
                $column->custom_view_id = $view->id;
                $column->view_column_type = ConditionType::COLUMN;
                $column->view_column_table_id = $table->id;
                $column->view_column_target_id = $columnsOf[$name]->id;
                $column->order = $i + 1;
                $column->save();
            }
            foreach ($plan['filters'] as $filter) {
                $target = $columnsOf[$filter['column']];
                $model = new CustomViewFilter();
                $model->custom_view_id = $view->id;
                $model->view_column_type = ConditionType::COLUMN;
                $model->view_column_table_id = $table->id;
                $model->view_column_target_id = $target->id;
                $model->view_filter_condition = static::CONDITIONS[$filter['condition']][$target->column_item->getViewFilterType()];
                $model->view_filter_condition_value = $filter['value'];
                $model->save();
            }
            foreach ($plan['sorts'] as $i => $sort) {
                $model = new CustomViewSort();
                $model->custom_view_id = $view->id;
                $model->view_column_type = ConditionType::COLUMN;
                $model->view_column_table_id = $table->id;
                $model->view_column_target_id = $columnsOf[$sort['column']]->id;
                $model->sort = $sort['direction'] === 'desc' ? -1 : 1;
                $model->priority = $i + 1;
                $model->save();
            }
        });
        System::clearCache();
        /** @var CustomView $view */
        TableBuilder::log('mcp/create_view', ['table' => $plan['table'], 'view' => $plan['name'], 'columns' => $plan['columns']], $user);
        \Exceedone\Exment\Services\SchemaUpdates::record(TableBuilder::OWNER, ['views' => [strval($view->suuid)]]);
        return $view;
    }

    /**
     * The columns of a table by name.
     *
     * @return array<string, CustomColumn>
     */
    protected static function columnsOf(CustomTable $table): array
    {
        $out = [];
        foreach ($table->custom_columns()->get() as $column) {
            /** @var CustomColumn $column */
            // the columns "Not given to AI" (BYO AI) are as columns that are not there
            if (\Exceedone\Exment\Services\Ai\AiDataFilter::columnExcluded($column)) {
                continue;
            }
            $out[strval($column->column_name)] = $column;
        }
        return $out;
    }

    /**
     * @param mixed $list
     * @return array<int, mixed>
     */
    protected static function list($list, string $key, int $min, int $max): array
    {
        if (!is_array($list) || count($list) < $min || count($list) > $max) {
            throw new ToolError("$key: $min to $max.");
        }
        return array_values($list);
    }

    /**
     * The value of a filter: a list of choices for in / not_in, a date (Y-m-d) for a day, a
     * number for a number, 1 or 0 for yes / no, else a text.
     *
     * @param mixed $value
     * @return string|array<int, string>
     */
    protected static function value($value, string $condition, string $type, string $key)
    {
        if (in_array($condition, ['in', 'not_in'], true)) {
            $values = array_values(array_filter(array_map(fn ($v) => trim(strval($v)), (array) $value), fn ($v) => $v !== ''));
            if (count($values) === 0 || count($values) > 50) {
                throw new ToolError("$key: 1 to 50 values of the choices.");
            }
            return $values;
        }
        if (!is_scalar($value) || trim(strval($value)) === '') {
            throw new ToolError("$key: a value is needed.");
        }
        $value = trim(strval($value));
        if ($type === FilterType::DAY && \DateTime::createFromFormat('!Y-m-d', $value) === false) {
            throw new ToolError("$key: a date (YYYY-MM-DD).");
        }
        if ($type === FilterType::NUMBER && !is_numeric($value)) {
            throw new ToolError("$key: a number.");
        }
        if ($type === FilterType::YESNO && !in_array($value, ['0', '1'], true)) {
            throw new ToolError("$key: 1 (yes) or 0 (no).");
        }
        return mb_substr($value, 0, 200);
    }
}
