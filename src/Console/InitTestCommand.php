<?php

namespace Exceedone\Exment\Console;

use Illuminate\Console\Command;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Database\Seeder;

class InitTestCommand extends Command
{
    use CommandTrait;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'exment:inittest {--yes} {--system-tables-column : the system tables as a new 8.0 site makes them (typed columns on MySQL / MariaDB); the test data stays JSON}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Initialize environment for test.';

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
     * @return int|void
     */
    public function handle()
    {
        if (!boolval($this->option('yes')) && !$this->confirm('Really initialize environment? All reset this environment.')) {
            return;
        }

        $this->call('cache:clear');

        // the tables of the test data keep the JSON copy (as the tests were written), unless EXMENT_STORAGE_PHYSICAL_ONLY
        // is set or EXMENT_TEST_FORCE_PHYSICAL_ONLY makes every table physical only (PhysicalOnlyDefault)
        \Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::keepCopyInTests();

        $this->call('migrate:reset');

        System::clearCache();
        // the test data and the tests are written for JSON tables: not the 8.0 defaults of a new site
        // (StorageDefaults; the tests of the typed columns choose the storage themselves).
        // --system-tables-column: the install writes the defaults, so the system tables are made as a new 8.0 site
        // makes them (typed columns); then the new tables are JSON again, so the test data stays JSON
        $systemTablesColumn = boolval($this->option('system-tables-column'));
        \Exceedone\Exment\Services\Storage\StorageDefaults::$skip = !$systemTablesColumn;
        try {
            $this->call('exment:install');
        } finally {
            \Exceedone\Exment\Services\Storage\StorageDefaults::$skip = false;
        }
        if ($systemTablesColumn) {
            System::clearCache();
            System::storage_new_table_mode(\Exceedone\Exment\Services\Storage\NewTableStorage::MODE_JSON);
            System::clearCache();
            System::clearRequestSession();
        } else {
            \Exceedone\Exment\Services\Storage\StorageDefaults::forgetForTests();
        }

        System::clearCache();

        $this->call('db:seed', ['--class' => Seeder\TestDataSeeder::class]);
        $this->call('db:seed', ['--class' => Seeder\WorkflowTestDataSeeder::class]);
        return 0;
    }
}
