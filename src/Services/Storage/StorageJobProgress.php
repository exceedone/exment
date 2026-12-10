<?php

namespace Exceedone\Exment\Services\Storage;

use Illuminate\Support\Facades\Cache;

/**
 * Where the queued step of a table's conversion is (StorageConversionJob): queued, started, finished. Kept in
 * the cache (one small entry per table), so the conversion page can say "waiting for a worker" or "no progress"
 * instead of showing a state that is not reached yet (ISS00064: the conversion jobs waited 69 s behind the
 * notification jobs of the default queue; a worker restarted while a job ran left it reserved until retry_after).
 *
 * Only times and the step code - never a value. Losing the entry (a cache flush) only loses the hint.
 */
final class StorageJobProgress
{
    public const HINT_WAITING_WORKER = 'waiting_worker';
    public const HINT_STALLED = 'stalled';
    /** waited for the wait, and the queue (database driver) has no conversion job: it was never put on the queue */
    public const HINT_NOT_QUEUED = 'not_queued';

    /** the queue of the storage jobs when config exment.storage_queue is not set */
    public const DEFAULT_QUEUE = 'exment-storage';

    private const KEY = 'exment_storage_job_progress_';
    private const TTL_SECONDS = 7 * 24 * 3600;

    /**
     * The queue the storage jobs are put on (config exment.storage_queue, env EXMENT_STORAGE_QUEUE), so that they do
     * not wait behind the notification jobs of the default queue. An empty value: the connection's default queue.
     */
    public static function queueName(): ?string
    {
        $name = config('exment.storage_queue', self::DEFAULT_QUEUE);
        $name = is_string($name) ? trim($name) : '';
        return $name === '' ? null : $name;
    }

    /** The --queue option for a worker that runs the storage jobs and the other jobs: "exment-storage,default". */
    public static function workerQueues(): string
    {
        $name = static::queueName();
        return $name === null || $name === 'default' ? 'default' : $name . ',default';
    }

    /** Minutes before the page says that no worker took the job, or that the job made no progress. */
    public static function waitMinutes(): int
    {
        return max(1, intval(config('exment.storage_queue_wait_minutes', 5)));
    }

    public static function queued(int $tableId, string $step, int $delaySeconds = 0): void
    {
        static::put($tableId, ['step' => $step, 'queued_at' => time() + max(0, $delaySeconds), 'started_at' => null, 'finished_at' => null]);
    }

    public static function started(int $tableId, string $step): void
    {
        $now = static::get($tableId) ?? [];
        static::put($tableId, ['step' => $step, 'queued_at' => $now['queued_at'] ?? time(), 'started_at' => time(), 'finished_at' => null]);
    }

    public static function finished(int $tableId, string $step): void
    {
        $now = static::get($tableId);
        if ($now === null || $now['step'] !== $step || !empty($now['finished_at']) || empty($now['started_at'])) {
            return; // a newer part was queued meanwhile (it is what the page follows)
        }
        $now['finished_at'] = time();
        static::put($tableId, $now);
    }

    /**
     * Read from the cache: each call can give another answer (a job moves the step on).
     *
     * @phpstan-impure
     * @return array{step: string, queued_at: int, started_at: int|null, finished_at: int|null}|null
     */
    public static function get(int $tableId): ?array
    {
        try {
            $v = Cache::get(self::KEY . $tableId);
        } catch (\Throwable $ex) {
            return null;
        }
        if (!is_array($v) || !isset($v['step'], $v['queued_at'])) {
            return null;
        }
        return [
            'step' => (string)$v['step'],
            'queued_at' => (int)$v['queued_at'],
            'started_at' => isset($v['started_at']) ? (int)$v['started_at'] : null,
            'finished_at' => isset($v['finished_at']) ? (int)$v['finished_at'] : null,
        ];
    }

    /**
     * For the page: the step, whether it waits for a worker or runs, since when, and a hint when it has waited or
     * run without progress for longer than waitMinutes(). Null when nothing is queued or running.
     *
     * @phpstan-impure
     * @return array{step: string, phase: string, since: int, minutes: int, hint: string|null}|null
     */
    public static function status(int $tableId, ?int $now = null): ?array
    {
        $p = static::get($tableId);
        if ($p === null || !empty($p['finished_at'])) {
            return null;
        }
        $now = $now ?? time();
        $limit = static::waitMinutes() * 60;
        if (empty($p['started_at'])) {
            $since = (int)$p['queued_at'];
            $hint = null;
            if ($now - $since >= $limit) {
                // a job row waits on the queue: no worker reads it; no row: the job was never queued (a dispatch that
                // failed). Known only for the database driver; otherwise: waiting for a worker, as before
                $hint = static::jobOnQueue() === false ? self::HINT_NOT_QUEUED : self::HINT_WAITING_WORKER;
            }
            return ['step' => (string)$p['step'], 'phase' => 'queued', 'since' => $since, 'minutes' => static::waitMinutes(), 'hint' => $hint];
        }
        $since = (int)$p['started_at'];
        return ['step' => (string)$p['step'], 'phase' => 'running', 'since' => $since, 'minutes' => static::waitMinutes(),
            'hint' => $now - $since >= $limit ? self::HINT_STALLED : null];
    }

    /**
     * Whether a storage conversion job waits in the jobs table of the queue connection, on the storage queue.
     * Null when it cannot be known (another driver than "database", the table not readable).
     */
    public static function jobOnQueue(): ?bool
    {
        try {
            $connection = strval(config('queue.default'));
            $settings = (array)config('queue.connections.' . $connection, []);
            if (($settings['driver'] ?? null) !== 'database') {
                return null;
            }
            $queue = static::queueName() ?? strval($settings['queue'] ?? 'default');
            return \Illuminate\Support\Facades\DB::connection($settings['connection'] ?? null)->table(strval($settings['table'] ?? 'jobs'))
                ->where('queue', $queue)->where('payload', 'like', '%StorageConversionJob%')->exists();
        } catch (\Throwable $ex) {
            return null;
        }
    }

    /** @param array<string, mixed> $value */
    private static function put(int $tableId, array $value): void
    {
        try {
            Cache::put(self::KEY . $tableId, $value, self::TTL_SECONDS);
        } catch (\Throwable $ex) {
            // only the hint of the page is lost
        }
    }
}
