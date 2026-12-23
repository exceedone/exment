<?php

namespace Exceedone\Exment\Exceptions;

/**
 * A write was made for another state of its table than the table has now. Nothing was written: the query builder makes it once
 * more for the state of now (Database\Query\WritesValuePaths), and the caller sees this only when that is refused too.
 */
class StorageJustConvertedException extends StorageConversionException
{
}
