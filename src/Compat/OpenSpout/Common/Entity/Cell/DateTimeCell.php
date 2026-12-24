<?php

// From openspout 4.33.0, changed for Exment (NOTICE.txt)

declare(strict_types=1);

namespace Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell;

use DateTimeInterface;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Style\Style;

final class DateTimeCell extends Cell
{
    private readonly DateTimeInterface $value;

    public function __construct(DateTimeInterface $value, ?Style $style)
    {
        $this->value = $value;
        parent::__construct($style);
    }

    public function getValue(): DateTimeInterface
    {
        return $this->value;
    }
}
