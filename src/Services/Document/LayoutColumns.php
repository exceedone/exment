<?php

namespace Exceedone\Exment\Services\Document;

/**
 * What a document layout may name: the tables, their columns, the columns that select a row of
 * another table, and the child tables. DocumentLayoutSchema asks it, so a layout that names a
 * column the site does not have is refused when it is saved (not when the PDF is made).
 *
 * ExmentLayoutColumns answers from the custom tables of the site; a test gives its own.
 */
interface LayoutColumns
{
    public function tableExists(string $table): bool;

    /**
     * Whether the table has the column (a custom column, or a system column such as id or created_at).
     */
    public function columnExists(string $table, string $column): bool;

    /**
     * The table a column selects a row of (a column "select_table", user or organization), or
     * null when the column does not select a row.
     */
    public function selectTargetTable(string $table, string $column): ?string;

    /**
     * Whether $child is a child table (one to many) of $parent.
     */
    public function isChildTable(string $parent, string $child): bool;
}
