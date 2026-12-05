<?php

namespace Exceedone\Exment\Services\Document;

use Exceedone\Exment\Model\CustomValue;

/**
 * The context of a document of a record not saved yet (UnsavedDocument): the same issuer, images,
 * seal and date as for a saved one; the record and its lines are the ones the screen gave.
 */
class UnsavedDocumentContext extends ExmentDocumentContext
{
    /**
     * @param mixed $user
     * @param array<string, array<int, CustomValue>> $children
     */
    public function __construct(CustomValue $value, $user, protected array $children, ?\DateTimeInterface $now = null)
    {
        parent::__construct($value, $user, $now);
    }

    public function record(): DocumentRecord
    {
        return new UnsavedDocumentRecord($this->value, $this->children);
    }
}
