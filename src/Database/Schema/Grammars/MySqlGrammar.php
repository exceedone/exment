<?php

namespace Exceedone\Exment\Database\Schema\Grammars;

use Illuminate\Database\Schema\Grammars\MySqlGrammar as BaseGrammar;
use Exceedone\Exment\Model\CustomColumn;

class MySqlGrammar extends BaseGrammar implements GrammarInterface
{
    /**
     * Compile the query to get version
     *
     * @return string
     */
    public function compileGetVersion()
    {
        return "select version()";
    }

    /**
     * Compile the query to show tables
     *
     * @return string
     */
    public function compileGetTableListing()
    {
        return "show full tables where Table_Type = 'BASE TABLE'";
    }

    /**
     * Compile the query to get column difinitions
     *
     * @return string
     */
    // @phpstan-ignore-next-line
    public function compileColumnDefinitions($tableName)
    {
        return "show columns from {$this->wrapTable($tableName)}";
    }

    /**
     * Compile the query to Create Value Table
     *
     * @return string
     */
    public function compileCreateValueTable(string $tableName)
    {
        return "create table if not exists {$this->wrapTable($tableName)} like custom_values";
    }

    /**
     * Compile the query to determine the list of tables.
     *
     * @return string
     */
    public function compileCreateRelationValueTable(string $tableName)
    {
        return "create table if not exists {$this->wrapTable($tableName)} like custom_relation_values";
    }

    // @phpstan-ignore-next-line
    public function compileAlterIndexColumn($db_table_name, $db_column_name, $index_name, $json_column_name, CustomColumn $custom_column)
    {
        // ALTER TABLE
        $as_value = "json_unquote(json_extract({$this->wrap('value')},'$.\"{$json_column_name}\"'))";

        // ISS00064 (C, a trial for 7.4, off by default): the index column of a number, a date or a
        // time with its type, so that a sort and a range read the index in the order of the values
        // (as text, "10" comes before "9" and a range cannot use the index)
        $typed = static::typedIndexColumn($custom_column);
        if (!is_null($typed)) {
            [$type, $cast] = $typed;
            $as_value = static::useJsonValue()
                ? static::jsonValueExpression($json_column_name, $cast)
                : static::typedValueExpression($as_value, $cast);
            // stored, when asked (exment.typed_index_columns_stored): read from the row, not worked
            // out again each time (a summary over many rows); the table is rewritten to make it
            $kind = boolval(config('exment.typed_index_columns_stored', false)) ? 'stored' : 'virtual';
            return [
                "alter table {$db_table_name} add {$db_column_name} {$type} generated always as ({$as_value}) {$kind}",
                "alter table {$db_table_name} add index {$index_name}({$db_column_name})",
            ];
        }

        return [
            "alter table {$db_table_name} add {$db_column_name} nvarchar(768) generated always as ({$as_value}) virtual",
            "alter table {$db_table_name} add index {$index_name}({$db_column_name})",
        ];
    }

    /**
     * Whether typed index columns can be used on this database (ISS00064): MySQL 8.0.21 or later,
     * whose JSON_VALUE ... RETURNING reads the typed value. Not on MariaDB nor an older MySQL:
     * there the check of the form and the cast run for every row read, and A15 measured the
     * summaries of 1,000,000 rows slower than with the text index (MariaDB 10.11, by month
     * 13.4 s -> 34.0 s), so they keep the text index whatever the setting (decisions of 2026-12-05).
     */
    public static function typedIndexColumnsAvailable(): bool
    {
        return static::serverHasJsonValue();
    }

    /** @var string|null for the tests: the version the server says (e.g. "8.0.20") */
    public static ?string $serverVersionForTests = null;

