<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\Guest\GuestDaily;
use Illuminate\Console\Command;

/**
 * The daily care of the guests (ISS02980): tell who invited a guest a week before the guest ends,
 * and end the guests who have not signed in for the idle days of the rules. Runs every day.
 */
class GuestDailyCommand extends Command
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
    protected $signature = 'exment:guest-daily';

    /**
     * @var string
     */
    protected $description = 'Tell who invited a guest before the guest ends, and end the guests who have not signed in for a long time.';

    public function handle(): int
    {
        $result = GuestDaily::run();
        $this->info("warned: {$result['warned']}, ended: {$result['stopped']}");
        return 0;
    }
}
