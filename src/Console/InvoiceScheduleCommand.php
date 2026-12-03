<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\Sales\InvoiceSchedules;
use Illuminate\Console\Command;

/**
 * The invoices made every month (ISS02990, S6): make the draft invoices of the schedules of the
 * sales pack whose day has come. Runs every day.
 */
class InvoiceScheduleCommand extends Command
{
    use CommandTrait;

    public function __construct()
    {
        parent::__construct();
        // as the other commands of Exment: the morph map and the rest (the child rows of the
        // documents are read through it)
        $this->initExmentCommand();
    }

    /**
     * @var string
     */
    protected $signature = 'exment:invoice-schedule';

    /**
     * @var string
     */
    protected $description = 'Make the draft invoices of the invoice schedules of the sales pack whose day has come.';

    public function handle(): int
    {
        $result = InvoiceSchedules::run();
        $this->info("made: {$result['made']}, failed: {$result['failed']}");
        return $result['failed'] > 0 ? 1 : 0;
    }
}
