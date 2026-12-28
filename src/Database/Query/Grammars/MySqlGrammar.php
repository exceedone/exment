<?php

namespace Exceedone\Exment\Database\Query\Grammars;

use Illuminate\Database\Query\Grammars\MySqlGrammar as BaseGrammar;
use Exceedone\Exment\Database\Query\WideCharacters;
use Exceedone\Exment\Enums\DatabaseDataType;
use Exceedone\Exment\Enums\GroupCondition;

class MySqlGrammar extends BaseGrammar implements GrammarInterface
{
    use GrammarTrait;
    use TranslatesValuePaths;


    // @phpstan-ignore-next-line
    public function compileUpdateRemovingJsonKey($query, string $key): string
    {
        $table = $this->wrapTable($query->from);

        // Creating json value

        $path = explode('->', $key);

        $field = $this->wrapValue(array_shift($path));

        $accessor = "'$.\"".implode('"."', $path)."\"'";

        $column = "{$field} = json_remove({$field}, {$accessor})";

        // If the query has any "join" clauses, we will setup the joins on the builder
        // and compile them so we can attach them to this update, as update queries
        // can get join statements to attach to other tables when they're needed.
        $joins = '';

        if (isset($query->joins)) {
            // @phpstan-ignore-next-line
            $joins = ' '.$this->compileJoins($query, $query->joins);
        }

        // Of course, update queries may also be constrained by where clauses so we'll
        // need to compile the where clauses and attach it to the query so only the
        // intended records are updated by the SQL statements we generate to run.
        $wheres = $this->inQuery($query, fn () => $this->compileWheres($query));

        return trim("update {$table}{$joins} set $column $wheres");
    }

    /**
     * A typed text column compared as binary (PhysicalTextSearch::binary(): `pcol_<suuid> COLLATE utf8mb4_bin`, the
     * key of a text column without the search index with exment.storage_text_on_pcol on) is wrapped as the column
     * name followed by the COLLATE clause: `t`.`pcol_x` COLLATE utf8mb4_bin, in a where, an order by, a group by and
     * a select alike. As the name of a column that is written it has no COLLATE (naming()). Every other name is wrapped
     * as before.
     *
     * @param list<string> $segments
     * @return string
     */
    protected function wrapSegments($segments)
    {
        $last = array_pop($segments);
        if ($last !== null) {
            $split = \Exceedone\Exment\Services\Storage\PhysicalTextSearch::splitBinary(strval($last));
            if ($split !== null) {
                $segments[] = $split[0];
                return parent::wrapSegments($segments) . ($this->namesWritten ? '' : ' COLLATE ' . $split[1]);
            }
            $segments[] = $last;
        }
        return parent::wrapSegments($segments);
    }

    /** @var bool whether the names wrapped now are the columns a statement writes */
    private $namesWritten = false;

    /**
     * The part of a statement that names the columns it writes. The conditions, the order and a query it reads from are
     * written outside of it.
     *
     * @param \Closure(): string $compile
     */
    private function naming(\Closure $compile): string
    {
        $before = $this->namesWritten;
        $this->namesWritten = true;
        try {
            return $compile();
        } finally {
            $this->namesWritten = $before;
        }
    }

    /**
     * @param array<mixed> $values
     * @return string
     */
    protected function compileUpdateColumns(\Illuminate\Database\Query\Builder $query, array $values)
    {
        return $this->naming(fn () => parent::compileUpdateColumns($query, $values));
    }

    /**
     * @param array<mixed> $values
     * @return string
     */
    public function compileInsert(\Illuminate\Database\Query\Builder $query, array $values)
    {
        return $this->naming(fn () => parent::compileInsert($query, $values));
    }

    /**
     * @param array<mixed> $columns
     * @return string
     */
    public function compileInsertUsing(\Illuminate\Database\Query\Builder $query, array $columns, string $sql)
    {
        return $this->naming(fn () => parent::compileInsertUsing($query, $columns, $sql));
    }

