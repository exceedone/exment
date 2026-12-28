<?php

namespace Exceedone\Exment\Database\Query\Grammars;

use Illuminate\Database\Query\Grammars\SqlServerGrammar as BaseGrammar;
use Illuminate\Database\Query\Builder;
use Exceedone\Exment\Enums\DatabaseDataType;
use Exceedone\Exment\Enums\GroupCondition;

class SqlServerGrammar extends BaseGrammar implements GrammarInterface
{
    use GrammarTrait;

    /**
     * Update statement removing a JSON key ("column->path->key"): the SQL Server form of MySQL's json_remove.
     * JSON_MODIFY in its default (lax) mode REMOVES the property when the new value is NULL
     * (learn.microsoft.com, JSON_MODIFY); a missing property is left as it is. Where clauses are compiled as
     * the MySQL grammar does (the caller passes where clauses without bindings, e.g. whereNotNull).
     *
     * @param \Illuminate\Database\Query\Builder $query
     */
    public function compileUpdateRemovingJsonKey($query, string $key): string
    {
        if (!empty($query->joins)) {
            throw new \LogicException('removing a JSON key through a join is not supported on SQL Server');
        }
        $table = $this->wrapTable($query->from);
        $path = explode('->', $key);
        $field = $this->wrapValue(array_shift($path));
        $accessor = "'$.\"" . implode('"."', $path) . "\"'";
        $wheres = $this->compileWheres($query);

        return trim("update {$table} set {$field} = JSON_MODIFY({$field}, {$accessor}, NULL) $wheres");
    }

    /**
     * Whether support wherein multiple column.
     *
     * @return bool
     */
    public function isSupportWhereInMultiple(): bool
    {
        return false;
    }


    /**
     * A list column as text. json_value returns NULL for a JSON array, so a "column->key" selector reads the key
     * with json_query (array) and falls back to json_value (scalar).
     */
    public function listColumnExpression(string $column): string
    {
        if (!str_contains($column, '->')) {
            return $this->wrap($column);
        }
        $parts = explode('->', $column);
        $jsonColumn = $this->wrap(array_shift($parts));
        $path = "'$.\"" . implode('"."', array_map(fn ($p) => str_replace("'", "''", $p), $parts)) . "\"'";
        return "COALESCE(JSON_QUERY($jsonColumn, $path), JSON_VALUE($jsonColumn, $path))";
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
        return ["cross apply STRING_SPLIT(REPLACE(REPLACE(REPLACE(REPLACE($column, '[', ''), ' ', ''), ']', ''), '\"', ''), ',') AS [list_items]", '[list_items].[value]'];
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
        $index = $this->listColumnExpression($column);
        $queryStr = "STRING_SPLIT(REPLACE(REPLACE(REPLACE(REPLACE($index, '[', ''), ' ', ''), ']', ''), '\"', ''), ',')";

        // definition table name
        $tableNameAs = "{$tableName}_exists";
        $tableNameWrap = $this->wrapTable($tableName);
        $tableNameWrapAs = $this->wrapTable($tableNameAs);

        // CREATE "CROSS APPLY"
        $fromRaw = "$tableNameWrap as $tableNameWrapAs CROSS APPLY $queryStr AS CROSS_APPLY_TABLE";

        $func = $isNot ? 'whereNotExists' : 'whereExists';
        $builder->{$func}(function ($query) use ($values, $fromRaw, $tableNameWrap, $tableNameWrapAs) {
            $query->select(\DB::raw(1))
                // fromRaw is wrapped.
                ->fromRaw($fromRaw)
                // $tableNameWrapAs and $tableNameWrap is wrapped.
                ->whereRaw("$tableNameWrapAs.id = $tableNameWrap.id")
                ->whereIn("CROSS_APPLY_TABLE.value", array_map('strval', toArray($values)));
        });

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
        $index = $this->listColumnExpression($column);
        $baseColumnWrap = $this->wrap($baseColumn);
        $queryStr = "STRING_SPLIT(REPLACE(REPLACE(REPLACE(REPLACE($index, '[', ''), ' ', ''), ']', ''), '\"', ''), ',')";

        // Element by element, as text: an invalid element ('abc') simply never equals an id, and a text compare
        // cannot raise a conversion error (an int compare would). NULL / '' yield no matching element.
        // The split is correlated to the outer column directly: $tableName may be a join target ("t AS alias").
        $func = $isNot ? 'whereNotExists' : 'whereExists';
        $builder->{$func}(function ($query) use ($queryStr, $baseColumnWrap) {
            $query->select(\DB::raw(1))
                ->fromRaw("$queryStr AS [CROSS_APPLY_TABLE]")
                ->whereRaw("[CROSS_APPLY_TABLE].[value] = CAST($baseColumnWrap AS nvarchar(40))");
        });

        return $builder;

//        TODO: unreachable statement
//        $index = $this->wrap($column);
//        $baseColumnIndex = $this->wrap($baseColumn);
//
//        if ($isNot) {
//            $queryStr = "NOT FIND_IN_SET({$baseColumnIndex}, IFNULL(REPLACE(REPLACE(REPLACE(REPLACE($index, '[', ''), ' ', ''), ']', ''), '\\\"', ''), ''))";
//        } else {
//            $queryStr = "FIND_IN_SET({$baseColumnIndex}, REPLACE(REPLACE(REPLACE(REPLACE($index, '[', ''), ' ', ''), ']', ''), '\\\"', ''))";
//        }
//
//        $func = $isOr ? 'orWhereRaw' : 'whereRaw';
//        $builder->{$func}($queryStr);
//
//        return $builder;
    }


