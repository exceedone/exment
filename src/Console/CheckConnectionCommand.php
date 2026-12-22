<?php

namespace Exceedone\Exment\Console;

use ExmentAdminCore\Admin\Console\InstallCommand as AdminInstallCommand;

class CheckConnectionCommand extends AdminInstallCommand
{
    use CommandTrait;

    /**
     * The console command name.
     *
     * @var string
     */
    protected $signature = 'exment:check-connection';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check the connection of the database: exit code 0 when connected, 1 when not.';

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
     * Execute the console command: "Connected" and 0 (success) when the database is connected,
     * "Not Connected" and 1 (failure) when not, as other commands (before 7.3.13 / 8.0.0 it was
     * the other way around).
     *
     * @return int
     */
    public function handle()
    {
        // a driver Exment does not use (sqlite: the .env of a new Laravel project): say what to set
        if (!\ExmentDB::isExmentConnection()) {
            $this->error('Not Connected: the database "' . strval(config('database.default')) . '" (driver ' . (\ExmentDB::configuredDriver() ?? 'unknown')
                . ') is not one Exment uses (' . implode(', ', \Exceedone\Exment\Facades\ExmentDBFacade::DRIVERS) . '). Set DB_CONNECTION and the other DB_ settings in .env.');
            return self::FAILURE;
        }
        if (\ExmentDB::canConnection()) {
            $this->line('Connected');
            return self::SUCCESS;
        }
        $this->error('Not Connected');
        return self::FAILURE;
    }
}
