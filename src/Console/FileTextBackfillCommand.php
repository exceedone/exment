<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\Meili\FileTextBackfill;
use Exceedone\Exment\Services\Meili\FileTextDb;
use Illuminate\Console\Command;

/**
 * The text of the files attached before the search of the attachments without Meilisearch was
 * turned on (ISS02836): FileTextBackfill, a few files at a time, going on where it stopped.
 * - no option: one step (the schedule runs this every five minutes while it runs);
 * - --all: steps until every file is queued;
 * - --restart: from the first file again;
 * - --stop: stops the steps of the schedule.
 */
class FileTextBackfillCommand extends Command
{
    protected $signature = 'exment:file-text-backfill
        {--limit=200 : the files queued in one step}
        {--all : steps until every file is queued}
        {--restart : from the first file again}
        {--stop : stops the steps of the schedule}';

    protected $description = 'Reads the text of the files attached before the search of the attachments was turned on (a few at a time; goes on where it stopped)';

    public function handle(): int
    {
        if ($this->option('stop')) {
            FileTextBackfill::stop();
            $this->info('stopped');
            return 0;
        }
        if (!FileTextDb::enabled()) {
            $this->warn('The search of the contents of the attachments is off (or the table file_texts is not migrated): nothing to do.');
            return 0;
        }
        if ($this->option('restart')) {
            FileTextBackfill::start();
        }
        $limit = max(1, intval($this->option('limit')));
        $all = boolval($this->option('all'));
        do {
            $queued = FileTextBackfill::step($limit);
            $progress = FileTextBackfill::progress();
            $this->line(sprintf('queued %d files (read so far: %d of %d)', $queued, $progress['kept'], $progress['total']));
        } while ($all && FileTextBackfill::running());

        $this->info(FileTextBackfill::running()
            ? 'More files wait: the schedule goes on every five minutes (or run this again).'
            : 'Every file is queued. The queue reads them; the search finds them once read.');
        return 0;
    }
}