    /**
     * MySQL 8.0.21 or later (JSON_VALUE with RETURNING); false for MariaDB and older MySQL.
     */
    protected static function serverHasJsonValue(): bool
    {
        if (static::onMariaDB()) {
            return false;
        }
        try {
            $version = static::$serverVersionForTests ?? strval(\DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION));
        } catch (\Throwable $e) {
            return false;
        }
        if (stripos($version, 'mariadb') !== false || preg_match('/^(\d+\.\d+\.\d+)/', $version, $m) !== 1) {
            return false;
        }
        return version_compare($m[1], '8.0.21', '>=');
    }

    /**
     * Whether new index columns are made typed: the setting (exment.typed_index_columns) and a
     * database that can use them (typedIndexColumnsAvailable).
     */
    public static function typedIndexColumnsOn(): bool
    {
        return boolval(config('exment.typed_index_columns', false)) && static::typedIndexColumnsAvailable();
    }

    /** @var bool|null for the tests: as if the database were MariaDB (true) or not (false) */
    public static ?bool $mariaDbForTests = null;

    /**
     * Whether the database is MariaDB (connected as "mariadb", or as "mysql" to a MariaDB server).
     */
    protected static function onMariaDB(): bool
    {
        if (static::$mariaDbForTests !== null) {
            return static::$mariaDbForTests;
        }
        $connection = \DB::connection();
        if ($connection->getDriverName() === 'mariadb') {
            return true;
        }
        try {
            return method_exists($connection, 'isMariaDB') && boolval($connection->isMariaDB());
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Whether the typed value is read with JSON_VALUE ... RETURNING (ISS00064): by default, when
     * the server has it (MySQL 8.0.21 or later; not MariaDB, whose JSON_VALUE has no RETURNING,
     * nor an older MySQL: the check of the form and the cast there). Off with the config
     * exment.typed_index_columns_json_value = false.
     */
    public static function useJsonValue(): bool
    {
        // on by default where the server has it (ISS00064: A15 measured the summaries 2x faster
        // than the check of the form); config exment.typed_index_columns_json_value = false turns it off
        return boolval(config('exment.typed_index_columns_json_value', true)) && static::serverHasJsonValue();
    }

    /**
     * The typed value of a JSON key with JSON_VALUE (MySQL 8.0.21+): a value that is missing, empty
     * or of the wrong form ("abc" in a number, "2026-02-30" in a date) is NULL, not an error of the
     * INSERT / UPDATE (ON ERROR); no check of the form is needed for each row.
     */
    public static function jsonValueExpression(string $json_column_name, string $cast): string
    {
        $path = '$."' . $json_column_name . '"';
        return "json_value(`value`, '{$path}' returning {$cast} null on empty null on error)";
    }

    /**
     * The value of a typed index column made from the text of the JSON (ISS00064): the cast only
     * when the text has the form of the type, else NULL. MySQL's strict mode makes a cast that
     * fails an error of the INSERT / UPDATE (the index of a virtual column is written then), so a
     * value of the wrong form ("abc" in a number, "2026-02-30" in a date, "25:61" in a time, a JSON
     * null) must not reach the cast: the record is saved, its index value is NULL. NULLIF is not
     * used: on MySQL 8.4 cast(nullif(text, '') as date) is NULL (and an error in an INSERT) even for
     * a right date.
     */
    public static function typedValueExpression(string $text, string $cast): string
    {
        $date = '[1-9][0-9]{3}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])';
        $time = '([01][0-9]|2[0-3]):[0-5][0-9](:[0-5][0-9])?';
        // the day is in its month (2026-02-30 has the form of a date, but is not one); read only
        // inside the CASE of the form (an AND may read both sides, and last_day() of "abc" fails)
        $inMonth = "cast(substr({$text}, 9, 2) as unsigned) <= day(last_day(concat(substr({$text}, 1, 7), '-01')))";
        if ($cast === 'signed') {
            return "case when {$text} regexp '^-?[0-9]{1,18}\$' then cast({$text} as signed) end";
        }
        if (preg_match('/^decimal\(38,(\d+)\)$/', $cast, $m) === 1) {
            $whole = 38 - intval($m[1]);
            return "case when {$text} regexp '^-?[0-9]{1,{$whole}}([.][0-9]+)?\$' then cast({$text} as {$cast}) end";
        }
        if ($cast === 'date') {
            return "case when {$text} regexp '^{$date}\$' then case when {$inMonth} then cast({$text} as date) end end";
        }
        if ($cast === 'datetime') {
            return "case when {$text} regexp '^{$date}[ T]{$time}\$' then case when {$inMonth} then cast(replace({$text}, 'T', ' ') as datetime) end end";
        }
        if ($cast === 'time') {
            return "case when {$text} regexp '^{$time}\$' then cast({$text} as time) end";
        }
        return "cast({$text} as {$cast})";
    }

    /**
     * The type of the index column of a custom column and its cast, when typed index columns are
     * used (config exment.typed_index_columns, ISS00064): [column type, cast], or null (as text).
     *
     * @return array{0: string, 1: string}|null
     */
    public static function typedIndexColumn(CustomColumn $custom_column): ?array
    {
        // MariaDB: the text index, as without the setting (typedIndexColumnsAvailable)
        if (!static::typedIndexColumnsOn()) {
            return null;
        }
        $item = $custom_column->column_item;
        if (!($item instanceof \Exceedone\Exment\ColumnItems\CustomItem)) {
            return null;
        }
        $type = $item->getTypedIndexCast();
        switch ($type) {
            case \Exceedone\Exment\Enums\DatabaseDataType::TYPE_INTEGER:
                return ['bigint', 'signed'];
            case \Exceedone\Exment\Enums\DatabaseDataType::TYPE_DECIMAL:
                $digit = max(0, min(10, intval(array_get($custom_column, 'options.decimal_digit', 10))));
                return ["decimal(38,{$digit})", "decimal(38,{$digit})"];
            case \Exceedone\Exment\Enums\DatabaseDataType::TYPE_DATE:
                return ['date', 'date'];
            case \Exceedone\Exment\Enums\DatabaseDataType::TYPE_DATETIME:
            case \Exceedone\Exment\Enums\DatabaseDataType::TYPE_TIME:
                // MariaDB refuses a cast to datetime or time in a generated column (error 1901):
                // those stay text there (a date, a number are typed on MariaDB too)
                if (static::onMariaDB()) {
                    return null;
                }
                return $type === \Exceedone\Exment\Enums\DatabaseDataType::TYPE_DATETIME ? ['datetime', 'datetime'] : ['time', 'time'];
        }
        return null;
    }

    // @phpstan-ignore-next-line
    public function compileGetIndex($tableName)
    {
        return $this->_compileGetIndex($tableName, false);
    }

    // @phpstan-ignore-next-line
    public function compileGetUnique($tableName)
    {
        return $this->_compileGetIndex($tableName, true);
    }

    // @phpstan-ignore-next-line
    protected function _compileGetIndex($tableName, $unique)
    {
        return "show index from {$this->wrapTable($tableName)} where non_unique = :non_unique and column_name = :column_name";
    }

    // @phpstan-ignore-next-line
    public function compileGetConstraint($tableName)
    {
        return null;
    }
}
