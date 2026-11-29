<?php

namespace Exceedone\Exment\Services\MailQueue;

use Exceedone\Exment\Services\LogManagement\LogPrivacy;
use Exceedone\Exment\Services\QueueWorker;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;

/**
 * The state of the queue for the page "Failed mails and queue": the connection (QUEUE_CONNECTION),
 * the jobs waiting, the failed jobs (failed_jobs) with "Retry" and "Forget", and whether a worker
 * takes the jobs (the heartbeat of QueueWorker, as the security check).
 */
class QueueStatus
{
    /** The failed jobs shown. */
    public const FAILED_LIST = 50;

    /** The length of the error of a failed job shown. */
    public const EXCEPTION_LENGTH = 300;

    public static function connection(): string
    {
        return strval(config('queue.default', 'sync'));
    }

    public static function driver(): string
    {
        $connection = static::connection();
        return strval(config("queue.connections.{$connection}.driver", $connection));
    }

    /** Whether the site uses a queue (else each job runs in the request). */
    public static function used(): bool
    {
        return QueueWorker::used();
    }

    /**
     * The worker: ok, stale (no worker took the heartbeat), unknown (no heartbeat sent yet), unused.
     */
    public static function workerState(): string
    {
        return QueueWorker::state();
    }

    public static function lastHeartbeat(): ?\Carbon\Carbon
    {
        return QueueWorker::lastDone();
    }

    /**
     * The jobs waiting in the default queue (null: the queue cannot tell).
     */
    public static function pending(): ?int
    {
        if (!static::used()) {
            return 0;
        }
        try {
            return intval(Queue::connection()->size());
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The failed job provider of Laravel (queue.failer), null without one.
     */
    protected static function failer(): ?FailedJobProviderInterface
    {
        try {
            // (a test or an application may bind another provider)
            /** @var mixed $failer */
            $failer = app('queue.failer');
        } catch (\Throwable $e) {
            return null;
        }
        return $failer instanceof FailedJobProviderInterface ? $failer : null;
    }

    /**
     * The failed jobs (null: they cannot be read, as without the table failed_jobs).
     */
    public static function failedCount(): ?int
    {
        $failer = static::failer();
        if (is_null($failer)) {
            return null;
        }
        try {
            if ($failer instanceof CountableFailedJobProvider) {
                return intval($failer->count());
            }
            return count((array)$failer->all());
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The last failed jobs, the newest first.
     *
     * @return array<int, array{id: string, connection: string, queue: string, name: string, failed_at: string, exception: string}>|null
     */
    public static function failedJobs(int $limit = self::FAILED_LIST): ?array
    {
        $failer = static::failer();
        if (is_null($failer)) {
            return null;
        }
        try {
            $all = (array)$failer->all();
        } catch (\Throwable $e) {
            return null;
        }

        $jobs = [];
        foreach (array_slice($all, 0, max(1, $limit)) as $record) {
            $record = (array)$record;
            $payload = json_decode(strval($record['payload'] ?? ''), true);
            $exception = trim(strtok(strval($record['exception'] ?? ''), "\n") ?: '');
            if (!LogPrivacy::storeInput()) {
                $exception = LogPrivacy::maskText($exception);
            }
            $jobs[] = [
                'id' => strval($record['id'] ?? ''),
                'connection' => strval($record['connection'] ?? ''),
                'queue' => strval($record['queue'] ?? ''),
                'name' => is_array($payload) ? strval($payload['displayName'] ?? ($payload['job'] ?? '')) : '',
                'failed_at' => strval($record['failed_at'] ?? ''),
                'exception' => mb_strimwidth($exception, 0, static::EXCEPTION_LENGTH, '...'),
            ];
        }
        return $jobs;
    }

    /**
     * Put a failed job back in its queue (php artisan queue:retry).
     */
    public static function retry(string $id): bool
    {
        $failer = static::failer();
        if ($id === '' || is_null($failer)) {
            return false;
        }
        try {
            if (is_null($failer->find($id))) {
                return false;
            }
            Artisan::call('queue:retry', ['id' => [$id]]);
            return true;
        } catch (\Throwable $e) {
            \Log::warning('[Exment] a failed job was not retried: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Remove a failed job (php artisan queue:forget).
     */
    public static function forget(string $id): bool
    {
        $failer = static::failer();
        if ($id === '' || is_null($failer)) {
            return false;
        }
        try {
            return boolval($failer->forget($id));
        } catch (\Throwable $e) {
            return false;
        }
    }
}
