<?php

namespace Exceedone\Exment\Exceptions;

/**
 * The database is older than this version of Exment needs (DatabaseRequirement::tooOld()): the
 * update is not run, and nothing is changed (no maintenance, no backup). The message says which
 * version is needed and which one is used.
 */
class DatabaseTooOldException extends \Exception
{
}
