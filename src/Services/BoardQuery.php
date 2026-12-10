<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\ColumnItems\CustomItem;
use Exceedone\Exment\Enums\DatabaseDataType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;

/**
 * The counts and the sums of the pages of the applications of the packs (SalesApp, AssetApp,
 * ContractApp, ExpenseApp, GeneralApp, HrApp), made by the database (ISS03086): the rows are no
 * longer all read to be added up in PHP.
 *
 * - groups(): the rows grouped by the stored values of some columns, as the summary views group
 *   them (the index of a column when it has one, else its JSON value); for each group its count,
 *   the sum of a column (cast as the summary views cast it), and its first row. The page reads the
 *   values of the group from that row (getValue(), the labels too), so a group is counted as the
 *   rows were before, one by one.
 * - before() / after(): a first narrowing of the rows of the lists by a date (an ISO date, as Exment
 *   keeps them). It keeps every row the page may show (and some more: an empty date); the page
 *   checks each row it reads as before.
 *
 * Always through the query of the model: the rows the person who looks may read.
 */
class BoardQuery
{
    /**
     * SQL made here from the names of the columns (wrapped by the grammar) and fixed text, with
     * the values bound: an expression for the query builder. Not a value of a person: those are
     * bound (?), never put in the text.
     *
     * @return \Illuminate\Database\Query\Expression<literal-string>
     */
    public static function raw(string $sql): \Illuminate\Database\Query\Expression
    {
        // the text is made of wrapped names and fixed SQL
        /** @var literal-string $sql */
        return new \Illuminate\Database\Query\Expression($sql);
    }

    /**
     * The column in SQL, with its table: its index when it has one, else its JSON value.
     */
    public static function column(CustomTable $table, string $name): string
    {
        $column = CustomColumn::getEloquent($name, $table);
        $key = $column instanceof CustomColumn ? $column->getQueryKey() : 'value->' . $name;
        return \DB::getQueryGrammar()->wrap(getDBTableName($table) . '.' . $key);
    }

    /**
     * The column as a number, as the summary views cast it (an empty value is none).
     */
    public static function number(CustomTable $table, string $name): string
    {
        $cast = null;
        $column = CustomColumn::getEloquent($name, $table);
        if ($column instanceof CustomColumn) {
            $item = $column->column_item;
            if ($item instanceof CustomItem) {
                $cast = $item->getCastName(true);
            }
        }
        if (!is_string($cast) || $cast === '') {
            /** @phpstan-ignore-next-line the grammars of Exment */
            $cast = \DB::getQueryGrammar()->getCastString(DatabaseDataType::TYPE_DECIMAL, true, ['length' => 38, 'decimal_digit' => 8]);
        }
        return 'CAST(NULLIF(' . static::column($table, $name) . ", '') AS " . $cast . ')';
    }

    /**
     * The rows of a query grouped by the stored values of columns (none: all in one group).
     *
     * @param \Illuminate\Database\Eloquent\Builder<CustomValue> $query the query of the model (the scope of the person who looks)
     * @param array<int, string> $columns
     * @param string|null $sum the column added up
     * @return array<int, array{row: CustomValue, count: int, sum: float}> in the order of their first rows
     */
    public static function groups($query, CustomTable $table, array $columns, ?string $sum = null): array
    {
        $grammar = \DB::getQueryGrammar();
        $id = $grammar->wrap(getDBTableName($table) . '.id');
        $select = 'min(' . $id . ') as board_row, count(*) as board_count';
        if (isset($sum)) {
            $select .= ', sum(' . static::number($table, $sum) . ') as board_sum';
        }
        $base = (clone $query)->toBase();
        $base->select(static::raw($select));
        foreach ($columns as $column) {
            $base->groupBy(static::raw(static::column($table, $column)));
        }
        $groups = [];
        foreach ($base->get() as $group) {
            $first = $group->board_row ?? null;
            if (!isset($first)) {
                continue;
            }
            $groups[intval($first)] = ['count' => intval($group->board_count ?? 0), 'sum' => isset($sum) ? floatval($group->board_sum ?? 0) : 0.0];
        }
        if (count($groups) === 0) {
            return [];
        }
        ksort($groups);
        $rows = $table->getValueModel()->query()->whereIn(getDBTableName($table) . '.id', array_keys($groups))->get()->keyBy('id');
        $out = [];
        foreach ($groups as $first => $group) {
            $row = $rows->get($first);
            if ($row instanceof CustomValue) {
                $out[] = ['row' => $row] + $group;
            }
        }
        return $out;
    }

    /**
     * The rows whose date is before the day (or empty): the date of a row on or before the day
     * before it is kept.
     *
     * @param \Illuminate\Database\Eloquent\Builder<CustomValue> $query
     * @return \Illuminate\Database\Eloquent\Builder<CustomValue>
     */
    public static function before($query, CustomTable $table, string $column, \Carbon\Carbon $day)
    {
        return $query->whereRaw(static::raw(static::column($table, $column) . ' < ?'), [$day->format('Y-m-d')]);
    }

    /**
     * The rows whose date is on or after the day.
     *
     * @param \Illuminate\Database\Eloquent\Builder<CustomValue> $query
     * @return \Illuminate\Database\Eloquent\Builder<CustomValue>
     */
    public static function after($query, CustomTable $table, string $column, \Carbon\Carbon $day)
    {
        return $query->whereRaw(static::raw(static::column($table, $column) . ' >= ?'), [$day->format('Y-m-d')]);
    }
}
