<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\LogManagement\LogAlerts;
use Illuminate\Console\Command;

/**
 * The alerts of the logs (ISS00150): read the logs of the hour before and tell the system
 * administrators. Every hour; nothing while the feature is off.
 */
class LogAlertsCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:log-alerts';

    /**
     * @var string
     */
    protected $description = 'Read the logs of the hour before and tell the system administrators of what looks wrong.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        $this->info('alerts: ' . count(LogAlerts::run()));
        return 0;
    }
}
