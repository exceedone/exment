<?php

namespace Exceedone\Exment\Services\Calc;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;

/**
 * Calc service. column calc, js, etc...
 */
class CalcService
{
    /**
     * get calc display text.
     *
     * @param mixed $value
     * @return string
     */
    public static function getCalcDisplayText($value, CustomTable $custom_table)
    {
        if (is_nullorempty($value)) {
            return $value;
        }

        $params = static::getCalcParamsFromString($value, $custom_table);

        foreach ($params as $param) {
            // replace value
            $value = str_replace(array_get($param, 'key'), array_get($param, 'displayText'), $value);
        }

        return $value;
    }


    /**
     * Create calc formula info for form.
     *
     * @param CustomTable $custom_table
     * @param CustomFormBlock $custom_form_block
     * @return array[] set above values:
     *     'formula': formula string.
     *     'target_column': Defined formula setting column.
     *     'formula_column': formula column's name. Contains trigger column.
     *     'type': string, values ['dynamic', 'summary', 'count', 'select_table'],
     *     'child_relation_name': if relation is 1:n, set child relation name.
     *     'pivot_column': if select_table, set pivot column's name.
     */
    // @phpstan-ignore-next-line
    public static function getCalcFormArray(CustomTable $custom_table, CustomFormBlock $custom_form_block)
    {
        $calc_formulas = [];
        $calc_counts = [];

        // @phpstan-ignore-next-line
        $relationInfo = $custom_form_block ? $custom_form_block->getRelationInfo($custom_table) : null;
        foreach ($custom_form_block->custom_form_columns as $form_column) {
            if ($form_column->form_column_type != FormColumnType::COLUMN) {
                continue;
            }
            if (!isset($form_column->custom_column)) {
                continue;
            }
            $custom_column = $form_column->custom_column;

            // get format for calc formula
            $option_calc_formula = array_get($custom_column, "options.calc_formula");
            if (is_nullorempty($option_calc_formula) || $option_calc_formula == "null") {
                continue;
            }
            if (!is_string($option_calc_formula)) {
                continue;
            }

            $params = static::getCalcParamsFromString($option_calc_formula, $custom_column->custom_table_cache, $custom_form_block);
            // the server works the column out when the form is saved: the page need not have done it
            $by_server = static::isWorkedOutByServer($form_column, $custom_form_block);
            foreach ($params as $param) {
                // set column name
                $formula_column = array_get($param, 'custom_column');
                // get column name as key
                $column_name = $formula_column->column_name ?? null;
                if (is_nullorempty($column_name)) {
                    continue;
                }

                // get formula_key_name
                $target_block = ($relationInfo ? $relationInfo[1] : null) ?? 'default';
                $formula_key_name = sprintf('%s/%s/%s/%s', $param['trigger_block'], $param['trigger_column'], $custom_column->column_name, $target_block);

                if (!array_has($calc_formulas, $formula_key_name)) {
                    $calc_formulas[$formula_key_name] = [
                        'trigger_block' => $param['trigger_block'],
                        'trigger_column' => $param['trigger_column'],
                        'target_column' => $custom_column->column_name,
                        'target_block' => $target_block,
                        'by_server' => $by_server,
                        'type' => array_get($param, 'type'),
                        'formulas' => [],
                    ];
                }

                $calc_formulas[$formula_key_name]['formulas'][] = [
                    'formula_string' => $option_calc_formula,
                    'params' => $params,
                ];
            }

            // if contains type "count", set 'calc_counts'. If set $calc_counts array, execuite click "+Add" Or "-Remove" Button.
            collect($params)->filter(function ($param) {
                return in_array(array_get($param, 'type'), ['count']);
            })->each(function ($param) use (&$calc_counts, $custom_column, $params, $option_calc_formula, $by_server) {
                $child_relation_name = array_get($param, 'child_relation_name');
                if (is_nullorempty($child_relation_name)) {
                    return;
                }

                $formula_key_name = sprintf('%s/%s', $child_relation_name, $custom_column->column_name);

                if (!array_has($calc_counts, $formula_key_name)) {
                    $calc_counts[$formula_key_name] = [
                        'child_relation_name' => $child_relation_name,
                        'block_key' => 'default',
                        'target_column' => $custom_column->column_name,
                        'by_server' => $by_server,
                        'type' => array_get($param, 'type'),
                        'formulas' => [],
                    ];
                }
                $calc_counts[$formula_key_name]['formulas'][] = [
                    'child_relation_name' => $child_relation_name,
                    'formula_string' => $option_calc_formula,
                    'params' => $params,
                ];
            });
        }

        return ['calc_formulas' => $calc_formulas, 'calc_counts' => $calc_counts];
    }

