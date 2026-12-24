<?php

// From openspout 4.33.0, changed for Exment (NOTICE.txt)

declare(strict_types=1);

namespace Exceedone\Exment\Compat\OpenSpout\Writer\Common\Manager;

use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Style\Style;

/**
 * Allow to know if this style must replace actual row style.
 *
 * @internal
 */
final readonly class RegisteredStyle
{
    private Style $style;

    private bool $isMatchingRowStyle;

    public function __construct(Style $style, bool $isMatchingRowStyle)
    {
        $this->style = $style;
        $this->isMatchingRowStyle = $isMatchingRowStyle;
    }

    public function getStyle(): Style
    {
        return $this->style;
    }

    public function isMatchingRowStyle(): bool
    {
        return $this->isMatchingRowStyle;
    }
}
