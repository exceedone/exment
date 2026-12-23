<?php

namespace Exceedone\Exment\Exceptions;

/**
 * A write was made for another state of a table than the table has now. Nothing was written: the query builder makes it once
 * more for the state of now (Database\Query\WritesValuePaths), and the caller sees this only when that is refused too.
 */
class StorageJustConvertedException extends StorageConversionException
{
    /** @var string|null */
    private $dbTableName;

    /**
     * @param array<string, mixed> $details
     */
    public function __construct(string $message, array $details = [], ?string $dbTableName = null)
    {
        parent::__construct($message, $details);
        $this->dbTableName = $dbTableName;
    }

    /** The table in the database. */
    public function dbTableName(): ?string
    {
        return $this->dbTableName;
    }
}
