<?php

namespace Exceedone\Exment\Exceptions;

/**
 * A template import refused before it made anything (a column type Exment does not know): the screen shows the reason
 * alone, not the words of a table that was created and is not ready.
 */
class TemplateRefusedException extends StorageConversionException
{
}
