<?php

namespace Exceedone\Exment\Jobs;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValueModelScope;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Automation\RunContext;
use Exceedone\Exment\Services\Automation\Triggers;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The automations started by a record saved or a step of a workflow (ISS00165, ISS03086), run by
 * the queue worker after the save is committed: a slow webhook or notification does not hold the
 * save. One job for one trigger: the flows matched at the save, in the order of their ids, as one
 * chain (RunLimits: at most MAX_RUNS runs, MAX_DEPTH deep, a flow not run twice on the same
 * record). The saves made by the actions of these flows start the next flows within this job, in
 * the same chain (Triggers::queued()).
 *
 * Not used with QUEUE_CONNECTION=sync: the flows run within the save, as before.
 */
class AutomationRunJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** @var int not tried again: the actions of a flow may have been done in part */
    public $tries = 1;

    /** @var int MAX_RUNS runs, each with its webhooks (WebhookSender::TIMEOUT) */
    public $timeout = 600;

    /**
     * @param string $table the table of the record
     * @param int|string $recordId the record
     * @param string $event created, updated or workflow
     * @param array<int, int> $flowIds the flows matched at the save, in order
     */
    public function __construct(
        public string $table,
        public int|string $recordId,
        public string $event,
        public array $flowIds
    ) {
        // the record is committed before a worker reads it
        $this->afterCommit();
    }

    public function handle(): void
    {
        System::clearRequestSession();
        $table = CustomTable::getEloquent($this->table);
        if (!isset($table)) {
            return;
        }
        // the record as it is now, whoever may see it (the flow checks the scope of its maker
        // for what it does); deleted since: nothing to run on
        $record = $table->getValueModel()->query()
            ->withoutGlobalScope(CustomValueModelScope::class)
            ->whereKey($this->recordId)
            ->first();
        if (!isset($record)) {
            return;
        }
        $ids = array_map('intval', $this->flowIds);
        // the flows still turned on (and the feature still used)
        $flows = Triggers::flows()->filter(fn ($flow) => in_array(intval($flow->id), $ids, true))->values();
        $event = $this->event;
        Triggers::runFlows($flows, fn () => new RunContext($record, $event));
    }
}
