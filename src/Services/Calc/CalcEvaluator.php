<?php

namespace Exceedone\Exment\Services\Calc;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;

/**
 * The calc formulas of a record, worked out on the server (ISS02870).
 *
 * The data form works out a calc column in the browser (calc.ts) when a value it reads
 * changes. A record made without that form - the input dialog of a data copy, the
 * "copy from a record" screen - kept the copied numbers. This does what calc.ts does:
 *
 * - ${value:column}, ${select_table:column.target}, ${parent:column},
 *   ${sum:child_table.column}, ${count:child_table} are replaced by their numbers;
 * - a value it reads that is empty (or not a number) leaves the column as it is
 *   (calc.ts does not calculate then either), unless the column has the option
 *   "force_caculate" (calc with empty values): then it counts as 0, as in calc.ts;
 * - the rest is + - * / ^ and brackets on numbers, read here (no eval); a division by
 *   zero gives nothing. A formula with anything else (% or a function such as round(),
 *   which math.js in the browser reads) is not worked out here (outcome() says so);
 * - an integer column takes the rounded result, a decimal or currency column the
 *   result rounded to its decimal digits (as CommonEvent.setValue).
 *
 * Formulas that read one another are worked out again until nothing changes.
 */
class CalcEvaluator
{
    /** The column types that may have a calc formula. */
    public const NUMBER_TYPES = [ColumnType::INTEGER, ColumnType::DECIMAL, ColumnType::CURRENCY];

    /** outcome(): the formula is worked out. */
    public const RESULT = 'result';
    /** outcome(): the page shows nothing (a value it reads is empty, a division by zero). */
    public const EMPTY = 'empty';
    /** outcome(): the formula has something this class does not read (%, a function). */
    public const UNSUPPORTED = 'unsupported';

    /** @var array<string, CustomValue|null>|null the records read (withRecords) */
    protected static $records = null;

    /**
     * Work out the calc columns of a record (not saved).
     *
     * @return array<string, mixed> the columns that changed, with their new values
     */
    public static function recalculate(CustomValue $custom_value): array
    {
        $custom_table = $custom_value->custom_table;
        if (!isset($custom_table)) {
            return [];
        }
        $columns = static::calcColumns($custom_table);
        if (count($columns) === 0) {
            return [];
        }

        $changed = [];
        // a formula may read the result of another one: again until nothing changes
        for ($pass = 0; $pass <= count($columns); $pass++) {
            $any = false;
            foreach ($columns as $custom_column) {
                $result = static::evaluate(strval($custom_column->getOption('calc_formula')), $custom_value, $custom_table, static::emptyAsZero($custom_column));
                if (is_null($result)) {
                    continue;
                }
                $result = static::round($result, $custom_column);
                $now = array_get($custom_value->value, $custom_column->column_name);
                if (!is_null($now) && is_numeric($now) && (string)(0 + $now) === (string)(0 + $result)) {
                    continue;
                }
                $custom_value->setValue($custom_column->column_name, $result);
                $changed[$custom_column->column_name] = $result;
                $any = true;
            }
            if (!$any) {
                break;
            }
        }
        return $changed;
    }

    /**
     * Whether a column is a number column with a calc formula.
     */
    public static function hasFormula(CustomColumn $custom_column): bool
    {
        if (!in_array($custom_column->column_type, static::NUMBER_TYPES, true)) {
            return false;
        }
        $formula = $custom_column->getOption('calc_formula');
        return is_string($formula) && trim($formula) !== '' && $formula !== 'null';
    }

