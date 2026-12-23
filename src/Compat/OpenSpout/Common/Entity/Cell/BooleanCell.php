<?php

// From openspout 4.33.0, changed for Exment (NOTICE.txt)

declare(strict_types=1);

namespace Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell;

use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Style\Style;

final class BooleanCell extends Cell
{
    private readonly bool $value;

    public function __construct(bool $value, ?Style $style)
    {
        $this->value = $value;
        parent::__construct($style);
    }

    public function getValue(): bool
    {
        return $this->value;
    }
}