    /**
     * @param array<mixed> $values
     * @param array<mixed> $uniqueBy
     * @param array<mixed> $update
     * @return string
     */
    public function compileUpsert(\Illuminate\Database\Query\Builder $query, array $values, array $uniqueBy, array $update)
    {
        return $this->naming(fn () => parent::compileUpsert($query, $values, $uniqueBy, $update));
    }

    /**
     * The IGNORE INDEX of a summary (SummaryIndexHint) without the index of a column the query filters by: the
     * conditions of the screen come after the hint was put. A condition on a joined table filters by the columns of its
     * join too (the records of the customers of a region are found by the index of the reference to the customer). Any
     * other hint is compiled as before.
     *
     * @param \Illuminate\Database\Query\IndexHint $indexHint
     * @return string
     */
    protected function compileIndexHint(\Illuminate\Database\Query\Builder $query, $indexHint)
    {
        if ($indexHint->type === 'ignore') {
            $joins = array_map(function ($join) use ($query) {
                $table = is_string($join->table) ? preg_split('/\s+as\s+/i', $join->table) : false;
                // a subquery filters by itself: null, its columns always count
                return [$table === false ? null : strval(end($table)), $this->compileJoins($query, [$join])];
            }, $query->joins ?? []);
            $index = \Exceedone\Exment\Services\Search\SummaryIndexHint::withoutFiltered(strval($indexHint->index), $this->compileWheres($query), $joins);
            $indexHint = new \Illuminate\Database\Query\IndexHint('ignore', $index);
        }
        return parent::compileIndexHint($query, $indexHint);
    }

    /**
     * Whether support wherein multiple column.
     *
     * @return bool
     */
    public function isSupportWhereInMultiple(): bool
    {
        return true;
    }


    /**
     * wherein string.
     * Ex. column is 1,12,23,31 , and want to match 1, getting.
     *
     * @param \Illuminate\Database\Query\Builder $builder
     * @param string $tableName database table name
     * @param string $column target table name
     * @param mixed $values one value, or a list of them (array or Collection)
     * @return \Illuminate\Database\Query\Builder
     */
    public function whereInArrayString($builder, string $tableName, string $column, $values, bool $isOr = false, bool $isNot = false)
    {
        $index = $this->wrap($column);
        if (count(array_filter(is_list($values) ? toArray($values) : [$values], [WideCharacters::class, 'has'])) > 0) {
            // the index column holds "?" for an emoji: the value itself
            $index = WideCharacters::exact($this, $column, $builder) ?? $index;
        }

        if ($isNot) {
            $queryStr = "NOT FIND_IN_SET(?, IFNULL(REPLACE(REPLACE(REPLACE(REPLACE($index, '[', ''), ' ', ''), ']', ''), '\\\"', ''), ''))";
        } else {
            $queryStr = "FIND_IN_SET(?, REPLACE(REPLACE(REPLACE(REPLACE($index, '[', ''), ' ', ''), ']', ''), '\\\"', ''))";
        }

        if (is_list($values)) {
            $func = $isOr ? 'orWhere' : 'where';
            $builder->{$func}(function ($query) use ($queryStr, $values, $isNot) {
                $subfunc = $isNot ? 'whereRaw' : 'orWhereRaw';
                foreach ($values as $i) {
                    $query->{$subfunc}($queryStr, $i);
                }
            });
        } else {
            $func = $isOr ? 'orWhereRaw' : 'whereRaw';
            $builder->{$func}($queryStr, $values);
        }

        return $builder;
    }

