<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\StorageJobProgress;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ISS00064 (2026-12-10): no conversion job was ever put on the queue. The job had a static method queue(int $tableId,
 * ...), and Laravel's dispatcher calls $job->queue($queue, $job) on a job that has a method of that name: a
 * TypeError, the jobs table stayed empty, the page stayed JSON. Queue::fake() and the sync driver never call it,
 * so this test goes through the real database queue: one row on the storage queue, a worker runs it.
 * Not transactional (the worker and the jobs table); it removes what it adds.
 */
class StorageJobDatabaseQueueTest extends FeatureTestBase
{
    /** @var bool whether this test made the jobs table */
    private $madeJobsTable = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        if (!Schema::hasTable('jobs')) {
            Schema::create('jobs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
            $this->madeJobsTable = true;
        }
        config(['queue.default' => 'database', 'queue.connections.database.table' => 'jobs', 'queue.connections.database.queue' => 'default']);
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
    }

    protected function tearDown(): void
    {
        DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->delete();
        if ($this->madeJobsTable) {
            Schema::dropIfExists('jobs');
        }
        parent::tearDown();
    }

    public function testAStepIsPutOnTheStorageQueueAndAWorkerRunsIt(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $id = (int)$table->id;
        $generation = 987650 + random_int(0, 9); // not the table's: the worker finds the job stale and does nothing
        Cache::forget('exment_storage_job_progress_' . $id);
        (new \Illuminate\Bus\UniqueLock(app(\Illuminate\Contracts\Cache\Repository::class)))
            ->release(new StorageConversionJob($id, StorageConversionJob::OP_VERIFY, $generation, true));
        DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->delete();

        StorageConversionJob::enqueue($id, StorageConversionJob::OP_VERIFY, $generation, true);

        $rows = DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->get();
        $this->assertCount(1, $rows, 'one job in the jobs table');
        $this->assertSame('exment-storage', $rows[0]->queue ?? null, 'on the storage queue');
        $this->assertTrue(StorageJobProgress::jobOnQueue());
        // late, with the job on the queue: no worker reads the storage queue
        $this->assertSame(StorageJobProgress::HINT_WAITING_WORKER, StorageJobProgress::status($id, time() + 5 * 60)['hint'] ?? null);

        // a worker of the storage queue takes it and runs it
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'exment-storage', '--once' => true, '--sleep' => 0]);
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->count(), 'the worker took the job and finished it');
        $this->assertNull(StorageJobProgress::status($id), 'the step finished');

        // a step the page follows whose job is not on the queue: "not queued", and it can be queued again
        StorageJobProgress::queued($id, StorageConversionJob::OP_VERIFY);
        $this->assertFalse(StorageJobProgress::jobOnQueue());
        $this->assertSame(StorageJobProgress::HINT_NOT_QUEUED, StorageJobProgress::status($id, time() + 5 * 60)['hint'] ?? null);
        Cache::forget('exment_storage_job_progress_' . $id);
    }
}
