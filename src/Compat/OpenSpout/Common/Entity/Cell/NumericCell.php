<?php

// From openspout 4.33.0, changed for Exment (NOTICE.txt)

declare(strict_types=1);

namespace Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell;

use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Style\Style;

final class NumericCell extends Cell
{
    private readonly float|int $value;

    public function __construct(float|int $value, ?Style $style)
    {
        $this->value = $value;
        parent::__construct($style);
    }

    public function getValue(): float|int
    {
        return $this->value;
    }
}