    /**
     * wherein column.
     * Ex. column is 1,12,23,31 , and want to match 1, getting.
     *
     * @param \Illuminate\Database\Query\Builder $builder
     * @param string $tableName database table name
     * @param string $baseColumn join base column
     * @param string $column target table name
     * @return \Illuminate\Database\Query\Builder
     */
    public function whereInArrayColumn($builder, string $tableName, string $baseColumn, string $column, bool $isOr = false, bool $isNot = false)
    {
        $index = $this->wrap($column);
        $baseColumnIndex = $this->wrap($baseColumn);

        if ($isNot) {
            $queryStr = "NOT FIND_IN_SET({$baseColumnIndex}, IFNULL(REPLACE(REPLACE(REPLACE(REPLACE($index, '[', ''), ' ', ''), ']', ''), '\\\"', ''), ''))";
        } else {
            $queryStr = "FIND_IN_SET({$baseColumnIndex}, REPLACE(REPLACE(REPLACE(REPLACE($index, '[', ''), ' ', ''), ']', ''), '\\\"', ''))";
        }

        $func = $isOr ? 'orWhereRaw' : 'whereRaw';
        $builder->{$func}($queryStr);

        return $builder;
    }


    /**
     * The items of a column that holds a list (["1", "2"], also "1,2" of before), a row for each: what comes after the
     * table in "from", and the text of the item. An empty list, and what is no list, has none.
     *
     * @param string $column the column, quoted
     * @return array{0: string, 1: string}
     */
    public function listItems(string $column): array
    {
        $list = "REPLACE(REPLACE(REPLACE(REPLACE($column, '[', ''), ' ', ''), ']', ''), '\"', '')";
        $json = "CONCAT('[\"', REPLACE($list, ',', '\",\"'), '\"]')";
        return ["cross join json_table(if(json_valid($json), $json, '[]'), '$[*]' columns (`item` varchar(255) path '$')) as `list_items`", '`list_items`.`item`'];
    }

    /**
     * Get cast column string
     *
     * @return string
     */
    // @phpstan-ignore-next-line
    public function getCastColumn($type, $column, $options = [])
    {
        $cast = $this->getCastString($type, $column, $options);

        $column = $this->wrap($column);

        return "CAST($column AS $cast)";
    }

    /**
     * Get column type string. Almost use virtual column.
     *
     * @return string
     */
    // @phpstan-ignore-next-line
    public function getColumnTypeString($type)
    {
        switch ($type) {
            case DatabaseDataType::TYPE_INTEGER:
                return 'bigint';
            case DatabaseDataType::TYPE_DECIMAL:
                return 'decimal';
            case DatabaseDataType::TYPE_STRING:
            case DatabaseDataType::TYPE_STRING_MULTIPLE:
                return 'nvarchar(768)';
            case DatabaseDataType::TYPE_DATE:
                return 'date';
            case DatabaseDataType::TYPE_DATETIME:
                return 'datetime';
            case DatabaseDataType::TYPE_TIME:
                return 'time';
        }
        return 'nvarchar(768)';
    }

    /**
     * Get cast string
     *
     * @return string
     */
    // @phpstan-ignore-next-line
    public function getCastString($type, $addOption = false, $options = [])
    {
        $cast = '';
        switch ($type) {
            case DatabaseDataType::TYPE_INTEGER:
                $cast = 'signed';
                break;
            case DatabaseDataType::TYPE_DECIMAL:
                $cast = 'decimal';
                break;
            case DatabaseDataType::TYPE_STRING:
            case DatabaseDataType::TYPE_STRING_MULTIPLE:
                $cast = 'varchar';
                break;
            case DatabaseDataType::TYPE_DATE:
                $cast = 'date';
                break;
            case DatabaseDataType::TYPE_DATETIME:
                $cast = 'datetime';
                break;
            case DatabaseDataType::TYPE_TIME:
                $cast = 'time';
                break;
        }

        if (!$addOption) {
            return $cast;
        }

        $length = array_get($options, 'length') ?? 50;

        switch ($type) {
            case DatabaseDataType::TYPE_DECIMAL:
                $decimal_digit = array_get($options, 'decimal_digit') ?? 2;
                $cast .= "($length, $decimal_digit)";
                break;

            case DatabaseDataType::TYPE_STRING:
            case DatabaseDataType::TYPE_STRING_MULTIPLE:
                $cast .= "($length)";
                break;
        }

        return $cast;
    }

