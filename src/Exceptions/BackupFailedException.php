<?php

namespace Exceedone\Exment\Exceptions;

/**
 * A backup that did not complete (the database dump failed, or a file was not made).
 * The message is shown to the administrator: it has no password.
 */
class BackupFailedException extends \Exception
{
    /** The code of a backup file that could not be saved in the folder of the backups. */
    public const NOT_STORED = 1;
}
