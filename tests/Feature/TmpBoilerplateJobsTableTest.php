<?php

namespace Exceedone\Exment\Tests\Feature;

use Illuminate\Support\Facades\Schema;

/**
 * Temporary (not to be merged): the migration of exment-boilerplate makes the tables of the
 * database queue.
 */
class TmpBoilerplateJobsTableTest extends FeatureTestBase
{
    public function testTheTablesOfTheDatabaseQueueAreMade(): void
    {
        $this->assertTrue(Schema::hasTable('jobs'));
        $this->assertTrue(Schema::hasTable('job_batches'));
        $this->assertTrue(Schema::hasTable('failed_jobs'));
        $this->assertTrue(Schema::hasColumns('jobs', ['id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at']));
    }
}
