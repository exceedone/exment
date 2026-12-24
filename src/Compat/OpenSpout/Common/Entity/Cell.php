<?php

// From openspout 4.33.0, changed for Exment (NOTICE.txt)

declare(strict_types=1);

namespace Exceedone\Exment\Compat\OpenSpout\Common\Entity;

use DateInterval;
use DateTimeInterface;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell\BooleanCell;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell\DateIntervalCell;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell\DateTimeCell;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell\EmptyCell;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell\FormulaCell;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell\NumericCell;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell\StringCell;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Comment\Comment;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Style\Style;

abstract class Cell
{
    public ?Comment $comment = null;

    private Style $style;

    public function __construct(?Style $style)
    {
        $this->setStyle($style);
    }

    abstract public function getValue(): bool|DateInterval|DateTimeInterface|float|int|string|null;

    final public function setStyle(?Style $style): void
    {
        $this->style = $style ?? new Style();
    }

    final public function getStyle(): Style
    {
        return $this->style;
    }

    final public static function fromValue(bool|DateInterval|DateTimeInterface|float|int|string|null $value, ?Style $style = null): self
    {
        if (\is_bool($value)) {
            return new BooleanCell($value, $style);
        }
        if (null === $value || '' === $value) {
            return new EmptyCell($value, $style);
        }
        if (\is_int($value) || \is_float($value)) {
            return new NumericCell($value, $style);
        }
        if ($value instanceof DateTimeInterface) {
            return new DateTimeCell($value, $style);
        }
        if ($value instanceof DateInterval) {
            return new DateIntervalCell($value, $style);
        }
        if (isset($value[0]) && '=' === $value[0]) {
            return new FormulaCell($value, $style, null);
        }

        return new StringCell($value, $style);
    }
}
