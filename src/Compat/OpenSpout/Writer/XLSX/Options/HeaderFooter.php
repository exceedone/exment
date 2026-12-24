<?php

// From openspout 4.33.0, changed for Exment (NOTICE.txt)

declare(strict_types=1);

namespace Exceedone\Exment\Compat\OpenSpout\Writer\XLSX\Options;

final readonly class HeaderFooter
{
    public function __construct(
        public ?string $oddHeader = null,
        public ?string $oddFooter = null,
        public ?string $evenHeader = null,
        public ?string $evenFooter = null,
        public bool $differentOddEven = false,
    ) {}
}
