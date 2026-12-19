<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Exceptions\StorageConversionException;

/**
 * A batch of the cleanup or rehydrate run (ShadowCopyRunner) that would have changed the public value of a row: the
 * batch is rolled back. Row ids only, never a value.
 */
final class ShadowCopyBatchMismatch extends StorageConversionException
{
    /** @var array<int, int> */
    private $rowIds;

    /**
     * @param array<int, int> $rowIds
     */
    public function __construct(array $rowIds)
    {
        $this->rowIds = $rowIds;
        parent::__construct('the batch changed the public value of rows ' . implode(',', $rowIds) . '; rolled back', ['rows' => $rowIds]);
    }

    /** @return array<int, int> */
    public function rowIds(): array
    {
        return $this->rowIds;
    }
}
