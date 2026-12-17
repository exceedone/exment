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
    /**
     * the jobs table (database driver) has the job of the table taken by a worker (reserved_at set) and nothing moved
     * for the wait: the worker was most likely stopped in the middle (killed, restarted); the row stays reserved until
     * retry_after of the connection. Only the database driver can tell (see queueRows()).
     */
    public const HINT_RESERVED_STALE = 'reserved_stale';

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

    /**
     * A step (or its next part) is put on the queue. $delivery: the token the job carries (StorageConversionJob::$delivery);
     * the newest one wins - a job with another token was replaced ("queue the job again") and stops (isSuperseded()).
     */
    public static function queued(int $tableId, string $step, int $delaySeconds = 0, ?string $delivery = null): void
    {
        static::put($tableId, ['step' => $step, 'queued_at' => time() + max(0, $delaySeconds), 'started_at' => null, 'finished_at' => null,
            'beat_at' => null, 'delivery' => $delivery]);
    }

    public static function started(int $tableId, string $step, ?string $delivery = null): void
    {
        $now = static::get($tableId) ?? [];
        static::put($tableId, ['step' => $step, 'queued_at' => $now['queued_at'] ?? time(), 'started_at' => time(), 'finished_at' => null,
            'beat_at' => null, 'delivery' => $now['delivery'] ?? $delivery]);
    }

    /** The job is still working (before each batch): the page does not call it stopped while it moves. */
    public static function beat(int $tableId, ?string $delivery = null): void
    {
        $now = static::get($tableId);
        if ($now === null || !empty($now['finished_at']) || static::isSuperseded($tableId, $delivery, $now)) {
            return;
        }
        $now['beat_at'] = time();
        static::put($tableId, $now);
    }

    public static function finished(int $tableId, string $step, ?string $delivery = null): void
    {
        $now = static::get($tableId);
        if ($now === null || $now['step'] !== $step || !empty($now['finished_at']) || empty($now['started_at'])) {
            return; // a newer part was queued meanwhile (it is what the page follows)
        }
        if (static::isSuperseded($tableId, $delivery, $now)) {
            return; // a job that was replaced: the page follows the new one
        }
        $now['finished_at'] = time();
        static::put($tableId, $now);
    }

    /**
     * Whether a job with this token was replaced by a newer one of the same table (queued again, or the next part):
     * it must stop without doing anything. A job without a token (queued before tokens existed, or made and run
     * directly) and a lost cache entry are not stopped here; the steps are still safe to run twice (StorageConversionJob).
     *
     * @phpstan-impure
     * @param array{delivery: string|null}|null $entry the entry already read (else it is read)
     */
    public static function isSuperseded(int $tableId, ?string $delivery, ?array $entry = null): bool
    {
        if ($delivery === null) {
            return false;
        }
        $now = $entry ?? static::get($tableId);
        return $now !== null && $now['delivery'] !== null && $now['delivery'] !== $delivery;
    }

    /**
     * Read from the cache: each call can give another answer (a job moves the step on).
     *
     * @phpstan-impure
     * @return array{step: string, queued_at: int, started_at: int|null, finished_at: int|null, beat_at: int|null, delivery: string|null}|null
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
            'beat_at' => isset($v['beat_at']) ? (int)$v['beat_at'] : null,
            'delivery' => isset($v['delivery']) && is_string($v['delivery']) && $v['delivery'] !== '' ? $v['delivery'] : null,
        ];
    }

    /**
     * For the page: the step, whether it waits for a worker or runs, since when, and a hint when it has waited or
     * run without progress for longer than waitMinutes(). Null when nothing is queued or running.
     *
     * With the database driver the jobs table is read too, and it wins over the cache: a job of the table that a
     * worker took (reserved_at set) and that has not moved for the wait is HINT_RESERVED_STALE (the worker was
     * stopped in the middle; ISS00064: the page said "no worker takes the job" for a job that a worker had taken).
     * It is shown even when the cache has no entry (a flush, another cache store of the worker). 'job_id' and
     * 'reserved_at' name that row for requeue. Other drivers (redis, sqs, sync...) cannot be looked into: the
     * cache alone decides, as before (no reserved_stale; a step that stopped shows "stalled").
     *
     * @phpstan-impure
     * @return array{step: string, phase: string, since: int, minutes: int, hint: string|null, job_id?: int, reserved_at?: int}|null
     */
    public static function status(int $tableId, ?int $now = null): ?array
    {
        $p = static::get($tableId);
        $now = $now ?? time();
        $limit = static::waitMinutes() * 60;
        $rows = static::queueRows($tableId);

        if ($rows !== null) {
            foreach ($rows as $row) {
                if ($row['table_id'] !== $tableId || $row['reserved_at'] === null) {
                    continue;
                }
                // the last sign of life: when it was taken, or the last batch of the same delivery
                $last = $row['reserved_at'];
                if ($p !== null && empty($p['finished_at']) && ($p['delivery'] === null || $row['delivery'] === null || $p['delivery'] === $row['delivery'])) {
                    $last = max($last, (int)($p['beat_at'] ?? 0));
                }
                if ($now - $last >= $limit) {
                    return ['step' => $row['operation'] ?? ($p['step'] ?? ''), 'phase' => 'running', 'since' => $row['reserved_at'], 'minutes' => static::waitMinutes(),
                        'hint' => self::HINT_RESERVED_STALE, 'job_id' => $row['id'], 'reserved_at' => $row['reserved_at']];
                }
            }
        }

        if ($p === null || !empty($p['finished_at'])) {
            // the cache says nothing (lost, or another store than the request's) but the jobs table has a job of the
            // table that no worker took: it waits, and after the wait no worker reads the storage queue (database driver)
            foreach ($rows ?? [] as $row) {
                if ($row['table_id'] === $tableId && $row['reserved_at'] === null) {
                    $since = $row['available_at'];
                    return ['step' => (string)($row['operation'] ?? ''), 'phase' => 'queued', 'since' => $since, 'minutes' => static::waitMinutes(),
                        'hint' => $now - $since >= $limit ? self::HINT_WAITING_WORKER : null];
                }
            }
            return null;
        }
        if (empty($p['started_at'])) {
            $since = (int)$p['queued_at'];
            if ($rows !== null) {
                // a worker took it (the cache of the worker did not say so yet, or is another store): running
                foreach ($rows as $row) {
                    if ($row['table_id'] === $tableId && $row['reserved_at'] !== null) {
                        return ['step' => (string)$p['step'], 'phase' => 'running', 'since' => $row['reserved_at'], 'minutes' => static::waitMinutes(), 'hint' => null];
                    }
                }
            }
            $hint = null;
            if ($now - $since >= $limit) {
                // a job row waits on the queue: no worker reads it; no row: the job was never queued (a dispatch that
                // failed). Known only for the database driver; otherwise: waiting for a worker, as before
                $hint = ($rows !== null && count($rows) === 0) ? self::HINT_NOT_QUEUED : self::HINT_WAITING_WORKER;
            }
            return ['step' => (string)$p['step'], 'phase' => 'queued', 'since' => $since, 'minutes' => static::waitMinutes(), 'hint' => $hint];
        }
        $since = (int)$p['started_at'];
        $last = max($since, (int)($p['beat_at'] ?? 0));
        return ['step' => (string)$p['step'], 'phase' => 'running', 'since' => $since, 'minutes' => static::waitMinutes(),
            'hint' => $now - $last >= $limit ? self::HINT_STALLED : null];
    }

    /**
     * Whether a storage conversion job waits in the jobs table of the queue connection, on the storage queue.
     * Null when it cannot be known (another driver than "database", the table not readable).
     */
    public static function jobOnQueue(): ?bool
    {
        $rows = static::queueRows(null);
        return $rows === null ? null : count($rows) > 0;
    }

    /**
     * The conversion jobs in the jobs table of the queue connection, on the storage queue: of the table ($tableId), or
     * all. A row whose table cannot be read from its payload is kept (table_id null): it may be the table's.
     * Null when it cannot be known: only the "database" driver keeps its jobs where they can be read (redis, sqs,
     * beanstalkd keep them elsewhere, sync runs them at once); a table that cannot be read gives null too.
     *
     * The payload is only matched with patterns (never unserialized): the public properties of StorageConversionJob.
     *
     * @return array<int, array{id: int, table_id: int|null, operation: string|null, delivery: string|null, reserved_at: int|null, available_at: int, attempts: int}>|null
     */
    public static function queueRows(?int $tableId): ?array
    {
        try {
            $query = static::jobsTable();
            if ($query === null) {
                return null;
            }
            $found = $query->where('payload', 'like', '%StorageConversionJob%')->orderBy('id')->limit(200)
                ->get(['id', 'payload', 'reserved_at', 'available_at', 'attempts']);
        } catch (\Throwable $ex) {
            return null;
        }
        $rows = [];
        foreach ($found as $row) {
            $payload = json_decode(strval($row->payload), true);
            $command = is_array($payload) ? strval($payload['data']['command'] ?? '') : '';
            $id = preg_match('/s:7:"tableId";i:(\d+);/', $command, $m) ? (int)$m[1] : null;
            if ($tableId !== null && $id !== null && $id !== $tableId) {
                continue;
            }
            $rows[] = [
                'id' => (int)$row->id,
                'table_id' => $id,
                'operation' => preg_match('/s:9:"operation";s:\d+:"([a-z_]+)";/', $command, $m) ? $m[1] : null,
                'delivery' => preg_match('/s:8:"delivery";s:\d+:"([A-Za-z0-9]+)";/', $command, $m) ? $m[1] : null,
                'reserved_at' => $row->reserved_at === null ? null : (int)$row->reserved_at,
                'available_at' => (int)($row->available_at ?? 0),
                'attempts' => (int)$row->attempts,
            ];
        }
        return $rows;
    }

    /**
     * Delete the row of a job that a worker took and left (HINT_RESERVED_STALE), before it is queued again: otherwise
     * the queue delivers it again after retry_after. Only while it is still reserved at the same time (a worker that
     * took it again since then keeps it). A worker still running it deletes it at its end as usual (no row: nothing).
     * Database driver only; returns whether a row was deleted.
     */
    public static function deleteReserved(int $jobId, int $reservedAt): bool
    {
        try {
            $query = static::jobsTable();
            return $query !== null && $query->where('id', $jobId)->where('reserved_at', $reservedAt)->delete() > 0;
        } catch (\Throwable $ex) {
            return false;
        }
    }

    /** The jobs table of the queue connection on the storage queue; null for another driver than "database". */
    private static function jobsTable(): ?\Illuminate\Database\Query\Builder
    {
        $connection = strval(config('queue.default'));
        $settings = (array)config('queue.connections.' . $connection, []);
        if (($settings['driver'] ?? null) !== 'database') {
            return null;
        }
        $queue = static::queueName() ?? strval($settings['queue'] ?? 'default');
        return \Illuminate\Support\Facades\DB::connection($settings['connection'] ?? null)->table(strval($settings['table'] ?? 'jobs'))
            ->where('queue', $queue);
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
