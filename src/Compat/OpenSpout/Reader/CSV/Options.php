<?php

// From openspout 4.33.0, changed for Exment (NOTICE.txt)

declare(strict_types=1);

namespace Exceedone\Exment\Compat\OpenSpout\Reader\CSV;

use Exceedone\Exment\Compat\OpenSpout\Common\Helper\EncodingHelper;

final class Options
{
    public bool $SHOULD_PRESERVE_EMPTY_ROWS = false;
    public string $FIELD_DELIMITER = ',';
    public string $FIELD_ENCLOSURE = '"';
    public string $ENCODING = EncodingHelper::ENCODING_UTF8;
}
