<?php

namespace Exceedone\Exment\Tests;

use Exceedone\Exment\Services\UploadCleanup;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;

/**
 * For a test in a transaction that is rolled back (DatabaseTransactions): what waits for the
 * commit of a save (a file deleted from the disk) runs as in a request. The testing manager of
 * Laravel takes the transaction of the test for the wrapper.
 */
trait RunsAfterCommit
{
    /** Call it in setUp(), after parent::setUp(). */
    protected function runAfterCommit(): void
    {
        $connection = DB::connection();
        $manager = new DatabaseTransactionsManager([$connection->getName()]);
        $manager->begin($connection->getName(), $connection->transactionLevel());
        $connection->setTransactionManager($manager);
        // DB::afterCommit() asks the connection, the queue asks the container
        $this->app->instance('db.transactions', $manager);

        UploadCleanup::$outerLevel = $connection->transactionLevel();
        $this->beforeApplicationDestroyed(function () {
            UploadCleanup::$outerLevel = 0;
        });
    }
}
