<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\FileServer\FileSearch;
use Exceedone\Exment\Services\FileServer\FileSearchIndex;
use Illuminate\Console\Command;

/**
 * File server, phase 4 (ISS00378): take the text of the files that do not
 * have it yet, and put all the folders and files into the index of
 * Meilisearch again (when exment.file_server_meili is on).
 */
class FileServerIndexCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'exment:file-server-index
        {--no-text : do not take the text of the files}
        {--site-index : from now on, keep the index of Meilisearch under a name of this site only, and rebuild it there (the index used before is left as it is)}';

    /**
     * @var string
     */
    protected $description = 'Take the text of the files of the file server for the search, and rebuild its index of Meilisearch.';

    public function handle(): int
    {
        if (!\Exceedone\Exment\Services\FileServer\Library::featureEnabled()) {
            $this->info('the file server is not used (Feature management)');
            return 0;
        }
        if (boolval($this->option('site-index')) && !$this->useSiteIndex()) {
            return 1;
        }
        $result = FileSearch::rebuild(!boolval($this->option('no-text')), function (int $count) {
            $this->line("... {$count}");
        });
        $this->info("nodes: {$result['indexed']}, texts: {$result['texts']}" . (FileSearch::meiliEnabled() ? ', meilisearch: ' . FileSearch::indexName() : ''));
        return 0;
    }

    /**
     * The index of this site only from now on (ISS03032). The index used before is not removed:
     * another site may keep its folders and files in it.
     */
    protected function useSiteIndex(): bool
    {
        $override = FileSearchIndex::override();
        if ($override !== '') {
            $this->error("The name of the index is set in the config (EXMENT_FILE_SERVER_MEILI_INDEX={$override}): remove it first.");
            return false;
        }
        $before = FileSearchIndex::saved();
        $name = FileSearchIndex::useSiteName();
        $this->info("the index of this site: {$name}" . ($before !== '' && $before !== $name ? " (before: {$before}, left as it is)" : ''));
        if ($before !== $name) {
            // the queue workers read the settings when they start
            try {
                $this->callSilent('queue:restart');
            } catch (\Throwable $e) {
                $this->warn('the queue workers could not be told to restart: ' . $e->getMessage());
            }
        }
        return true;
    }
}
