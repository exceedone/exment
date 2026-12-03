<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\AccountInactivity;
use Illuminate\Console\Command;

/**
 * The accounts not used (ISS00151): tell those not signed in for the days of the setting, stop those
 * told and still not signed in. Every night; nothing while the feature is off.
 */
class AccountInactivityCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:account-inactivity';

    /**
     * @var string
     */
    protected $description = 'Tell the users who have not signed in for a long time, and stop the accounts told and still not used.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        $result = AccountInactivity::run();
        $this->info("warned: {$result['warned']}, suspended: {$result['suspended']}, back: {$result['back']}, left: {$result['left']}");
        return 0;
    }
}