    /**
     * Whether the formula of a column reads the rows of a child table (${sum:...}, ${count:...}).
     * The server sees the rows saved, not the ones of the form being sent.
     */
    public static function readsChildren(CustomColumn $custom_column, CustomTable $custom_table): bool
    {
        foreach (CalcService::getCalcParamsFromString(strval($custom_column->getOption('calc_formula')), $custom_table) as $param) {
            if (in_array(array_get($param, 'type'), ['sum', 'summary', 'count'], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * What the formula of a column reads of the rows of child tables (${sum:...}, ${count:...}):
     * [the child table, the column summed (null: the number of rows)].
     *
     * @return array<int, array{0: string, 1: string|null}>
     */
    public static function childrenRead(CustomColumn $custom_column, CustomTable $custom_table): array
    {
        $read = [];
        foreach (CalcService::getCalcParamsFromString(strval($custom_column->getOption('calc_formula')), $custom_table) as $param) {
            if (in_array(array_get($param, 'type'), ['sum', 'summary', 'count'], true)) {
                $child_table = explode('.', strval(array_get($param, 'inner_key')))[0];
                $read[] = [$child_table, array_get($param, 'type') === 'count' ? null : strval(array_get($param, 'formula_column'))];
            }
        }
        return $read;
    }

    /**
     * Whether the server reads the formula of a column: numbers, + - * / ^ and brackets, and the rows
     * of child tables (1:n). Not a formula with % or a function such as round(), which math.js on the
     * page reads, and not the rows of an n:n relation.
     */
    public static function canWorkOut(CustomColumn $custom_column, CustomTable $custom_table): bool
    {
        if (!static::hasFormula($custom_column)) {
            return false;
        }
        foreach (static::childrenRead($custom_column, $custom_table) as [$child_table, $name]) {
            if (is_null(CustomRelation::getRelationByParentChild($custom_table, $child_table, RelationType::ONE_TO_MANY))) {
                return false;
            }
        }
        $expression = strval($custom_column->getOption('calc_formula'));
        foreach (CalcService::getCalcParamsFromString($expression, $custom_table) as $param) {
            $expression = str_replace(strval($param['key']), '(1)', $expression);
        }
        return static::compute($expression)[0] !== static::UNSUPPORTED;
    }

    /**
     * The columns of the record a formula reads: the numbers in it (${value:...}), and the columns
     * that choose the record of another table (${select_table:...}).
     *
     * @return array<int, string>
     */
    public static function columnsRead(CustomColumn $custom_column, CustomTable $custom_table): array
    {
        $names = [];
        foreach (CalcService::getCalcParamsFromString(strval($custom_column->getOption('calc_formula')), $custom_table) as $param) {
            if (array_get($param, 'type') === 'dynamic') {
                $names[] = strval(array_get($param, 'formula_column'));
            } elseif (array_get($param, 'type') === 'select_table') {
                $names[] = strval(array_get($param, 'select_pivot_column'));
            }
        }
        return array_values(array_unique(array_filter($names)));
    }

    /**
     * The columns of the parent of the record a formula reads (${parent:...}).
     *
     * @return array<int, string>
     */
    public static function parentColumnsRead(CustomColumn $custom_column, CustomTable $custom_table): array
    {
        $names = [];
        foreach (CalcService::getCalcParamsFromString(strval($custom_column->getOption('calc_formula')), $custom_table) as $param) {
            if (array_get($param, 'type') === 'parent') {
                $names[] = strval(array_get($param, 'formula_column'));
            }
        }
        return $names;
    }

    /**
     * The value of a calc column for a record, as the column keeps it (rounded), or null when
     * it is not worked out.
     *
     * @return int|float|null
     */
    public static function result(CustomColumn $custom_column, CustomValue $custom_value)
    {
        return static::outcome($custom_column, $custom_value)[1];
    }

    /**
     * What becomes of a calc column for a record: [RESULT, the value as the column keeps it],
     * [EMPTY, null] when the page shows nothing (a value it reads is empty and the column does
     * not count empty values as 0, a division by zero), or [UNSUPPORTED, null] when the formula
     * has something not read here (%, a function such as round()).
     *
     * @param CustomValue|null $parent the parent's values for ${parent:...} (a form being sent),
     *   instead of the parent record saved
     * @param array<string, array<int, array<string, mixed>>> $children the values of the rows of a child
     *   table (a form being sent), instead of the rows saved
     * @return array{0: string, 1: int|float|null}
     */
    public static function outcome(CustomColumn $custom_column, CustomValue $custom_value, ?CustomValue $parent = null, array $children = []): array
    {
        [$state, $result] = static::work(strval($custom_column->getOption('calc_formula')), $custom_value, null, static::emptyAsZero($custom_column), $parent, $children);
        if ($state !== static::RESULT || is_null($result)) {
            return [$state === static::RESULT ? static::UNSUPPORTED : $state, null];
        }
        return [static::RESULT, static::round($result, $custom_column)];
    }

    /**
     * Whether a column has the option "force_caculate": an empty value its formula reads counts
     * as 0 (calc.ts), instead of leaving the column empty.
     */
    public static function emptyAsZero(CustomColumn $custom_column): bool
    {
        return boolval($custom_column->getOption('force_caculate'));
    }

    /**
     * The number columns of a table that have a calc formula.
     *
     * @return array<int, CustomColumn>
     */
    public static function calcColumns(CustomTable $custom_table): array
    {
        $columns = [];
        foreach ($custom_table->custom_columns_cache as $custom_column) {
            if (!static::hasFormula($custom_column)) {
                continue;
            }
            $columns[] = $custom_column;
        }
        return $columns;
    }

    /**
     * The result of a formula for a record, or null when it is not worked out (a value it
     * reads is empty, the formula is not one of numbers and + - * / ^ ( ), a division by zero).
     *
     * @param bool $empty_as_zero an empty value the formula reads counts as 0 (force_caculate)
     */
    public static function evaluate(string $formula, CustomValue $custom_value, ?CustomTable $custom_table = null, bool $empty_as_zero = false): ?float
    {
        [$state, $result] = static::work($formula, $custom_value, $custom_table, $empty_as_zero);
        return $state === static::RESULT ? $result : null;
    }

    /**
     * The state (RESULT, EMPTY, UNSUPPORTED) and the result of a formula for a record.
     *
     * @param array<string, array<int, array<string, mixed>>> $children
     * @return array{0: string, 1: float|null}
     */
    protected static function work(string $formula, CustomValue $custom_value, ?CustomTable $custom_table, bool $empty_as_zero, ?CustomValue $parent = null, array $children = []): array
    {
        $custom_table = $custom_table ?? $custom_value->custom_table;
        if (!isset($custom_table) || trim($formula) === '') {
            return [static::UNSUPPORTED, null];
        }
        $expression = $formula;
        foreach (CalcService::getCalcParamsFromString($formula, $custom_table) as $param) {
            $number = static::paramValue($param, $custom_value, $custom_table, $parent, $children);
            if (is_null($number)) {
                // calc.ts: an empty value is 0 with force_caculate, otherwise nothing is worked out
                if (!$empty_as_zero) {
                    return [static::EMPTY, null];
                }
                $number = 0.0;
            }
            $expression = str_replace(strval($param['key']), '(' . static::numberString($number) . ')', $expression);
        }
        return static::compute($expression);
    }

    /**
     * The number a part of a formula stands for, or null.
     *
     * @param array<string, mixed> $param one of CalcService::getCalcParamsFromString
     * @param array<string, array<int, array<string, mixed>>> $children
     */
    protected static function paramValue(array $param, CustomValue $custom_value, CustomTable $custom_table, ?CustomValue $parent = null, array $children = []): ?float
    {
        $splits = explode('.', strval(array_get($param, 'inner_key')));
        $column_name = strval(array_get($param, 'formula_column'));
        switch (array_get($param, 'type')) {
            case 'dynamic':
                return static::number(array_get($custom_value->value, $column_name));

            case 'select_table':
                $pivot = CustomColumn::getEloquent(strval(array_get($param, 'select_pivot_column')), $custom_table);
                $target_table = isset($pivot) ? CustomTable::getEloquent($pivot->getOption('select_target_table')) : null;
                $id = array_get($custom_value->value, strval(array_get($param, 'select_pivot_column')));
                if (!isset($target_table) || !is_numeric($id)) {
                    return null;
                }
                $target = static::record($target_table, $id);
                return isset($target) ? static::number(array_get($target->value, $column_name)) : null;

            case 'parent':
                if (isset($parent)) {
                    return static::number(array_get($parent->value, $column_name));
                }
                if (is_nullorempty($custom_value->parent_type) || is_nullorempty($custom_value->parent_id)) {
                    return null;
                }
                $parent_table = CustomTable::getEloquent($custom_value->parent_type);
                $parent = isset($parent_table) ? static::record($parent_table, $custom_value->parent_id) : null;
                return isset($parent) ? static::number(array_get($parent->value, $column_name)) : null;

            case 'sum':
            case 'summary':
            case 'count':
                $child_table = CustomTable::getEloquent($splits[0]);
                if (!isset($child_table)) {
                    return null;
                }
                // a record not saved yet has no children (as an empty list of rows on the form)
                $rows = $children[$splits[0]] ?? null;
                if (is_null($rows)) {
                    $rows = [];
                    $found = $custom_value->exists ? $custom_value->getChildrenValues($child_table) : [];
                    foreach (is_iterable($found) ? $found : [] as $child) {
                        $rows[] = $child->value;
                    }
                }
                if (array_get($param, 'type') === 'count') {
                    return floatval(count($rows));
                }
                $sum = 0.0;
                foreach ($rows as $row) {
                    $number = static::number(array_get($row, $column_name));
                    $sum += $number ?? 0.0;
                }
                return $sum;
        }
        return null;
    }

    /**
     * A stored value as a number (commas taken out), null when empty or not a number.
     *
     * @param mixed $value
     */
    protected static function number($value): ?float
    {
        if (is_null($value) || is_array($value) || is_object($value)) {
            return null;
        }
        $value = str_replace(',', '', trim(strval($value)));
        if ($value === '' || !is_numeric($value)) {
            return null;
        }
        return floatval($value);
    }

    protected static function numberString(float $number): string
    {
        $text = rtrim(rtrim(sprintf('%.12F', $number), '0'), '.');
        return $text === '' || $text === '-0' ? '0' : $text;
    }

    /**
     * The result as the column keeps it: an integer rounded, a decimal or currency to its digits.
     *
     * @return int|float
     */
    protected static function round(float $result, CustomColumn $custom_column)
    {
        if ($custom_column->column_type === ColumnType::INTEGER) {
            return intval(round($result));
        }
        $digits = $custom_column->getOption('decimal_digit');
        if (is_numeric($digits)) {
            return round($result, intval($digits));
        }
        return $result;
    }

    // ---------------------------------------------------------------- the arithmetic

    /**
     * + - * / ^ and brackets on numbers, with the precedence of math.js (^ before a sign:
     * -2^2 is -4; ^ from the right: 2^3^2 is 512); null when it is anything else or it gives
     * no number (a division by zero).
     */
    public static function calculate(string $expression): ?float
    {
        [$state, $result] = static::compute($expression);
        return $state === static::RESULT ? $result : null;
    }

    /**
     * The state (RESULT, EMPTY for a division by zero, UNSUPPORTED) and the result of an
     * expression of numbers.
     *
     * @return array{0: string, 1: float|null}
     */
    protected static function compute(string $expression): array
    {
        if (preg_match('/^[0-9.+\-*\/^()\s]*$/', $expression) !== 1) {
            return [static::UNSUPPORTED, null];
        }
        preg_match_all('/\d+(?:\.\d+)?|\.\d+|[+\-*\/^()]/', $expression, $matched);
        $tokens = $matched[0];
        if (count($tokens) === 0) {
            return [static::UNSUPPORTED, null];
        }
        $position = 0;
        try {
            $result = static::parseExpression($tokens, $position);
        } catch (\DivisionByZeroError $e) {
            // math.js gives Infinity, and calc.ts leaves the column empty
            return [static::EMPTY, null];
        } catch (\RuntimeException $e) {
            return [static::UNSUPPORTED, null];
        }
        if ($position !== count($tokens) || is_nan($result)) {
            return [static::UNSUPPORTED, null];
        }
        if (is_infinite($result)) {
            return [static::EMPTY, null];
        }
        return [static::RESULT, $result];
    }

    /**
     * @param array<int, string> $tokens
     */
    protected static function parseExpression(array $tokens, int &$position): float
    {
        $value = static::parseTerm($tokens, $position);
        while (isset($tokens[$position]) && in_array($tokens[$position], ['+', '-'], true)) {
            $operator = $tokens[$position++];
            $right = static::parseTerm($tokens, $position);
            $value = $operator === '+' ? $value + $right : $value - $right;
        }
        return $value;
    }

    /**
     * @param array<int, string> $tokens
     */
    protected static function parseTerm(array $tokens, int &$position): float
    {
        $value = static::parseFactor($tokens, $position);
        while (isset($tokens[$position]) && in_array($tokens[$position], ['*', '/'], true)) {
            $operator = $tokens[$position++];
            $right = static::parseFactor($tokens, $position);
            if ($operator === '/') {
                if ($right == 0.0) {
                    throw new \DivisionByZeroError('division by zero');
                }
                $value = $value / $right;
            } else {
                $value = $value * $right;
            }
        }
        return $value;
    }

    /**
     * A sign, or a power.
     *
     * @param array<int, string> $tokens
     */
    protected static function parseFactor(array $tokens, int &$position): float
    {
        $token = $tokens[$position] ?? null;
        if ($token === '+' || $token === '-') {
            $position++;
            $value = static::parseFactor($tokens, $position);
            return $token === '-' ? -$value : $value;
        }
        return static::parsePower($tokens, $position);
    }

    /**
     * A number or brackets, raised to a power (^, from the right; the power may have a sign).
     *
     * @param array<int, string> $tokens
     */
    protected static function parsePower(array $tokens, int &$position): float
    {
        $base = static::parsePrimary($tokens, $position);
        if (($tokens[$position] ?? null) !== '^') {
            return $base;
        }
        $position++;
        $exponent = static::parseFactor($tokens, $position);
        if ($base == 0.0 && $exponent < 0) {
            throw new \DivisionByZeroError('division by zero');
        }
        return floatval(pow($base, $exponent));
    }

    /**
     * @param array<int, string> $tokens
     */
    protected static function parsePrimary(array $tokens, int &$position): float
    {
        $token = $tokens[$position] ?? null;
        if ($token === '(') {
            $position++;
            $value = static::parseExpression($tokens, $position);
            if (($tokens[$position] ?? null) !== ')') {
                throw new \RuntimeException('bracket');
            }
            $position++;
            return $value;
        }
        if (is_string($token) && is_numeric($token)) {
            $position++;
            return floatval($token);
        }
        throw new \RuntimeException('number expected');
    }

    /**
     * Read each record of another table once while this runs: many rows of a form are calculated from the
     * same one. Only for work that saves nothing.
     *
     * @return mixed what $work gives
     */
    public static function withRecords(\Closure $work)
    {
        $before = static::$records;
        static::$records = $before ?? [];
        try {
            return $work();
        } finally {
            static::$records = $before;
        }
    }

    /**
     * A record a formula reads.
     *
     * @param mixed $id
     */
    protected static function record(CustomTable $table, $id): ?CustomValue
    {
        $key = $table->id . '.' . strval($id);
        if (isset(static::$records) && array_key_exists($key, static::$records)) {
            return static::$records[$key];
        }
        $record = getModelName($table)::find($id);
        if (isset(static::$records)) {
            static::$records[$key] = $record;
        }
        return $record;
    }
}
