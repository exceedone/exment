<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Lookup\Lookup;
use Exceedone\Exment\Services\Lookup\LookupException;
use Exceedone\Exment\Services\Lookup\PostalImporter;
use Illuminate\Console\Command;

/**
 * Import the postal code data of Japan Post into the server (Services\Lookup\PostalImporter):
 * downloaded from Japan Post, or from files (a server without the internet). Every month from the
 * schedule (--scheduled) while the feature is used, the data is kept on the server and updated
 * automatically (the settings).
 *
 *   php artisan exment:postal-import                        -- download KEN_ALL (and the offices when set)
 *   php artisan exment:postal-import --office               -- the offices too
 *   php artisan exment:postal-import --file=ken_all.zip [--file=jigyosyo.zip]
 *   php artisan exment:postal-import --if-changed           -- nothing when the download is the same
 */
class PostalImportCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:postal-import
                            {--file=* : A zip of Japan Post (ken_all.zip, jigyosyo.zip) or its CSV, instead of the download}
                            {--office : Import the offices with a postal code of their own too (JIGYOSYO)}
                            {--if-changed : Do nothing when the download is the same as the data imported}
                            {--allow-small : Import a file with fewer rows than the whole data (a part, for a test)}
                            {--scheduled : Run as the schedule does: only while the feature is used and updated automatically}';

    /**
     * @var string
     */
    protected $description = 'Import the postal code data of Japan Post (KEN_ALL, and the offices) for the postal code lookup.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        if (boolval($this->option('scheduled')) && !static::scheduled()) {
            return 0;
        }
        $importer = new PostalImporter();
        $files = array_values(array_filter((array)$this->option('file'), function ($file) {
            return is_string($file) && $file !== '';
        }));
        try {
            if (count($files) > 0) {
                $result = $importer->importFiles($files, !boolval($this->option('allow-small')));
            } else {
                $office = boolval($this->option('office')) || boolval(System::lookup_postal_office());
                $result = $importer->importDownloaded($office, boolval($this->option('if-changed')) || boolval($this->option('scheduled')));
            }
        } catch (LookupException $ex) {
            $this->error('postal code import failed: ' . $ex->getMessage());
            return 1;
        }
        if (!$result['imported']) {
            $this->info('postal codes: the data is the same as the one imported (' . $result['rows'] . ' rows), nothing changed');
            return 0;
        }
        $this->info('postal codes imported: ' . $result['rows'] . ' areas, ' . $result['offices'] . ' offices');
        return 0;
    }

    /**
     * Whether the schedule imports: the feature used, with the data on the server, updated
     * automatically.
     */
    public static function scheduled(): bool
    {
        return Lookup::postalEnabled()
            && Lookup::postalSource() === Lookup::SOURCE_LOCAL
            && boolval(System::lookup_postal_auto_update());
    }
}