    /**
     * Whether the server works out a calc column of a form when it is saved, whatever the page sends
     * (DefaultForm::keepReadOnlyValues): shown read-only, not filled by the data linkage of another
     * column, and with a formula the server reads (in a row of a child table not one that reads the
     * rows of that table's own child tables). Not a total of rows that has to fit
     * a column only the page works out (totalsOfPage).
     *
     * @param object $form_column a CustomFormColumn
     */
    public static function isWorkedOutByServer($form_column, CustomFormBlock $custom_form_block): bool
    {
        if (!static::canServerWorkOut($form_column, $custom_form_block)) {
            return false;
        }
        $custom_column = data_get($form_column, 'custom_column');
        return !CalcEvaluator::readsChildren($custom_column, $custom_column->custom_table_cache) || !in_array($custom_column->column_name, static::totalsOfPage($custom_form_block), true);
    }

    /**
     * The totals of rows (sum, count) of a form that are kept as the page has them, so that the numbers
     * fit together: the server's total may be another one (rows the user does not see). They are the ones
     * a column only the page works out (not read-only, round(), ...) is calculated from, directly or
     * through other columns, the ones a row reads (${parent:...}), and the ones over the same child table
     * as such a column or total.
     *
     * @return array<int, string> the names of the columns
     */
    protected static function totalsOfPage(CustomFormBlock $custom_form_block): array
    {
        // name => [the columns the formula reads, the child tables it reads]
        $columns = [];
        $names = [];
        $tables = [];
        $totals = [];
        foreach ($custom_form_block->custom_form->custom_form_blocks ?? [] as $block) {
            $isDefault = isMatchString($block->form_block_type, FormBlockType::DEFAULT);
            if (!$isDefault && !$block->available) {
                continue;
            }
            foreach ($block->custom_form_columns as $form_column) {
                $custom_column = $form_column->form_column_type == FormColumnType::COLUMN ? data_get($form_column, 'custom_column') : null;
                if (!isset($custom_column) || !CalcEvaluator::hasFormula($custom_column)) {
                    continue;
                }
                $table = $custom_column->custom_table_cache;
                if (!$isDefault) {
                    $names = array_merge($names, CalcEvaluator::parentColumnsRead($custom_column, $table));
                    continue;
                }
                $reads = [CalcEvaluator::columnsRead($custom_column, $table), array_column(CalcEvaluator::childrenRead($custom_column, $table), 0)];
                if (static::canServerWorkOut($form_column, $block)) {
                    $columns[$custom_column->column_name] = $reads;
                } else {
                    $names = array_merge($names, $reads[0]);
                    $tables = array_merge($tables, $reads[1]);
                }
            }
        }

        // what the page's numbers are made of: again until nothing is added
        do {
            $found = false;
            foreach ($columns as $name => [$reads, $children]) {
                if (!in_array($name, $names, true) && count(array_intersect($children, $tables)) === 0) {
                    continue;
                }
                $names = array_merge($names, $reads);
                if (count($children) > 0) {
                    $tables = array_merge($tables, $children);
                    $totals[] = strval($name);
                }
                unset($columns[$name]);
                $found = true;
            }
        } while ($found);
        return $totals;
    }

    /**
     * Whether the server can work out a calc column of a form by itself (isWorkedOutByServer).
     *
     * @param object $form_column a CustomFormColumn
     */
    protected static function canServerWorkOut($form_column, CustomFormBlock $custom_form_block): bool
    {
        $options = data_get($form_column, 'options') ?? [];
        if (!array_boolval($options, 'read_only') && array_get($options, 'field_showing_type') != 'read_only') {
            return false;
        }
        if (array_key_value_exists('changedata_target_column_id', $options) && array_key_value_exists('changedata_column_id', $options)) {
            return false;
        }
        $custom_column = data_get($form_column, 'custom_column');
        if (!isset($custom_column) || !CalcEvaluator::canWorkOut($custom_column, $custom_column->custom_table_cache)) {
            return false;
        }
        return isMatchString($custom_form_block->form_block_type, FormBlockType::DEFAULT) || !CalcEvaluator::readsChildren($custom_column, $custom_column->custom_table_cache);
    }



