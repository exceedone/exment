<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\VersionThinning;
use Illuminate\Console\Command;

/**
 * The older versions of the attachments thinned out by the policy (ISS02982).
 *
 *   php artisan exment:version-thin preview            -- how many would go now (nothing changes)
 *   php artisan exment:version-thin run                -- to the trash (at most "batch"), then the purge
 *   php artisan exment:version-thin restore [--document=ID]
 *   php artisan exment:version-thin schedule           -- every night; nothing while the feature is off
 */
class VersionThinningCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:version-thin
                            {action=schedule : preview, run, restore or schedule}
                            {--document= : restore: only the versions of this attachment}';

    /**
     * @var string
     */
    protected $description = 'Thin out the older versions of the attachments by the policy (to the trash first), and empty the trash of the days past.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        if (!VersionThinning::ready()) {
            $this->error('Update the database first (php artisan exment:update).');
            return 1;
        }
        switch (strval($this->argument('action'))) {
            case 'preview':
                $this->line(json_encode(VersionThinning::preview()) ?: '');
                return 0;
            case 'restore':
                $document = $this->option('document');
                $this->info('restored: ' . VersionThinning::restore(is_numeric($document) ? intval($document) : null));
                return 0;
            case 'run':
            case 'schedule':
                if (!VersionThinning::enabled()) {
                    $this->line('The feature "version_thinning" is not used.');
                    return 0;
                }
                $result = VersionThinning::run();
                $this->info("trashed: {$result['trashed']} ({$result['bytes']} bytes), purged: {$result['purged']}");
                return 0;
        }
        $this->error('The action is preview, run, restore or schedule.');
        return 1;
    }
}
