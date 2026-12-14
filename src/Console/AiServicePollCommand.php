<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\AiService\AiService;
use Exceedone\Exment\Services\AiService\AiServiceRequests;
use Illuminate\Console\Command;

/**
 * Poll the requests to the AI of exments.com whose time came, and fail those that waited more than
 * 10 minutes (ISS03119). Run every minute by the schedule while a request waits.
 *
 *   php artisan exment:ai-service-poll
 */
class AiServicePollCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:ai-service-poll';

    /**
     * @var string
     */
    protected $description = 'Poll the requests to the AI of exments.com waiting for their result.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        if (!AiService::enabled()) {
            $this->line('The AI of exments.com is not used.');
            return 0;
        }
        $count = AiServiceRequests::pollDue();
        $this->line('Requests polled: ' . $count);
        return 0;
    }
}
