<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\AccessReviews;
use Illuminate\Console\Command;

/**
 * The periodic review of the permissions (ISS00151): start a review when its time has come, and
 * remind the reviewers before the due date. Every night; nothing while the feature is off.
 */
class AccessReviewCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:access-review';

    /**
     * @var string
     */
    protected $description = 'Start the periodic review of the permissions when its time has come, and remind the reviewers before the due date.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        $result = AccessReviews::runSchedule();
        $this->info("started: {$result['started']}, reminded: {$result['reminded']}");
        return 0;
    }
}
