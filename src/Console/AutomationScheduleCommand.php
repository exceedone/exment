<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\Automation\Triggers;
use Illuminate\Console\Command;

/**
 * Run the automations of trigger "schedule" whose time came (ISS00165). Run every five minutes by
 * the schedule while the feature is used; each flow runs once for each time of its cron.
 *
 *   php artisan exment:automation-schedule
 */
class AutomationScheduleCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:automation-schedule';

    /**
     * @var string
     */
    protected $description = 'Run the automations whose scheduled time came.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        if (!Triggers::used()) {
            $this->line('The automations are not used.');
            return 0;
        }
        $results = Triggers::scheduleDue();
        $this->line('Automations run: ' . count($results));
        return 0;
    }
}
