<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\System;

/**
 * The queue run by the scheduler, without a resident worker (ISS02836): for a server where no
 * process may stay running (a rental server), the jobs waiting (the index of the full-text
 * search, the text of the attachments, the mails...) are run by "php artisan schedule:run" of
 * cron, every minute, for at most MAX_SECONDS. On only when the system setting queue_by_cron is
 * on and a queue is used (QUEUE_CONNECTION not "sync").
 */
class QueueByCron
{
    /** The most seconds a run of the scheduler works on the queue (the next one starts a minute later). */
    public const MAX_SECONDS = 50;

    /** Whether the setting is on (whatever the queue). */
    public static function enabled(): bool
    {
        try {
            return boolval(System::queue_by_cron());
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Whether the scheduler runs the queue now: the setting on and a queue used. */
    public static function active(): bool
    {
        return static::enabled() && QueueWorker::used();
    }

    /**
     * The queues worked on: those of the full-text search first (the index again, then the
     * changes), then the default one, each once.
     *
     * @return array<int, string>
     */
    public static function queues(): array
    {
        return array_values(array_unique(array_filter([
            strval(config('meilisearch.reindex_queue')),
            strval(config('meilisearch.sync_queue')),
            'default',
        ])));
    }

    /**
     * The options of "queue:work" for one run of the scheduler.
     *
     * @return array<string, mixed>
     */
    public static function workOptions(): array
    {
        return [
            'connection' => strval(config('queue.default')),
            '--queue' => implode(',', static::queues()),
            '--stop-when-empty' => true,
            '--max-time' => static::MAX_SECONDS,
            '--tries' => 3,
            '--sleep' => 1,
        ];
    }
}
