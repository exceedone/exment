<?php

namespace Exceedone\Exment\Console;

use ExmentAdminCore\Admin\Console\InstallCommand as AdminInstallCommand;

class InstallCommand extends AdminInstallCommand
{
    use CommandTrait;
    use InstallUpdateTrait;

    /**
     * The console command name.
     *
     * @var string
     */
    protected $signature = 'exment:install';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Install the exment package';

    /**
     * Install directory.
     *
     * @var string
     */
    protected $directory = '';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();

        $this->initExmentCommand();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        // a database older than this version needs: stopped before anything is made
        if (($tooOld = \Exceedone\Exment\Services\Installer\DatabaseRequirement::tooOld()) !== null) {
            $this->error($tooOld);
            $this->error(strval(exmtrans('install.error.database_too_old_nothing_changed')));
            return 1;
        }

        $this->publishStaticFiles();

        $this->createExmentBootstrapFile();

        $exitCode = $this->initDatabase();
        if ($exitCode !== 0) {
            return $exitCode;
        }

        $this->initAdminDirectory();

        // installed: the web installer is closed from now on, even while the database is down
        if (hasTable(\Exceedone\Exment\Enums\SystemTableName::SYSTEM)) {
            \Exceedone\Exment\Services\Installer\InstalledState::markInstalled();
        }

        $this->makePassportKeys();
        $this->tellAboutTheQueue();
        return 0;
    }

    /**
     * The keys of Passport (the API, the MCP and the apps sign their tokens with them), as the web
     * installer makes them: without them every call of the API stops with "Invalid key supplied".
     * Made only when missing: keys already there (another server of the same site) are kept.
     */
    protected function makePassportKeys(): void
    {
        try {
            $private = \Laravel\Passport\Passport::keyPath('oauth-private.key');
            $public = \Laravel\Passport\Passport::keyPath('oauth-public.key');
            if (file_exists($private) && file_exists($public)) {
                return;
            }
            if (file_exists($private) || file_exists($public)) {
                $this->warn('Only one of the keys of the API is there (' . (file_exists($private) ? $private : $public) . '). Check it, then run: php artisan passport:keys --force');
                return;
            }
            $this->call('passport:keys');
        } catch (\Throwable $e) {
            $this->warn('The keys of the API could not be made: ' . $e->getMessage() . ' Run: php artisan passport:keys');
        }
    }

    /**
     * The work in the background (notifications, mails, the search index) waits in the queue until
     * something runs it. With a queue other than "sync" and nothing running it, it only piles up:
     * say how to run it, the worker or cron (the system setting queue_by_cron).
     */
    protected function tellAboutTheQueue(): void
    {
        $connection = strval(config('queue.default'));
        if ($connection === 'sync' || $connection === '') {
            return;
        }
        $base = base_path();
        $this->line('');
        $this->info("The queue of this site is \"{$connection}\": notifications and mails wait in it until something runs them. One of:");
        $this->line("  - a worker that keeps running (supervisor, systemd): php {$base}" . DIRECTORY_SEPARATOR . 'artisan queue:work --tries=3');
        $this->line("  - a server where nothing may keep running: cron every minute, * * * * * php {$base}" . DIRECTORY_SEPARATOR . 'artisan schedule:run, and turn on "' . strval(exmtrans('system.queue_by_cron')) . '" in the settings of the search (or QUEUE_CONNECTION=sync in .env: the work is done while the page saves)');
    }

    /**
     * Create tables and seed it. --force: the install is asked for (the command, the
     * install screen), also on a site whose APP_ENV is production, where migrate and db:seed
     * would otherwise ask, and stop without a terminal ("Command cancelled") with no table made.
     *
     * @return int the exit code: 0, or that of the step that failed
     */
    public function initDatabase()
    {
        $exitCode = intval($this->call('migrate', ['--force' => true]));
        if ($exitCode !== 0) {
            $this->error('exment:install: migrate failed (exit ' . $exitCode . '). No table was made.');
            return $exitCode;
        }

        $exitCode = intval($this->call('db:seed', ['--class' => \Exceedone\Exment\Database\Seeder\InstallSeeder::class, '--force' => true]));
        if ($exitCode !== 0) {
            $this->error('exment:install: db:seed failed (exit ' . $exitCode . ').');
            return $exitCode;
        }
        return 0;
    }
}