    /**
     * Create calc formula info.
     *
     * @param mixed $value
     * @param CustomTable $custom_table
     * @return array above values:
     * [
     *     'custom_column': params custom column.
     *     'displayText': showing text.
     *     'type': string, values ['dynamic', 'summary', 'count', 'select_table'],
     *     'key': ex. ${XXXXX}
     *     'inner_key': ex. XXXXX
     *     'pivot_column': pivot column, if select table's column.
     *     'child_table': If type is count, child table.
     *     'target_relation_name': If type is summary, box and triggered box is defferent, so set trigger relation name.
     * ]
     */
    // @phpstan-ignore-next-line
    public static function getCalcParamsFromString($value, CustomTable $custom_table, ?CustomFormBlock $custom_form_block = null): array
    {
        if (is_nullorempty($value)) {
            return [];
        }

        $results = [];
        // replace ${value:column_name}, ${count:table_name}, ${sum:table_name.column_name}
        $regs = [
            '\$\{count:(?<key>.+?)\}' => function ($splits) use ($custom_table) {
                return Items\Count::getItemBySplits($splits, $custom_table);
            },
            '\$\{sum:(?<key>.+?)\}' => function ($splits) use ($custom_table) {
                return Items\Sum::getItemBySplits($splits, $custom_table);
            },
            '\$\{value:(?<key>.+?)\}' => function ($splits) use ($custom_table) {
                return Items\Dynamic::getItemBySplits($splits, $custom_table);
            },
            '\$\{select_table:(?<key>.+?)\}' => function ($splits) use ($custom_table) {
                return Items\SelectTable::getItemBySplits($splits, $custom_table);
            },
            '\$\{parent:(?<key>.+?)\}' => function ($splits) use ($custom_table) {
                return Items\ParentItem::getItemBySplits($splits, $custom_table);
            },
        ];

        foreach ($regs as $regKey => $regFunc) {
            preg_match_all('/' . $regKey . '/i', $value, $matched);

            if (is_nullorempty($matched[0])) {
                continue;
            }

            foreach ($matched[0] as $index => $m) {
                // split "."
                $splits = explode(".", $matched['key'][$index]);
                $item = $regFunc($splits);
                if (!$item) {
                    continue;
                }
                $arr = $item->setCustomFormBlock($custom_form_block)->toArray();

                $arr['key'] = $m;
                $arr['inner_key'] = $matched['key'][$index];

                $results[] = $arr;
            }
        }

        return $results;
    }

    /**
     * Get column options for calc
     *
     * @param $id
     * @param $custom_table
     * @return \Illuminate\Support\Collection
     * [
     *     'val': set value if clicked
     *     'type': calc type
     * ]
     */
    // @phpstan-ignore-next-line
    public static function getCalcCustomColumnOptions($id, $custom_table): \Illuminate\Support\Collection
    {
        $options = collect();

        Items\Dynamic::setCalcCustomColumnOptions($options, $id, $custom_table);
        Items\SelectTable::setCalcCustomColumnOptions($options, $id, $custom_table);
        Items\Count::setCalcCustomColumnOptions($options, $id, $custom_table);
        Items\Sum::setCalcCustomColumnOptions($options, $id, $custom_table);
        Items\ParentItem::setCalcCustomColumnOptions($options, $id, $custom_table);

        return $options;
    }

    /**
     * Get Symbols
     *
     * @return \Illuminate\Support\Collection
     */
    // @phpstan-ignore-next-line
    public static function getSymbols()
    {
        return collect(exmtrans('custom_column.symbols'))->map(function ($symbol, $key) {
            $val = null;
            switch ($key) {
                case 'plus':
                    $val = '+';
                    break;
                case 'minus':
                    $val = '-';
                    break;
                case 'times':
                    $val = '*';
                    break;
                case 'div':
                    $val = '/';
                    break;
            }
            return [
                'symbolkey' => $key,
                'val' => $val,
                'type' => 'symbol',
                'displayText' => exmtrans('custom_column.symbols.' . $key),
            ];
        });
    }
}
