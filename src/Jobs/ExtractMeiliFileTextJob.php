<?php

namespace Exceedone\Exment\Jobs;

use Exceedone\Exment\Model\File;
use Exceedone\Exment\Services\Meili\FileText;
use Exceedone\Exment\Services\Meili\FileTextReader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Reads the text of one file of a record for the full-text search (ISS00051), keeps it in the
 * cache, and syncs the document of the record again (which now takes the text from the cache).
 * The reading is in a child process with a time and a memory limit (FileTextReader).
 */
class ExtractMeiliFileTextJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    /** The child has its own limit; this is the worker's. */
    public int $timeout = 120;

    public function __construct(public string $fileUuid, public string $tableName, public string|int $valueId)
    {
        $this->afterCommit();
        try {
            // the heavy queue: never in front of the documents of the records saved now
            $this->onQueue(config('meilisearch.reindex_queue', 'default'));
        } catch (\Throwable $e) {
            $this->onQueue('default');
        }
    }

    public function handle(): void
    {
        $file = File::query()->where('uuid', $this->fileUuid)->first();
        if ($file === null) {
            return;
        }
        // the text is read only when the site wants it (the setting may be off by now)
        if (!FileText::enabled()) {
            return;
        }
        [$text, $status] = FileTextReader::read($file);
        FileText::remember($file, $text, $status);
        // also for the search without Meilisearch (the table file_texts)
        \Exceedone\Exment\Services\Meili\FileTextDb::store($file, $text);
        // a file not read is told in the log, by its id (not its name), for the administrators
        if (in_array($status, ['too_large', 'failed', 'unreadable'], true)) {
            \Log::notice('[Meili] the text of a file was not read (' . $status . '): file ' . $file->uuid . ' of ' . $this->tableName . ' #' . $this->valueId);
        }
        SyncMeiliDocumentJob::dispatch($this->tableName, $this->valueId, 'upsert');
    }
}
