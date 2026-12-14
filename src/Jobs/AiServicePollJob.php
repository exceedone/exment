<?php

namespace Exceedone\Exment\Jobs;

use Carbon\Carbon;
use Exceedone\Exment\Model\AiServiceRequest;
use Exceedone\Exment\Services\AiService\AiService;
use Exceedone\Exment\Services\AiService\AiServiceRequests;
use Exceedone\Exment\Services\QueueWorker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Poll a request to the AI of exments.com (ISS03119) when its time comes, and again later while it
 * is still waiting (AiServiceRequests::interval()). Only on a site with a queue: without one, the
 * schedule polls every minute (exment:ai-service-poll).
 */
class AiServicePollJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** @var int */
    public $tries = 1;

    /** @var int */
    public $timeout = 60;

    public function __construct(public int $requestRowId)
    {
    }

    public function handle(): void
    {
        if (!AiService::enabled() || !AiServiceRequest::tableExists()) {
            return;
        }
        /** @var AiServiceRequest|null $row */
        $row = AiServiceRequest::query()->find($this->requestRowId);
        if (is_null($row) || !$row->isOpen()) {
            return;
        }
        $now = Carbon::now();
        $due = is_null($row->next_poll_at) || $row->next_poll_at->lessThanOrEqualTo($now)
            || (isset($row->expires_at) && $row->expires_at->lessThanOrEqualTo($now));
        if ($due) {
            $row = AiServiceRequests::poll($row);
        }
        if ($row->isOpen() && QueueWorker::used()) {
            $next = isset($row->next_poll_at) ? max(1, $row->next_poll_at->getTimestamp() - Carbon::now()->getTimestamp()) : AiServiceRequests::FIRST_POLL_SECONDS;
            static::dispatch($row->id)->delay($next);
        }
    }
}
