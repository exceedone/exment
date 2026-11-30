<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\Encryption\AppKeyMigration;
use Illuminate\Console\Command;

/**
 * The secrets of APP_KEY moved to the way of now (ISS00152, stage 3b):
 *   php artisan exment:app-key status                 the values of the way of now / to move / not read
 *   php artisan exment:app-key migrate --dry-run      the values to move counted, nothing changed
 *   php artisan exment:app-key migrate [--seconds=N]  moved (a backup of the last 7 days needed);
 *                                                     stopped, it goes on from there the next time
 */
class AppKeyCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:app-key {action=status : status or migrate} {--dry-run : count only} {--seconds=0 : stop after this many seconds (0: no limit)}';

    /**
     * @var string
     */
    protected $description = 'The secrets encrypted with APP_KEY: their state, and moved to the way of now (the keys of the encrypted columns, or the APP_KEY of now).';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        $action = strval($this->argument('action'));
        if ($action === 'status') {
            $rows = [];
            foreach (AppKeyMigration::status() as $item => $counts) {
                $rows[] = [$item, $counts['current'], $counts['move'], $counts['unreadable']];
            }
            $this->table(['kind', 'the way of now', 'to move', 'not read'], $rows);
            $this->line('plugins, log_archives: written again with the APP_KEY of now in the form they had (a plugin of another goes on decrypt()ing its options).');
            return 0;
        }
        if ($action !== 'migrate') {
            $this->error('status or migrate');
            return 1;
        }
        $dryRun = boolval($this->option('dry-run'));
        if (!$dryRun && AppKeyMigration::hasRecentBackup()) {
            $this->line('The backup: ' . strval(AppKeyMigration::recentBackup()));
            $this->line('While it runs, the maintenance mode is better (php artisan exment:maintenance on): an edit made meanwhile is not overwritten, it is moved on a next run.');
        }
        $result = AppKeyMigration::migrate($dryRun, max(0, intval($this->option('seconds'))));
        if ($result['stopped'] === 'no_backup') {
            $this->error('No backup made in the last ' . AppKeyMigration::BACKUP_DAYS . ' days: make one first (php artisan exment:backup). Nothing was changed.');
            return 1;
        }
        $rows = [];
        foreach ($result['moved'] as $item => $moved) {
            $rows[] = [$item, $moved, $result['unreadable'][$item] ?? 0];
        }
        $this->table(['kind', $dryRun ? 'to move' : 'moved', 'not read (left as they are)'], $rows);
        if ($dryRun) {
            $this->info('Dry run: nothing was changed.');
        } elseif (!$result['done']) {
            $this->warn('Stopped: run it again to go on from there.');
        } else {
            $this->info('Done.');
        }
        $left = AppKeyMigration::previousKeyNeeded();
        if ($left > 0) {
            $this->warn($left . ' value(s) still need a key APP_KEY had before: keep APP_PREVIOUS_KEYS until this is 0 (exment:app-key status).');
        }
        return 0;
    }
}
