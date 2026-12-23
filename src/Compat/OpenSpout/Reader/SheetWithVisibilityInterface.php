<?php

// From openspout 4.33.0, changed for Exment (NOTICE.txt)

declare(strict_types=1);

namespace Exceedone\Exment\Compat\OpenSpout\Reader;

/**
 * @template T of RowIteratorInterface
 *
 * @extends SheetInterface<T>
 */
interface SheetWithVisibilityInterface extends SheetInterface
{
    /**
     * @return bool Whether the sheet is visible
     */
    public function isVisible(): bool;
}
