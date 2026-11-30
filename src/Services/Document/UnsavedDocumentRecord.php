<?php

namespace Exceedone\Exment\Services\Document;

use Exceedone\Exment\Model\CustomValue;

/**
 * A record not saved yet, as the renderer reads it (the preview while a document is written):
 * the values of the record and the lines of its child tables, given by the screen. The columns
 * are read as for a saved record (the select_table rows and the users through their permission,
 * the encrypted columns masked). A child table not given: the lines saved, when the record is.
 */
class UnsavedDocumentRecord extends ExmentDocumentRecord
{
    /**
     * @param array<string, array<int, CustomValue>> $children the lines of each child table, not saved
     */
    public function __construct(CustomValue $value, protected array $children)
    {
        parent::__construct($value);
    }

    public function children(string $childTable, int $limit): array
    {
        if (array_key_exists($childTable, $this->children)) {
            return array_map(fn (CustomValue $row) => new ExmentDocumentRecord($row), array_slice($this->children[$childTable], 0, $limit));
        }
        return $this->value->exists ? parent::children($childTable, $limit) : [];
    }
}
