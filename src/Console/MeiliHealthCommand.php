<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\Meili\MeiliClientFactory;
use Exceedone\Exment\Services\Meili\MeiliSearchService;
use Illuminate\Console\Command;

/**
 * Check that Meilisearch is alive + index stats (for monitoring / cron health-check).
 * Exit code 0 = healthy, 1 = error -> easy to plug into a monitoring system.
 */
class MeiliHealthCommand extends Command
{
    use CommandTrait;
    use MeiliCommandTrait;

    protected $signature = 'exment:meili-health {--failed : Show the number of failed sync jobs}';

    protected $description = 'Check Meilisearch status (health + document count in the index)';

    public function __construct()
    {
        parent::__construct();

        $this->initExmentCommand();
    }

    public function handle(): int
    {
        if (!$this->assertMeiliSdkInstalled()) {
            return self::FAILURE;
        }

        $service = new MeiliSearchService(
            MeiliClientFactory::make(),
            config('meilisearch.index')
        );

        if (!$service->isAvailable()) {
            $this->error('[Meili] Could NOT connect to ' . config('meilisearch.host'));
            return self::FAILURE;
        }

        $this->info('[Meili] OK - ' . config('meilisearch.host'));

        // Stats on the number of documents in the merged index.
        //
        // Reaching /health proves nothing about the credentials - Meilisearch
        // answers it without authentication, so a wrong API key still gets an
        // "OK" above. Reading the stats is the first call that needs the key, so
        // failing it means the index is unusable: report an error and exit
        // non-zero, or a monitor watching the exit code calls it healthy.
        $statsFailed = false;
        try {
            $client = MeiliClientFactory::make();
            $stats = $client->index(config('meilisearch.index'))->stats();
            $this->line('  Index : ' . config('meilisearch.index'));
            $this->line('  Docs  : ' . ($stats['numberOfDocuments'] ?? '?'));
            $this->line('  Indexing: ' . (($stats['isIndexing'] ?? false) ? 'yes' : 'no'));
            $version = strval($client->version()['pkgVersion'] ?? '');
            $this->line('  Version: ' . ($version !== '' ? $version : '?'));
            $message = \Exceedone\Exment\Services\Meili\MeiliVersion::message($version);
            if ($message !== '') {
                // too old or old: a warning only (the full-text search is checked above)
                $this->warn('  ' . $message);
            }
        } catch (\Throwable $e) {
            $this->error('  Could not read index stats: ' . $e->getMessage());
            $statsFailed = true;
        }

        if ($this->option('failed')) {
            // Only meaningful with the database queue driver; count only the
            // Meili jobs so unrelated failures are not reported as sync issues.
            try {
                $failed = \DB::table('failed_jobs')->where('payload', 'LIKE', '%Meili%')->count();
                $pending = \DB::table('jobs')->where('payload', 'LIKE', '%Meili%')->count();
                $this->line("  Queue : pending={$pending}, failed={$failed} (Meili jobs, database driver)");
                if ($failed > 0) {
                    $this->warn("  {$failed} Meili job(s) failed -> consider `php artisan queue:retry all`");
                }
            } catch (\Throwable $e) {
                $this->warn('  Could not read queue tables (non-database queue driver?): ' . $e->getMessage());
            }
        }

        // the contents of the attachments (ISS00051): which kinds of files can be read
        if (\Exceedone\Exment\Services\Meili\FileText::enabled()) {
            $pdf = \Exceedone\Exment\Services\FileServer\TextExtractor::pdftotextPath();
            $ocr = \Exceedone\Exment\Services\FileServer\TextExtractor::ocrPath();
            $this->line('  Files : text, Word, Excel, PowerPoint; PDF ' . ($pdf !== null ? 'yes (' . $pdf . ')' : 'no') . '; OCR ' . ($ocr !== null ? 'yes' : 'no'));
            if ($pdf === null) {
                $this->warn('  ' . strval(exmtrans('system.meili_file_text_no_pdf')));
            }
        }

        return $statsFailed ? self::FAILURE : self::SUCCESS;
    }
}
