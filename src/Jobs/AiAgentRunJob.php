<?php

namespace Exceedone\Exment\Jobs;

use Exceedone\Exment\Services\AiAgent\AiAgentRunner;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A run of an AI agent (ISS03067): AiAgentRunner::run() in the queue.
 *
 * Tried once: a second try would ask (and pay) the AI again; a person asks again from the screen.
 * The timeout covers the calls of the run with the retries of the package.
 */
class AiAgentRunJob implements ShouldQueue
{
    use JobTrait;

    public function __construct(public int $runId)
    {
        $this->tries = 1;
        $this->timeout = AiAgentRunner::jobTimeout();
    }

    /**
     * Start it: on the queue, or after the answer of the request without a worker (sync).
     */
    public static function start(int $runId): void
    {
        if (config('queue.default') === 'sync') {
            static::dispatchAfterResponse($runId);
            return;
        }
        static::dispatch($runId)->afterCommit();
    }

    public function handle(): void
    {
        $this->resetRequestSessionOnWorker();
        if (config('queue.default') === 'sync') {
            @set_time_limit(0);
        }
        AiAgentRunner::run($this->runId);
    }

    /**
     * The job failed (a time out of the worker, an error the runner did not catch): the run is
     * given back to a person.
     */
    public function failed(?\Throwable $e): void
    {
        AiAgentRunner::giveBack($this->runId, 'job_failed', isset($e) ? get_class($e) : null);
    }
}
