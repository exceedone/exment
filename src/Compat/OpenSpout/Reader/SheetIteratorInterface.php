<?php

// From openspout 4.33.0, changed for Exment (NOTICE.txt)

declare(strict_types=1);

namespace Exceedone\Exment\Compat\OpenSpout\Reader;

use Iterator;

/**
 * @template T of SheetInterface
 *
 * @extends Iterator<T>
 */
interface SheetIteratorInterface extends Iterator
{
    /**
     * @return T of SheetInterface
     */
    public function current(): SheetInterface;
}