    /**
     * Get cast column string
     *
     * @param string $type
     * @param string $column
     * @param array $options
     * @return string
     */
    // @phpstan-ignore-next-line
    public function getCastColumn($type, $column, $options = [])
    {
        // @phpstan-ignore-next-line
        $cast = $this->getCastString($type, $column, $options);

        $column = $this->wrap($column);

        return "convert($cast, $column)";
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
                return 'int';
            case DatabaseDataType::TYPE_DECIMAL:
                return 'decimal';
            case DatabaseDataType::TYPE_STRING:
            case DatabaseDataType::TYPE_STRING_MULTIPLE:
                return 'nvarchar';
            case DatabaseDataType::TYPE_DATE:
                return 'date';
            case DatabaseDataType::TYPE_DATETIME:
                return 'datetime2(0)';
            case DatabaseDataType::TYPE_TIME:
                return 'time(0)';
        }
        return 'nvarchar';
    }



    /**
     * Get cast string
     *
     * @param string $type
     * @param bool $addOption
     * @param array $options
     * @return string
     */
    // @phpstan-ignore-next-line
    public function getCastString($type, $addOption = false, $options = [])
    {
        $cast = '';
        switch ($type) {
            case DatabaseDataType::TYPE_INTEGER:
                // 64 bit, as MySQL's "signed": an int stops the whole query at the first value over 2147483647
                $cast = 'bigint';
                break;
            case DatabaseDataType::TYPE_DECIMAL:
                $cast = 'decimal';
                break;
            case DatabaseDataType::TYPE_STRING:
            case DatabaseDataType::TYPE_STRING_MULTIPLE:
                $cast = 'nvarchar';
                break;
            case DatabaseDataType::TYPE_DATE:
                $cast = 'date';
                break;
            case DatabaseDataType::TYPE_DATETIME:
                $cast = 'datetime2(0)';
                break;
            case DatabaseDataType::TYPE_TIME:
                $cast = 'time(0)';
                break;
        }

        if (!$addOption) {
            return $cast;
        }

        $length = array_get($options, 'length') ?? 50;

        switch ($type) {
            case DatabaseDataType::TYPE_DECIMAL:
                $decimal_digit = array_get($options, 'decimal_digit') ?? 2;
                $length = ($length > 38 ? 38 : $length);
                $cast .= "($length, $decimal_digit)";
                break;

            case DatabaseDataType::TYPE_STRING:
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
                return "format(datepart(YEAR, $column), '0000')";
            case GroupCondition::YM:
                return "format(datepart(YEAR, $column), '0000') + '-' + format(datepart(MONTH, $column), '00')";
            case GroupCondition::YMD:
                return "format(datepart(YEAR, $column), '0000') + '-' + format(datepart(MONTH, $column), '00') + '-' + format(datepart(DAY, $column), '00')";
            case GroupCondition::M:
                return "format(datepart(MONTH, $column), '00')";
            case GroupCondition::D:
                return "format(datepart(DAY, $column), '00')";
            case GroupCondition::W:
                if ($groupBy) {
                    return "datepart(WEEKDAY, $column)";
                }
                return $this->getWeekdayCaseWhenQuery("datepart(WEEKDAY, $column)");
            case GroupCondition::YMDHIS:
                return "format(datepart(YEAR, $column), '0000') + '-' + format(datepart(MONTH, $column), '00') + '-' + format(datepart(DAY, $column), '00') + ' ' + format(datepart(HOUR, $column), '00') + ':' + format(datepart(MINUTE, $column), '00') + ':' + format(datepart(SECOND, $column), '00')";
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
     * Get case when query
     * *Convert starting 0 start*
     *
     * @return string
     */
    // @phpstan-ignore-next-line
    protected function getWeekdayCaseWhenQuery($str)
    {
        $queries = [];

        // get weekday and no list
        $weekdayNos = $this->getWeekdayNolist();

        foreach ($weekdayNos as $no => $weekdayKey) {
            $queries[] = "when {$no} then '$weekdayKey'";
        }

        $queries[] = "else ''";

        $when = implode(" ", $queries);
        return "(case {$str} {$when} end)";
    }

    // @phpstan-ignore-next-line
    protected function getWeekdayNolist()
    {
        // fixed mysql server
        return [
            '1' => '0',
            '2' => '1',
            '3' => '2',
            '4' => '3',
            '5' => '4',
            '6' => '5',
            '7' => '6',
        ];
    }

    /**
     * Compile an insert and get ID statement into SQL.
     *
     * @param  Builder  $query
     * @param  array   $values
     * @param  string  $sequence
     * @return string
     */
    // @phpstan-ignore-next-line
    public function compileInsertGetId(Builder $query, $values, $sequence)
    {
        if (strtoupper($sequence) == 'ID' && array_has($values, $sequence) && isset($values[$sequence])) {
            // set IDENTITY_INSERT in query.
            return $this->compileEnableIdentityInsert($query->from) . parent::compileInsertGetId($query, $values, $sequence) . $this->compileDisableIdentityInsert($query->from);
        }
        return parent::compileInsertGetId($query, $values, $sequence);
    }

    /**
     * Compile the query to set enable IDENTITY_INSERT
     *
     * @param string $tableName
     * @return string query string
     */
    public function compileEnableIdentityInsert(string $tableName)
    {
        return "SET IDENTITY_INSERT {$this->wrapTable($tableName)} ON;  ";
    }

    /**
     * Compile the query to set diesable IDENTITY_INSERT
     *
     * @param string $tableName
     * @return string
     */
    public function compileDisableIdentityInsert(string $tableName)
    {
        return "SET IDENTITY_INSERT {$this->wrapTable($tableName)} OFF; ";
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
        return $this->wrap($value, $prefixAlias);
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
        return $this->wrap($column);
    }
}
