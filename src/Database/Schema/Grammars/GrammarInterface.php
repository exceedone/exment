<?php

namespace Exceedone\Exment\Database\Schema\Grammars;

use Exceedone\Exment\Model\CustomColumn;

interface GrammarInterface
{
    /**
     * Compile the query to get version
     *
     * @return string
     */
    public function compileGetVersion();

    /**
     * Compile the query to show tables
     *
     * @return string
     */
    public function compileGetTableListing();

    /**
     * Compile the query to get column difinitions
     *
     * @return string
     */
    // @phpstan-ignore-next-line
    public function compileColumnDefinitions($tableName);

    /**
     * Compile the query to Create Value Table
     *
     * @return string
     */
    public function compileCreateValueTable(string $tableName);

    /**
     * Compile the query to determine the list of tables.
     *
     * @return string
     */
    public function compileCreateRelationValueTable(string $tableName);

    // @phpstan-ignore-next-line
    public function compileAlterIndexColumn($db_table_name, $db_column_name, $index_name, $json_column_name, CustomColumn $custom_column);

    /**
     * The statements that add the numeric index column of a number column (column_<suuid>_n) and its
     * index (column_<suuid>_n, deleted_at, id); empty where it is not made.
     *
     * @param string $db_table_name the table, with the prefix of the connection
     * @param string $kind 'integer' or 'decimal' (NumericIndexColumn::KIND_*)
     * @return array<int, string>
     */
    public function compileAlterNumericIndexColumn(string $db_table_name, string $db_column_name, string $index_name, string $json_column_name, string $kind): array;

    // @phpstan-ignore-next-line
    public function compileGetIndex($tableName);

    // @phpstan-ignore-next-line
    public function compileGetUnique($tableName);
}
