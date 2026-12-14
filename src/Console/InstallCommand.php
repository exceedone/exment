<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\Installer\AppKey;
use Exceedone\Exment\Services\Installer\InstalledState;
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

        $this->renewAppKey();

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
     * A new site (not installed, no table yet) whose APP_KEY is empty or the one of a download zip:
     * a key of its own, before anything is encrypted with it. As the install screen does
     * (key:generate); an installed site is never changed here (exment:app-key rotate keeps what
     * is encrypted).
     */
    protected function renewAppKey(): void
    {
        if (!AppKey::needsNew() || $this->installedAlready()) {
            return;
        }
        AppKey::make();
        $this->info('APP_KEY: a new key of this site was written to .env.');
    }

    /**
     * Installed, or the table "systems" is there (asked to the database itself: hasTable() keeps
     * the list it read for the rest of the process, and the tables are made after this). Unknown:
     * taken as installed.
     */
    protected function installedAlready(): bool
    {
        if (InstalledState::isInstalled()) {
            return true;
        }
        try {
            return \Schema::hasTable(SystemTableName::SYSTEM);
        } catch (\Throwable $e) {
            return true;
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
