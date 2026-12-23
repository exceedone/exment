<?php

namespace Exceedone\Exment\Database\Query;

use Exceedone\Exment\Services\Storage\TypedComparison;
use Illuminate\Contracts\Support\Arrayable;

/**
 * The conditions on a typed column of a custom table (`pcol_<suuid>`: a number, a date, a time, an id, yes/no) compare
 * a value of the type of the column (TypedComparison): "10A" finds nothing, not the row of 10. Every other condition is
 * the one of Laravel, with the same SQL and bindings.
 *
 * A text with a character outside the BMP, compared with the index column of a text: WideCharacters.
 *
 * orWhere, whereNot, whereNotIn, the array form of where, a where of a model, of a join, of an update and of a delete
 * all come through the three methods here. whereRaw, havingRaw and whereColumn do not.
 *
 * @mixin \Illuminate\Database\Query\Builder
 */
trait ComparesTypedColumns
{
    /**
     * @param mixed $column
     * @param mixed $operator
     * @param mixed $value
     * @param string $boolean
     * @return $this
     */
    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        $two = func_num_args() === 2;
        $type = TypedComparison::typeOf($column);
        if ($type !== null) {
            if ($two || !is_string($operator) || $this->invalidOperator($operator)) {
                [$mark, $compared] = ['=', $operator];
            } else {
                [$mark, $compared] = [$operator, $value];
            }
            if (!is_null($compared)) {
                return $this->whereTyped($type, $column, TypedComparison::condition($type, $mark, $compared), $boolean);
            }
        }
        if (WideCharacters::has($two || is_null($value) ? $operator : $value)) {
            // where($key, $value), and an operator Laravel does not know is the value
            $equals = $two || !is_string($operator) || $this->invalidOperator($operator);
            $wide = WideCharacters::condition($this, $column, $equals ? '=' : $operator, $equals ? $operator : $value);
            if ($wide !== null) {
                return $this->whereRaw($wide[0], $wide[1], $boolean);
            }
        }
        /** @phpstan-ignore-next-line the arguments of the caller */
        return $two ? parent::where($column, $operator) : parent::where($column, $operator, $value, $boolean);
    }

    /**
     * @param mixed $column
     * @param mixed $values
     * @param string $boolean
     * @param bool $not
     * @return $this
     */
    public function whereIn($column, $values, $boolean = 'and', $not = false)
    {
        if (is_array($values) || $values instanceof Arrayable) {
            $type = TypedComparison::typeOf($column);
            if ($type !== null) {
                $values = $values instanceof Arrayable ? $values->toArray() : $values;
                $typed = TypedComparison::list($type, $values, boolval($not));
                if (count($typed) === 0 && count($values) > 0) {
                    return $this->whereTyped($type, $column, [$not ? TypedComparison::FILLED : TypedComparison::NONE], $boolean);
                }
                $values = $typed;
            }
            $values = $values instanceof Arrayable ? $values->toArray() : $values;
            if (WideCharacters::inList($this, $column, $values)) {
                return $this->where(function ($query) use ($column, $values, $not) {
                    $wide = array_filter($values, [WideCharacters::class, 'has']);
                    $query->whereIn($column, array_values(array_diff_key($values, $wide)), 'and', $not);
                    foreach ($wide as $value) {
                        $query->where($column, $not ? '<>' : '=', $value, $not ? 'and' : 'or');
                    }
                }, null, null, $boolean);
            }
        }
        /** @phpstan-ignore-next-line the arguments of the caller */
        return parent::whereIn($column, $values, $boolean, $not);
    }

    /**
     * @param mixed $column
     * @param iterable<mixed> $values
     * @param string $boolean
     * @param bool $not
     * @return $this
     */
    public function whereBetween($column, iterable $values, $boolean = 'and', $not = false)
    {
        $type = is_array($values) ? TypedComparison::typeOf($column) : null;
        if ($type !== null) {
            $values = array_slice(array_values(\Illuminate\Support\Arr::flatten((array)$values)), 0, 2);
            if (count($values) === 2 && !is_null($values[0]) && !is_null($values[1])) {
                $from = TypedComparison::condition($type, '>=', $values[0]);
                $to = TypedComparison::condition($type, '<=', $values[1]);
                if ($from[0] === TypedComparison::COMPARE && $to[0] === TypedComparison::COMPARE && ($from[1] ?? '') === '>=' && ($to[1] ?? '') === '<=') {
                    /** @phpstan-ignore-next-line the arguments of the caller */
                    return parent::whereBetween($column, [$from[2] ?? null, $to[2] ?? null], $boolean, $not);
                }
                return $this->where(function ($query) use ($column, $values, $not) {
                    $query->where($column, $not ? '<' : '>=', $values[0]);
                    $query->where($column, $not ? '>' : '<=', $values[1], $not ? 'or' : 'and');
                }, null, null, $boolean);
            }
        }
        /** @phpstan-ignore-next-line the arguments of the caller */
        return parent::whereBetween($column, $values, $boolean, $not);
    }

    /**
     * @param mixed $column
     * @param array{0: string, 1?: string, 2?: mixed} $condition TypedComparison::condition()
     * @return $this
     */
    private function whereTyped(string $type, $column, array $condition, string $boolean)
    {
        [$kind, $operator, $value] = $condition + [1 => '=', 2 => null];
        if ($kind === TypedComparison::COMPARE) {
            /** @phpstan-ignore-next-line a column name or an expression */
            return parent::where($column, $operator, $value, $boolean);
        }
        if ($kind === TypedComparison::RANGES) {
            $value = TypedComparison::withRows($this->connection, $column, (array)$value);
            if (count($value) === 0) {
                return $this->whereTyped($type, $column, [TypedComparison::NONE], $boolean);
            }
            return $this->where(function ($query) use ($column, $value) {
                foreach ($value as [$low, $from, $high, $to]) {
                    if ($low === '>=' && $high === '<=') {
                        $query->orWhereBetween($column, [$from, $to]);
                        continue;
                    }
                    $query->orWhere(function ($query) use ($column, $low, $from, $high, $to) {
                        $query->where($column, $low, $from)->where($column, $high, $to);
                    });
                }
            }, null, null, $boolean);
        }
        if ($kind === TypedComparison::TEXT) {
            $text = TypedComparison::textExpression($type, strval($this->grammar->wrap($column)));
            /** @phpstan-ignore-next-line a column name or an expression */
            return parent::where($text === null ? $column : new \Illuminate\Database\Query\Expression($text), $operator, $value, $boolean);
        }
        // whereNot(): the opposite of "no row" is every row with a value, as SQL answers for a value
        $negated = str_ends_with($boolean, ' not');
        $boolean = $negated ? substr($boolean, 0, -4) : $boolean;
        if (($kind === TypedComparison::FILLED) !== $negated) {
            /** @phpstan-ignore-next-line a column name or an expression */
            return $this->whereNotNull($column, $boolean);
        }
        return $this->whereRaw('1 = 0', [], $boolean);
    }
}
