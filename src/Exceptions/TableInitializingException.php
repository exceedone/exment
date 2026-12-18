<?php

namespace Exceedone\Exment\Exceptions;

/**
 * A table created as physical is still being prepared (storage state "initializing", 02 §16): its data
 * cannot be read or written for a few seconds. Not a server error: the screens and the API tell the user
 * to open it again (Exment::tableInitializing()), and the log keeps it as information.
 *
 * The message is the sentence for the user, in the language of the request; tableName() is for the log.
 */
class TableInitializingException extends StorageConversionException
{
    /** Seconds a client is asked to wait before it tries again (Retry-After). */
    public const RETRY_AFTER = 5;

    /** @var string */
    private $tableName;

    public function __construct(string $tableName)
    {
        $this->tableName = $tableName;
        // no details: the message is shown as it is (a box of a list that cannot catch it, a toastr)
        parent::__construct(strval(exmtrans('error.table_initializing')), []);
    }

    public function tableName(): string
    {
        return $this->tableName;
    }

    /** The line of the log: the table, without the sentence for the user. */
    public function logMessage(): string
    {
        return '[Exment] data access refused: table ' . $this->tableName . ' is being initialized as physical';
    }
}