    /**
     * Get date format string
     *
     * @param GroupCondition $groupCondition Y, YM, YMD, ...
     * @param string $column column name
     * @param bool $groupBy if group by query, return true
     *
     * @return string|null
     */
    // @phpstan-ignore-next-line
    public function getDateFormatString($groupCondition, $column, $groupBy = false, $wrap = true)
    {
        if ($wrap) {
            $column = $this->wrap($column);
        } elseif ($this->isJsonSelector($column)) {
            $column = $this->wrapJsonUnquote($column);
        }

        switch ($groupCondition) {
            case GroupCondition::Y:
                return "date_format($column, '%Y')";
            case GroupCondition::YM:
                return "date_format($column, '%Y-%m')";
            case GroupCondition::YMD:
                return "date_format($column, '%Y-%m-%d')";
            case GroupCondition::M:
                return "date_format($column, '%m')";
            case GroupCondition::D:
                return "date_format($column, '%d')";
            case GroupCondition::W:
                return "date_format($column, '%w')";
            case GroupCondition::YMDHIS:
                // not use
                return null;
        }

        return null;
    }

    /**
     * convert carbon date to date format
     *
     * @param GroupCondition $groupCondition Y, YM, YMD, ...
     * @param \Carbon\Carbon $carbon
     *
     * @return string|null
     */
    public function convertCarbonDateFormat($groupCondition, $carbon)
    {
        switch ($groupCondition) {
            case GroupCondition::Y:
                return $carbon->format('Y');
            case GroupCondition::YM:
                return $carbon->format('Y-m');
            case GroupCondition::YMD:
                return $carbon->format('Y-m-d');
            case GroupCondition::M:
                return $carbon->format('m');
            case GroupCondition::D:
                return $carbon->format('d');
            case GroupCondition::W:
                return $carbon->format('w');
            case GroupCondition::YMDHIS:
                return $carbon->format('Y-m-d H:i:s');
        }

        return null;
    }

    /**
     * Wrap and add json_unquote if needs
     *
     * @param mixed $value
     * @param boolean $prefixAlias
     * @return string
     */
    public function wrapJsonUnquote($value, $prefixAlias = false)
    {
        return "json_unquote(" . $this->wrap($value, $prefixAlias) . ")";
    }

    /**
     * Wrap and add json_extract if needs
     *
     * @param mixed $column
     * @param string $path
     * @return string
     */
    public function wrapJsonExtract($column, $path = '$')
    {
        return "json_extract({$this->wrap($column)}, '{$path}')";
    }

    /**
     * Two columns compared (whereColumn, the ON of a join): a text column without the search index, whose key is compared
     * as binary (PhysicalTextSearch::binary()), against one with it. On a JSON table the collation of the index column
     * decides there (`column_x = value->y`); an explicit COLLATE would, so it is left out.
     *
     * @param array{first: mixed, operator: string, second: mixed} $where
     * @return string
     */
    protected function whereColumn(\Illuminate\Database\Query\Builder $query, $where)
    {
        $keys = [];
        foreach (['first', 'second'] as $side) {
            $name = is_string($where[$side]) ? \Exceedone\Exment\Services\Storage\PhysicalTextSearch::columnName($where[$side]) : $where[$side];
            $keys[$side] = [$name !== $where[$side], $name,
                is_string($where[$side]) && \Exceedone\Exment\Services\Storage\PhysicalNaming::isStagingName(strval(last(explode('.', $where[$side]))))];
        }
        if (($keys['first'][0] && $keys['second'][2]) || ($keys['second'][0] && $keys['first'][2])) {
            $where = array_merge($where, ['first' => $keys['first'][1], 'second' => $keys['second'][1]]);
        }
        return parent::whereColumn($query, $where);
    }
}
