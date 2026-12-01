<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\Encryption\AppKeyMigration;
use Exceedone\Exment\Services\Encryption\AppKeyRotation;
use Illuminate\Console\Command;

/**
 * The secrets of APP_KEY moved to the way of now (ISS00152, stage 3b):
 *   php artisan exment:app-key status                 the values of the way of now / to move / not read
 *   php artisan exment:app-key migrate --dry-run      the values to move counted, nothing changed
 *   php artisan exment:app-key migrate [--seconds=N]  moved (a backup of the last 7 days needed);
 *                                                     stopped, it goes on from there the next time
 *   php artisan exment:app-key rotate                 a new APP_KEY, the one before in APP_PREVIOUS_KEYS
 *                                                     (a backup of the last 7 days needed; .env kept)
 *   php artisan exment:app-key forget-previous        APP_PREVIOUS_KEYS taken away, only when nothing
 *                                                     needs them and every plugin is checked
 *   php artisan exment:app-key rollback               APP_KEY back to the one before (.env kept)
 */
class AppKeyCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:app-key {action=status : status, migrate, rotate, forget-previous or rollback} {--dry-run : count only} {--seconds=0 : stop after this many seconds (0: no limit)}';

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
                $rows[] = [$item, $counts['current'], $counts['move'], $counts['unreadable'], $counts['failed'] ?? 0];
            }
            $this->table(['kind', 'the way of now', 'to move', 'not read', 'failed'], $rows);
            $this->line('plugins, log_archives: written again with the APP_KEY of now in the form they had (a plugin of another goes on decrypt()ing its options).');
            $this->line('plugin_tables: the plugins\' own tables, as they tell them (AppKeyMigratable).');
            $unchecked = AppKeyMigration::uncheckedPlugins();
            if (count($unchecked) > 0) {
                $this->warn('Plugins not checked (their own secrets are not known; APP_PREVIOUS_KEYS cannot be forgotten): ' . implode(', ', $unchecked));
            }
            return 0;
        }
        if (in_array($action, ['rotate', 'forget-previous', 'rollback'], true)) {
            try {
                $result = $action === 'rotate' ? AppKeyRotation::rotate() : ($action === 'forget-previous' ? AppKeyRotation::forgetPrevious() : AppKeyRotation::rollback());
            } catch (\RuntimeException $e) {
                $this->error($e->getMessage());
                return 1;
            }
            if ($action === 'forget-previous') {
                $this->info('.env changed: APP_PREVIOUS_KEYS taken away. The copies of .env (they kept the keys forgotten) taken away: ' . $result['removed']);
            } else {
                $this->info('.env changed; the one before is kept: ' . $result['kept']);
            }
            $this->line('With more than one web server (or a queue worker on another server), make .env the same on every server.');
            if ($action === 'rotate') {
                $this->line('Next: php artisan exment:app-key migrate (the values move to the new key; the old one is read meanwhile).');
            } elseif ($action === 'rollback') {
                $this->line('APP_KEY is the one before again; what was written with the new one is still read (it is in APP_PREVIOUS_KEYS).');
            }
            if ($action !== 'forget-previous') {
                $this->line('Restart the queue workers (php artisan queue:restart) and PHP-FPM if the config is cached.');
            }
            return 0;
        }
        if ($action !== 'migrate') {
            $this->error('status, migrate, rotate, forget-previous or rollback');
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
            $rows[] = [$item, $moved, $result['unreadable'][$item] ?? 0, $result['failed'][$item] ?? 0];
        }
        $this->table(['kind', $dryRun ? 'to move' : 'moved', 'not read (left as they are)', 'failed (need the key before; see the log)'], $rows);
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
