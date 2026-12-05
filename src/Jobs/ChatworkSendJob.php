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
 * By the queue worker: tried 3 times, as a webhook is (JsonWebhookJob), a minute and five minutes
 * apart, 15 seconds for a request, and too many requests (429) wait the time Chatwork tells
 * (x-ratelimit-reset).
 * Without a worker the page waits for it, so it is short (about 15 seconds at most): 2 tries a
 * second apart, 5 seconds for a request (exment.chatwork.sync_timeout), and a 429 is waited for
 * only when it ends within exment.chatwork.sync_max_wait seconds (3), else it is not tried again.
 * Not sent at last: a bell to the user who made the notification (Chatwork::failed()).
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

    /** Without a worker: the tries, the seconds for a request and for the connection, the longest wait for a limit. */
    public const SYNC_TRIES = 2;
    public const SYNC_TIMEOUT = 5;
    public const SYNC_CONNECT_TIMEOUT = 3;
    public const SYNC_MAX_WAIT = 3;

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

        // no worker: the web request (or the command) waits for it, so it must not wait long.
        // A short timeout, one more try at most, and a wait for Chatwork's limit only when it
        // ends within exment.chatwork.sync_max_wait seconds; else the bell at once.
        $waits = array_values((array)config('exment.notify_webhook_retry_seconds', [1, 2]));
        // a setting cannot make the page wait long either: 10 seconds at most for each
        $maxWait = max(0, min(10, intval(config('exment.chatwork.sync_max_wait', static::SYNC_MAX_WAIT))));
        $timeout = max(1, min(10, intval(config('exment.chatwork.sync_timeout', static::SYNC_TIMEOUT))));
        $tries = min($this->tries, static::SYNC_TRIES);
        $message = '';
        for ($i = 0; $i < $tries; $i++) {
            $error = $this->attempt($timeout);
            if ($error === null) {
                return;
            }
            $message = $error->getMessage();
            if (!$error->retry || $i === $tries - 1) {
                break;
            }
            $wait = intval($waits[$i] ?? end($waits));
            if (isset($error->waitSeconds)) {
                if ($error->waitSeconds > $maxWait) {
                    // the limit lasts longer than a page may wait
                    break;
                }
                $wait = max($wait, $error->waitSeconds);
            }
            $wait = min($wait, max($maxWait, 1));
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
    protected function attempt(?int $timeout = null): ?ChatworkException
    {
        $token = Chatwork::tokenOf($this->token);
        if ($token === null) {
            return new ChatworkException('There is no API token of Chatwork, or it cannot be read.', false);
        }
        try {
            (new ChatworkClient($token, $timeout, isset($timeout) ? static::SYNC_CONNECT_TIMEOUT : null))->send($this->roomId, $this->body);
            return null;
        } catch (ChatworkException $e) {
            return $e;
        }
    }
}
