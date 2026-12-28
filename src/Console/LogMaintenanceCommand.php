<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Model\AutomationRun;
use Exceedone\Exment\Model\MailFailedContent;
use Exceedone\Exment\Services\LogManagement\LogCatalog;
use Exceedone\Exment\Services\MailQueue\FailedMails;
use Illuminate\Console\Command;

/**
 * Delete the logs older than they are kept (ISS02839): each kind of Services\LogManagement\
 * LogCatalog that this job deletes (the operation log is deleted by exment:schedule, as the
 * system setting says). Scheduled every day; on the page "Scheduled jobs" too.
 */
class LogMaintenanceCommand extends Command
{
    use CommandTrait;

    protected $signature = 'exment:log-maintenance';

    protected $description = 'Delete the logs older than the log management keeps them';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        // the reads and the writes of the data: counted before their rows are deleted (ISS02905)
        try {
            $days = \Exceedone\Exment\Services\LogManagement\DataAccessLogs::summarize();
            if ($days > 0) {
                $this->info("data_access: {$days} days counted");
            }
        } catch (\Throwable $e) {
            \Log::warning('Exment log maintenance: data_access: ' . get_class($e));
        }
        foreach (LogCatalog::prune() as $key => $count) {
            $this->info("{$key}: {$count} deleted");
        }
        // the failed mails kept (encrypted) to be sent again: removed past their days, also when
        // the page "Failed mails and queue" is no longer used (a cleanup, not a use of the page)
        try {
            if (hasTable(MailFailedContent::TABLE)) {
                $count = FailedMails::prune();
                if ($count > 0) {
                    $this->info("mail_failed_contents: {$count} removed");
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('Exment log maintenance: mail_failed_contents: ' . get_class($e));
        }
        // the runs of the automations (ISS00165) past their days, also when the feature is no longer used
        try {
            if (hasTable('automation_runs')) {
                $count = AutomationRun::purge();
                if ($count > 0) {
                    $this->info("automation_runs: {$count} deleted");
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('Exment log maintenance: automation_runs: ' . get_class($e));
        }
        return 0;
    }
}
