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

        return [
            "alter table {$db_table_name} add {$db_column_name} nvarchar(768) generated always as ({$as_value}) virtual",
            "alter table {$db_table_name} add index {$index_name}({$db_column_name})",
        ];
    }

    /**
     * The numeric index column of a number column: VIRTUAL, the value of the JSON as a number when it
     * is text in the form of a number, else NULL (so no value stops an INSERT or an UPDATE in strict
     * mode: a CAST that warns would). The regular expressions use no backslash (the same text in PHP,
     * MySQL and MariaDB).
     *  integer: DECIMAL(30,0), up to 20 digits, the part before the decimal point (as CAST(... AS signed)
     *           read it, without its overflow past 19 digits)
     *  decimal: DECIMAL(30,8), up to 20 digits before the point, and the form PHP writes small
     *           numbers in (1.0E-5)
     * The index is (column, deleted_at, id): "deleted_at is null" and the order "column, id" are read
     * from the index alone. Made in place, with writes allowed (ALGORITHM=INPLACE, LOCK=NONE).
     *
     * @return array<int, string>
     */
    public function compileAlterNumericIndexColumn(string $db_table_name, string $db_column_name, string $index_name, string $json_column_name, string $kind): array
    {
        $text = "json_unquote(json_extract({$this->wrap('value')},'$.\"{$json_column_name}\"'))";
        if ($kind === \Exceedone\Exment\Services\Search\NumericIndexColumn::KIND_INTEGER) {
            $type = 'decimal(30,0)';
            $pattern = '^[-+]?[0-9]{1,20}([.][0-9]{0,30})?$';
            $number = "cast(substring_index({$text}, '.', 1) as decimal(30,0))";
        } else {
            $type = 'decimal(30,8)';
            $pattern = '^[-+]?([0-9]{1,20}([.][0-9]{0,30})?|[0-9]([.][0-9]{1,30})?[eE]-[0-9]{1,3})$';
            $number = "cast({$text} as decimal(30,8))";
        }
        $table = $this->wrap($db_table_name);
        $column = $this->wrap($db_column_name);

        return [
            "alter table {$table} add {$column} {$type} generated always as (case when {$text} regexp '{$pattern}' then {$number} end) virtual",
            "alter table {$table} add index {$this->wrap($index_name)}({$column}, {$this->wrap('deleted_at')}, {$this->wrap('id')})"
                . \Exceedone\Exment\Services\Search\NumericIndexColumn::ONLINE_CLAUSE,
        ];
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
