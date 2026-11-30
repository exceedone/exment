<?php

namespace Exceedone\Exment\Services\Document;

/**
 * A row the renderer reads (the record of the document, a line of a child table, a row a
 * select_table column points to), as the person who makes the PDF may see it.
 *
 * ExmentDocumentRecord reads a CustomValue with the permissions of the login user; a test
 * gives its own.
 */
interface DocumentRecord
{
    /**
     * The value of a column, or of a column of the row a select_table column points to.
     *
     * @param array<int, string> $path one column, or a select_table column and a column of its table
     * @return array{text: string, raw: mixed}|null text: as it is shown; raw: the value (a number,
     *   a date...) for the formats. Null: no such column, or one the person may not see
     */
    public function field(array $path): ?array;

    /**
     * The rows of a child table (one to many) the person may see, in the order of their id.
     *
     * @param int $limit read at most this many (the renderer asks one more to know there are too many)
     * @return array<int, DocumentRecord>
     */
    public function children(string $childTable, int $limit): array;
}
