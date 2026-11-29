<?php

namespace Exceedone\Exment\Jobs;

use Exceedone\Exment\Services\Chatwork\Chatwork;
use Exceedone\Exment\Services\Chatwork\ChatworkClient;
use Exceedone\Exment\Services\Chatwork\ChatworkException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A message to a Chatwork room (Chatwork).
 *
 * Tried 3 times, as a webhook is (JsonWebhookJob): by the queue worker a minute and five minutes
 * apart, or at once a second or two apart when there is no worker. Too many requests (429): after
 * the time Chatwork tells (x-ratelimit-reset) by the worker; without a worker, at most
 * exment.chatwork.sync_max_wait seconds. Not sent at last: a bell to the user who made the
 * notification (Chatwork::failed()).
 */
class ChatworkSendJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** @var int */
    public $tries = 3;

    /** @var array<int, int> */
    public $backoff = [60, 300];

    /** @var int */
    public $timeout = 60;

    /**
     * @param string|null $token the token of the notification, encrypted; null: the one of the site
     */
    public function __construct(public string $roomId, public string $body, public ?string $token, public ?int $notifyId)
    {
        if (strval(config('queue.default')) !== 'sync') {
            $this->afterCommit();
        }
    }

    public function handle(): void
    {
        // a worker: it tries again itself (backoff, or the wait Chatwork asked for), and failed()
        // tells at last
        if (isset($this->job) && $this->job->getConnectionName() !== 'sync') {
            $error = $this->attempt();
            if ($error === null) {
                return;
            }
            if (!$error->retry || $this->attempts() >= $this->tries) {
                $this->fail($error);
                return;
            }
            if (isset($error->waitSeconds)) {
                $this->release(max(10, $error->waitSeconds));
                return;
            }
            throw $error;
        }

        // no worker: here, a little later each time
        $waits = array_values((array)config('exment.notify_webhook_retry_seconds', [1, 2]));
        $maxWait = max(0, intval(config('exment.chatwork.sync_max_wait', 15)));
        $message = '';
        for ($i = 0; $i < $this->tries; $i++) {
            $error = $this->attempt();
            if ($error === null) {
                return;
            }
            $message = $error->getMessage();
            if (!$error->retry || $i === $this->tries - 1) {
                break;
            }
            $wait = intval($waits[$i] ?? end($waits));
            if (isset($error->waitSeconds)) {
                $wait = max($wait, min($maxWait, $error->waitSeconds));
            }
            if ($wait > 0) {
                sleep($wait);
            }
        }
        Chatwork::failed($this->notifyId, $this->roomId, $message);
    }

    /**
     * The last try by the worker failed.
     */
    public function failed(?\Throwable $ex): void
    {
        Chatwork::failed($this->notifyId, $this->roomId, isset($ex) ? $ex->getMessage() : '');
    }

    /**
     * Send once. Null: sent.
     */
    protected function attempt(): ?ChatworkException
    {
        $token = Chatwork::tokenOf($this->token);
        if ($token === null) {
            return new ChatworkException('There is no API token of Chatwork, or it cannot be read.', false);
        }
        try {
            (new ChatworkClient($token))->send($this->roomId, $this->body);
            return null;
        } catch (ChatworkException $e) {
            return $e;
        }
    }
}
