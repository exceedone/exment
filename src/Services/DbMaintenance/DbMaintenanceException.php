<?php

namespace Exceedone\Exment\Services\DbMaintenance;

/**
 * Why an upkeep of the database did not run: the text is tuning.db.errors.<reason>.
 */
class DbMaintenanceException extends \RuntimeException
{
    /** @var string */
    public $reason;

    /** @var array<string, mixed> */
    public $values;

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(string $reason, array $values = [])
    {
        $this->reason = $reason;
        $this->values = $values;
        parent::__construct($reason . ' ' . json_encode($values));
    }

    public function text(): string
    {
        return strval(exmtrans('tuning.db.errors.' . $this->reason, $this->values));
    }
}
