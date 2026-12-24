<?php

// From openspout 4.33.0, changed for Exment (NOTICE.txt)

declare(strict_types=1);

namespace Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell;

use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Style\Style;

final class ErrorCell extends Cell
{
    private readonly string $value;

    public function __construct(string $value, ?Style $style)
    {
        $this->value = $value;
        parent::__construct($style);
    }

    public function getValue(): ?string
    {
        return null;
    }

    public function getRawValue(): string
    {
        return $this->value;
    }
}
