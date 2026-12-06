<?php

namespace Exceedone\Exment\Services\Meili;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Jobs\ExtractMeiliFileTextJob;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\File;
use Illuminate\Support\Facades\DB;

/**
 * The files attached before the search of the attachments without Meilisearch was turned on
 * (ISS02836): FileTextDb keeps the text of the files saved after it, so the files of before are
 * read here, a few at a time. Each step queues the reading of at most $limit files not in
 * file_texts yet (ExtractMeiliFileTextJob, which also stores the text), in the order of their uuid,
 * and remembers the last uuid: a step goes on where the one before stopped. While it runs, the
 * schedule takes a step every five minutes (exment:file-text-backfill); a person can take one from
 * the settings page or the command line too.
 *
 * The state is one row of the table systems, read and written without the cache: the command (run
 * by cron, maybe as another user than the web server) and the settings page share it, and a file
 * of the cache made by one of them may not be writable by the other.
 */
class FileTextBackfill
{
    /** The name of its row in the table systems. */
    public const SYSTEM_NAME = 'meili_file_text_backfill';

    /** The files queued in one step. */
    public const DEFAULT_LIMIT = 200;

    /** The files read in the request of the settings page when the queue is "sync" (read at once). */
    public const SYNC_LIMIT = 20;

    /**
     * @return array{running: bool, cursor: string, queued: int, started_at: ?string, finished_at: ?string}
     */
    public static function state(): array
    {
        $state = [];
        try {
            $value = DB::table(SystemTableName::SYSTEM)->where('system_name', static::SYSTEM_NAME)->value('system_value');
            $decoded = is_string($value) ? json_decode($value, true) : null;
            $state = is_array($decoded) ? $decoded : [];
        } catch (\Throwable $e) {
            $state = [];
        }
        return [
            'running' => boolval($state['running'] ?? false),
            'cursor' => strval($state['cursor'] ?? ''),
            'queued' => intval($state['queued'] ?? 0),
            'started_at' => isset($state['started_at']) ? strval($state['started_at']) : null,
            'finished_at' => isset($state['finished_at']) ? strval($state['finished_at']) : null,
        ];
    }

    public static function running(): bool
    {
        return static::state()['running'];
    }

    /** From the first file again. */
    public static function start(): void
    {
        static::save(['running' => true, 'cursor' => '', 'queued' => 0, 'started_at' => now()->toDateTimeString(), 'finished_at' => null]);
    }

    public static function stop(): void
    {
        $state = static::state();
        $state['running'] = false;
        static::save($state);
    }

    /**
     * One step: the reading of at most $limit files queued. Nothing while the search of the
     * attachments on the database is not enabled (the setting off, or the table not migrated).
     *
     * @return int the files queued
     */
    public static function step(int $limit = self::DEFAULT_LIMIT): int
    {
        if (!FileTextDb::enabled()) {
            return 0;
        }
        $state = static::state();
        if (!$state['running']) {
            $state = ['running' => true, 'cursor' => '', 'queued' => 0, 'started_at' => now()->toDateTimeString(), 'finished_at' => null];
        }
        $files = static::filesQuery($state['cursor'])->limit(max(1, $limit))->get();
        foreach ($files as $file) {
            ExtractMeiliFileTextJob::dispatch(strval($file->uuid), strval($file->parent_type), $file->parent_id);
            $state['cursor'] = strval($file->uuid);
        }
        $state['queued'] += $files->count();
        if ($files->count() < max(1, $limit)) {
            $state['running'] = false;
            $state['finished_at'] = now()->toDateTimeString();
        }
        static::save($state);
        return $files->count();
    }

    /**
     * The files of the records (attachments and file columns) after the cursor whose text is not
     * kept yet.
     *
     * @return \Illuminate\Database\Eloquent\Builder<File>
     */
    public static function filesQuery(string $cursor = '')
    {
        $query = File::query()
            ->whereIn('parent_type', static::tableNames())
            ->whereNotNull('parent_id')
            ->whereNotIn('uuid', DB::table(FileTextDb::TABLE)->select('file_uuid'))
            ->orderBy('uuid');
        if ($cursor !== '') {
            $query->where('uuid', '>', $cursor);
        }
        return $query;
    }

    /**
     * How far: the files of the records, and those whose text is kept.
     *
     * @return array{total: int, kept: int}
     */
    public static function progress(): array
    {
        if (!FileTextDb::tableReady()) {
            return ['total' => 0, 'kept' => 0];
        }
        $total = File::query()->whereIn('parent_type', static::tableNames())->whereNotNull('parent_id')->count();
        $kept = DB::table(FileTextDb::TABLE)->count();
        return ['total' => $total, 'kept' => min($kept, $total)];
    }

    /** @return string[] the names of the custom tables (the parents of the files of records) */
    protected static function tableNames(): array
    {
        return CustomTable::allRecords()->pluck('table_name')->map(fn ($name) => strval($name))->values()->all();
    }

    /** @param array<string, mixed> $state */
    protected static function save(array $state): void
    {
        DB::table(SystemTableName::SYSTEM)->updateOrInsert(
            ['system_name' => static::SYSTEM_NAME],
            ['system_value' => json_encode($state), 'updated_at' => now(), 'created_at' => now()]
        );
    }

    /** For the tests. */
    public static function reset(): void
    {
        DB::table(SystemTableName::SYSTEM)->where('system_name', static::SYSTEM_NAME)->delete();
    }
}
