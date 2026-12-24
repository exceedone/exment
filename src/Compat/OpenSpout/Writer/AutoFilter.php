<?php

// From openspout 4.33.0, changed for Exment (NOTICE.txt)

declare(strict_types=1);

namespace Exceedone\Exment\Compat\OpenSpout\Writer;

final readonly class AutoFilter
{
    /**
     * @param 0|positive-int $fromColumnIndex
     * @param positive-int   $fromRow
     * @param 0|positive-int $toColumnIndex
     * @param positive-int   $toRow
     */
    public function __construct(
        public int $fromColumnIndex,
        public int $fromRow,
        public int $toColumnIndex,
        public int $toRow
    ) {}
}
