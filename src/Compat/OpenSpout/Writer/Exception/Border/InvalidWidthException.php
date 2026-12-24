<?php

// From openspout 4.33.0, changed for Exment (NOTICE.txt)

declare(strict_types=1);

namespace Exceedone\Exment\Compat\OpenSpout\Writer\Exception\Border;

use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Style\BorderPart;
use Exceedone\Exment\Compat\OpenSpout\Writer\Exception\WriterException;

final class InvalidWidthException extends WriterException
{
    public function __construct(string $name)
    {
        $msg = '%s is not a valid width identifier for a border. Valid identifiers are: %s.';

        parent::__construct(\sprintf($msg, $name, implode(',', BorderPart::allowedWidths)));
    }
}
