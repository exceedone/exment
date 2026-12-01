<?php

namespace Exceedone\Exment\Exceptions;

/**
 * A backup that did not finish: mysqldump failed, wrote nothing, or stopped before the end. No zip
 * is kept; the message says why, and the log of the run (BackupLog) has the details.
 */
class BackupFailedException extends \RuntimeException
{
}
