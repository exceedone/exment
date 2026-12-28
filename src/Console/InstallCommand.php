<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\Installer\InstalledState;
use Exceedone\Exment\Services\Installer\ShippedAppKey;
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
        $this->renewAppKey();

        $this->publishStaticFiles();

        $this->createExmentBootstrapFile();

        $this->initDatabase();

        $this->initAdminDirectory();

        // installed: the web installer is closed from now on, even while the database is down
        if (hasTable(\Exceedone\Exment\Enums\SystemTableName::SYSTEM)) {
            \Exceedone\Exment\Services\Installer\InstalledState::markInstalled();
        }

        //$this->call('passport:keys');
        return 0;
    }

    /**
     * A new site (not installed, no table "systems" yet) whose APP_KEY is empty or the one of a
     * download zip: a key of its own, before anything is encrypted with it, as the install screen
     * does (key:generate). --force: also on a site whose APP_ENV is production, where key:generate
     * would otherwise ask. An installed site is never changed here.
     */
    protected function renewAppKey(): void
    {
        if (!ShippedAppKey::needsNew(strval(config('app.key'))) || $this->installedAlready()) {
            return;
        }
        $this->call('key:generate', ['--force' => true]);

        // the rest of the install uses the new key (key:generate sets config app.key too)
        app()->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('encrypter');
    }

    /**
     * Installed, or the table "systems" is there (asked to the database itself). Unknown: taken
     * as installed.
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
     * Create tables and seed it.
     *
     * @return void
     */
    public function initDatabase()
    {
        $this->call('migrate');

        $this->call('db:seed', ['--class' => \Exceedone\Exment\Database\Seeder\InstallSeeder::class]);
    }
}
