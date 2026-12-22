<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\Installer\AppKey;
use Exceedone\Exment\Services\Installer\InstalledState;
use Exceedone\Exment\Services\SystemRequire\Security\AppKeySecurity;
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
        // a database that does not answer: stopped in seconds (exment.db_connect_timeout). A database
        // not made yet goes on: migrate makes it
        if (!$this->databaseAnswers(function (\Throwable $e) {
            [$driver, $database] = $this->databaseConfig();
            return static::databaseMissing($e, $driver, $database);
        })) {
            return 1;
        }

        // the database refuses the login (DB_PASSWORD...): one clear message, nothing changed
        if (!$this->databaseReachable(true)) {
            return 1;
        }

        // a database older than this version needs: stopped before anything is made
        if (($tooOld = \Exceedone\Exment\Services\Installer\DatabaseRequirement::tooOld()) !== null) {
            $this->error($tooOld);
            $this->error(strval(exmtrans('install.error.database_too_old_nothing_changed')));
            return 1;
        }

        // stopped when the database cannot say whether this site is new (nothing changed yet)
        if (!$this->renewAppKey()) {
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

    /** The site, as the key step sees it: set up (marker, .env, or the table "systems"). */
    public const SITE_INSTALLED = 'installed';

    /** No table "systems" yet, or no database yet (migrate makes it): nothing is encrypted yet. */
    public const SITE_NEW = 'new';

    /** The database cannot be reached for another reason: whether the site is new is not known. */
    public const SITE_UNKNOWN = 'unknown';

    /** @var string|null why the database could not be reached (SITE_UNKNOWN) */
    protected $databaseError = null;

    /**
     * A new site whose APP_KEY is empty or the one of a download zip: a key of its own, before
     * anything is encrypted with it. As the install screen does (key:generate).
     *
     * A new site is also one whose database does not exist yet: migrate makes it (it asks
     * "Would you like to create it?" without --force). Before, every error of the database was
     * taken as "installed", so the key of the zip stayed on such a site.
     *
     * An installed site is never changed here (a new key would make what is encrypted with the
     * old one unreadable: exment:app-key rotate keeps it). When the database cannot be reached for
     * another reason (refused, a password...), the site may be installed with its database down:
     * the command stops and changes nothing, instead of guessing.
     *
     * @return bool false: stopped (nothing changed)
     */
    protected function renewAppKey(): bool
    {
        if (!AppKey::needsNew()) {
            return true;
        }
        $site = $this->siteState();
        if ($site === static::SITE_NEW) {
            AppKey::make();
            $this->info('APP_KEY: a new key of this site was written to .env.');
            return true;
        }
        if ($site === static::SITE_INSTALLED) {
            if (AppKeySecurity::isShipped()) {
                $this->warn('APP_KEY is the one of a download zip, kept: this site is installed, and what is encrypted with it would not be read with a new key. See the security check of the dashboard (php artisan exment:app-key rotate).');
            }
            return true;
        }
        $this->error('exment:install: the database cannot be reached: ' . strval($this->databaseError));
        $this->error('APP_KEY is empty or the one of a download zip, and is replaced only on a site not installed yet; whether this site is installed is not known while its database cannot be reached. Nothing was changed. Check DB_* in .env and run again.');
        return false;
    }

    /**
     * Installed, new, or unknown (SITE_*). Installed: the marker file or EXMENT_INITIALIZE (without
     * the database), or the table "systems" (asked to the database itself: hasTable() keeps the
     * list it read for the rest of the process, and the tables are made after this).
     */
    protected function siteState(): string
    {
        if ($this->installedMarked()) {
            return static::SITE_INSTALLED;
        }
        try {
            return $this->hasSystemsTable() ? static::SITE_INSTALLED : static::SITE_NEW;
        } catch (\Throwable $e) {
            [$driver, $database] = $this->databaseConfig();
            if (static::databaseMissing($e, $driver, $database)) {
                return static::SITE_NEW;
            }
            $this->databaseError = $e->getMessage();
            return static::SITE_UNKNOWN;
        }
    }

    protected function installedMarked(): bool
    {
        return InstalledState::isInstalled();
    }

    /**
     * The driver and the database name of the default connection, from the config (no connection).
     *
     * @return array{0: string, 1: string}
     */
    protected function databaseConfig(): array
    {
        $default = strval(config('database.default'));
        return [
            strval(config("database.connections.{$default}.driver")),
            strval(config("database.connections.{$default}.database")),
        ];
    }

    /**
     * @throws \Throwable the database cannot be reached
     */
    protected function hasSystemsTable(): bool
    {
        return \Schema::hasTable(SystemTableName::SYSTEM);
    }

    /**
     * Whether the error says the database itself does not exist (and nothing else): the cases
     * migrate makes it in (Laravel's MigrateCommand::handleMissingDatabase): MySQL / MariaDB
     * 1049 "Unknown database", PostgreSQL 08006 naming the database, SQLite without its file.
     * SQL Server: migrate does not make it, so not here (the install stops; make it and run again).
     */
    public static function databaseMissing(\Throwable $e, string $driver, string $database): bool
    {
        for ($ex = $e; $ex !== null; $ex = $ex->getPrevious()) {
            if ($ex instanceof \Illuminate\Database\SQLiteDatabaseDoesNotExistException) {
                return $driver === 'sqlite';
            }
            if (!$ex instanceof \PDOException) {
                continue;
            }
            if (in_array($driver, ['mysql', 'mariadb'], true)
                && (intval($ex->getCode()) === 1049 || intval($ex->errorInfo[1] ?? 0) === 1049)) {
                return true;
            }
            if ($driver === 'pgsql' && strval($ex->errorInfo[0] ?? '') === '08006'
                && $database !== '' && str_contains($ex->getMessage(), '"' . $database . '"')) {
                return true;
            }
        }
        return false;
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
        $this->line('  - a worker that keeps running (supervisor, systemd): ' . \Exceedone\Exment\Services\QueueWorker::command('--tries=3', "php {$base}" . DIRECTORY_SEPARATOR . 'artisan'));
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
