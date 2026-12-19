<?php

namespace Exceedone\Exment\Tests;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Contracts\Console\Kernel;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Middleware\Morph;

trait ExmentTestTrait
{
    use DatabaseMigrations;

    /**
     * @var bool $databaseSetup
     */
    public static $databaseSetup = false;

    /**
     * Boots the application.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../../../../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        // the tables the tests create in typed columns keep the JSON copy (as the tests were written), unless
        // EXMENT_STORAGE_PHYSICAL_ONLY is set or EXMENT_TEST_FORCE_PHYSICAL_ONLY makes every table physical only
        \Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::keepCopyInTests();

        return $app;
    }

    /**
     * @return void
     */
    protected function setUpExment()
    {
        \App::setLocale('en');
    }

    /**
     * Define hooks to migrate the database before and after each test.
     *
     * @return void
     */
    public function runDatabaseMigrations()
    {
        if (!\App::environment('local', 'testing')) {
            return;
        }

        if (!static::$databaseSetup) {
            $this->dropAllTables();
            // the tests are written for JSON tables (as exment:inittest)
            \Exceedone\Exment\Services\Storage\StorageDefaults::$skip = true;
            try {
                \Artisan::call('migrate');

                System::clearRequestSession();
                Morph::defineMorphMap();

                \Artisan::call('exment:install');
            } finally {
                \Exceedone\Exment\Services\Storage\StorageDefaults::$skip = false;
            }
            \Exceedone\Exment\Services\Storage\StorageDefaults::forgetForTests();

            static::$databaseSetup = true;

            // $this->beforeApplicationDestroyed(function () {
            //     \Artisan::call('migrate:reset');
            //     $tables = \DB::connection()->getDoctrineSchemaManager()->listTableNames();
            //     foreach($tables as $table_name){
            //         \Schema::dropIfExists($table_name);
            //     }
            // });
        }
    }

    /**
     * @return void
     */
    protected function dropAllTables()
    {
        \Artisan::call('migrate:reset');
        $tables = \DB::select('SHOW TABLES');
        $tableKey = array_key_first((array) $tables[0]);
        foreach ($tables as $table) {
            $tableName = $table->$tableKey;
            \Schema::dropIfExists($tableName);
        }
    }
}
