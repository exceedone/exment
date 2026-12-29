<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\Report\ReportTasks;
use Illuminate\Console\Command;

class ReportTasksCommand extends Command
{
    use CommandTrait;

    protected $signature = 'exment:report-tasks';
    protected $description = 'Run due report exports and remove expired files.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        return ReportTasks::run() ? 0 : 1;
    }
}
