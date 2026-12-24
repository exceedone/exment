<?php

// From openspout 4.33.0, changed for Exment (NOTICE.txt)

declare(strict_types=1);

namespace Exceedone\Exment\Compat\OpenSpout\Reader;

use Iterator;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Row;

/**
 * @extends Iterator<Row>
 */
interface RowIteratorInterface extends Iterator
{
    public function current(): ?Row;
}
