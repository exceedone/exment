<?php

namespace Exceedone\Exment\Exceptions;

/**
 * A step of a conversion did not get the lock of its table, as a long process writes to it. Nothing was changed: the step can
 * be started again, and a queued one is queued again (StorageConversionJob).
 */
class StorageStepWaitedException extends StorageConversionException
{
}
