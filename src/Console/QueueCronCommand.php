<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\QueueByCron;
use Illuminate\Console\Command;

/**
 * Run the jobs waiting in the queue for at most a minute, without a resident worker (ISS02836):
 * run every minute by the scheduler while the system setting "run the queue from cron" is on.
 *
 *   php artisan exment:queue-cron
 */
class QueueCronCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:queue-cron';

    /**
     * @var string
     */
    protected $description = 'Run the jobs waiting in the queue for at most a minute (the queue run from cron, without a resident worker).';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        if (!QueueByCron::active()) {
            $this->line('The queue is not run from cron (the setting is off, or the queue is "sync").');
            return 0;
        }
        return intval($this->call('queue:work', QueueByCron::workOptions()));
    }
}
