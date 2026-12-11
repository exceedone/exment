<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\StorageJobProgress;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\UnavailableConversion;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ISS00064 (tester findings, MariaDB): a worker restarted while it ran a conversion step left the job reserved in the
 * jobs table (reserved_at set, attempts 1) until retry_after (900 s). The page said "no worker takes the job" and
 * offered no "queue the job again". The page now reads the jobs table (database driver): a job taken and not moving
 * for the wait is "the worker most likely stopped", with the button, in every state; queuing it again deletes the
 * stuck row, and the old delivery, if it wakes up, stops without doing anything.
 * The state of a worker killed in the middle is made here directly: a row of the jobs table with reserved_at in the past.
 * Not transactional (the jobs table may be created here); it removes what it adds.
 */
class StorageJobReservedStaleTest extends FeatureTestBase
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
        config(['queue.default' => 'database', 'queue.connections.database.table' => 'jobs', 'queue.connections.database.queue' => 'default',
            'queue.connections.database.driver' => 'database']);
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    protected function tearDown(): void
    {
        DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->delete();
        $id = (int)$this->table()->id;
        Cache::forget('exment_storage_job_progress_' . $id);
        // the uniqueness locks of the jobs queued here: not left for the next tests
        $generation = TableStorage::fresh($this->table())->generation();
        foreach ([StorageConversionJob::OP_PROVISION, StorageConversionJob::OP_BACKFILL] as $step) {
            (new \Illuminate\Bus\UniqueLock(app(\Illuminate\Contracts\Cache\Repository::class)))
                ->release(new StorageConversionJob($id, $step, $generation, true));
        }
        if ($this->madeJobsTable) {
            Schema::dropIfExists('jobs');
        }
        parent::tearDown();
    }

    private function table(): CustomTable
    {
        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
    }

    /**
     * Queue a step on the database queue, then make it what a worker stopped in the middle leaves: taken
     * $secondsAgo seconds ago, attempts 1, not available. Returns the delivery token the job carries.
     */
    private function reservedJob(string $step, int $secondsAgo, ?int $generation = null): string
    {
        $table = $this->table();
        $id = (int)$table->id;
        $generation = $generation ?? TableStorage::fresh($table)->generation();
        Cache::forget('exment_storage_job_progress_' . $id);
        DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->delete();
        (new \Illuminate\Bus\UniqueLock(app(\Illuminate\Contracts\Cache\Repository::class)))
            ->release(new StorageConversionJob($id, $step, $generation, true));
        StorageConversionJob::enqueue($id, $step, $generation, true);
        $rows = DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->get();
        $this->assertCount(1, $rows, 'the step is on the jobs table');
        $taken = time() - $secondsAgo;
        DB::table('jobs')->where('id', $rows[0]->id)->update(['reserved_at' => $taken, 'attempts' => 1, 'available_at' => $taken]);
        $progress = StorageJobProgress::get($id);
        $this->assertNotNull($progress);
        $this->assertNotNull($progress['delivery'], 'the job carries a delivery token');
        return (string)$progress['delivery'];
    }

    /** @param array<string, mixed>|null $job */
    private function render(string $state, ?array $job): string
    {
        $table = $this->table();
        return view('exment::storage-conversion.show', [
            'execution' => ['available' => true, 'missing' => [], 'driver' => 'mysql', 'installed' => true, 'queue_inline' => false, 'worker_queues' => 'exment-storage,default'],
            'table' => $table,
            'status' => [
                'provision_complete' => false,
                'storage' => ['mode' => 'json', 'state' => $state, 'generation' => 1],
                'preflight' => ['eligible' => true, 'blockers' => [], 'warnings' => [], 'dependencies' => [], 'plan_error' => null],
                'plan' => null,
                'runs' => [],
                'l5_report' => null,
                'transitions' => [],
                'job' => $job,
            ],
            'attestationCodes' => DrainAttestation::REQUIRED,
            'actionBase' => admin_url('storage_conversion/' . $table->id),
        ])->render();
    }

    private function transitionCount(int $tableId): int
    {
        return Schema::hasTable('custom_table_storage_transitions')
            ? DB::table('custom_table_storage_transitions')->where('custom_table_id', $tableId)->count() : 0;
    }

    /** (b) the job was taken and is stuck: not "no worker takes the job"; the requeue button, in JSON (before prepare) */
    public function testAJobTakenAndStuckIsTheWorkerStoppedWithTheButton(): void
    {
        $id = (int)$this->table()->id;
        $this->reservedJob(StorageConversionJob::OP_PROVISION, 9 * 60);

        $status = StorageJobProgress::status($id);
        $this->assertNotNull($status);
        $this->assertSame(StorageJobProgress::HINT_RESERVED_STALE, $status['hint'], 'not "waiting for a worker": a worker took it');
        $this->assertSame(['provision', 'running'], [$status['step'], $status['phase']]);
        $this->assertArrayHasKey('job_id', $status);

        $html = $this->render('json', $status);
        $this->assertStringContainsString('sc-job-hint-reserved-stale', $html);
        $this->assertStringContainsString(e(exmtrans('storage_conversion.job_hint_reserved_stale')), $html);
        $ja = trans('exment::exment.storage_conversion.job_hint_reserved_stale', [], 'ja');
        $this->assertIsString($ja);
        $this->assertStringContainsString('ワーカーが途中で止まった見こみです', $ja);
        $this->assertStringContainsString('/requeue"', $html, 'the button is offered');
        $this->assertStringContainsString(e(exmtrans('storage_conversion.action_requeue')), $html);
        $this->assertStringNotContainsString('sc-job-hint-waiting', $html);

        // the cache of the page lost (a flush, another store of the worker): the jobs table alone still tells
        Cache::forget('exment_storage_job_progress_' . $id);
        $this->assertSame(StorageJobProgress::HINT_RESERVED_STALE, StorageJobProgress::status($id)['hint'] ?? null);
    }

    /** (a) provisioning, and a later step: the same hint and button (provisioning also offers to undo) */
    public function testProvisioningAndLaterStepsShowTheSame(): void
    {
        $id = (int)$this->table()->id;
        $this->reservedJob(StorageConversionJob::OP_PROVISION, 6 * 60);
        // the worker had started it (the cache says so) and was restarted in the middle
        StorageJobProgress::started($id, StorageConversionJob::OP_PROVISION);
        $status = StorageJobProgress::status($id);
        $this->assertSame(StorageJobProgress::HINT_RESERVED_STALE, $status['hint'] ?? null);
        $html = $this->render('provisioning', $status);
        $this->assertStringContainsString('sc-job-hint-reserved-stale', $html);
        $this->assertStringContainsString('/requeue"', $html);
        $this->assertStringContainsString('/deprovision"', $html, 'a stopped provision can be undone');

        $this->reservedJob(StorageConversionJob::OP_BACKFILL, 6 * 60);
        $status = StorageJobProgress::status($id);
        $this->assertSame(['backfill', StorageJobProgress::HINT_RESERVED_STALE], [$status['step'] ?? null, $status['hint'] ?? null]);
        $html = $this->render('backfilling', $status);
        $this->assertStringContainsString('sc-job-hint-reserved-stale', $html);
        $this->assertStringContainsString('/requeue"', $html);
    }

    /** Taken a short while ago: it runs (no hint); a sign of life of the job (a batch) keeps it from being called stopped. */
    public function testATakenJobThatMovesIsNotCalledStopped(): void
    {
        $id = (int)$this->table()->id;
        $this->reservedJob(StorageConversionJob::OP_PROVISION, 30);
        $status = StorageJobProgress::status($id);
        $this->assertSame(['running', null], [$status['phase'] ?? null, $status === null ? 'x' : $status['hint']], 'taken: running, not "waiting for a worker"');
        $later = StorageJobProgress::status($id, time() + 4 * 60);
        $this->assertSame(['running', null], [$later['phase'] ?? null, $later === null ? 'x' : $later['hint']]);

        $this->reservedJob(StorageConversionJob::OP_BACKFILL, 10 * 60);
        $delivery = (string)(StorageJobProgress::get($id)['delivery'] ?? '');
        StorageJobProgress::started($id, StorageConversionJob::OP_BACKFILL, $delivery);
        StorageJobProgress::beat($id, $delivery);
        $moving = StorageJobProgress::status($id);
        $this->assertNotNull($moving);
        $this->assertNull($moving['hint'], 'a batch a moment ago: it moves');
    }

    /**
     * "Queue the job again": the stuck row is deleted, one new job waits, the page follows it; the old delivery, if it
     * wakes up (picked up again after retry_after, or a paused process that goes on), stops without doing anything.
     */
    public function testRequeueReplacesTheStuckJobAndTheOldDeliveryStops(): void
    {
        $table = $this->table();
        $id = (int)$table->id;
        $generation = TableStorage::fresh($table)->generation();
        $old = $this->reservedJob(StorageConversionJob::OP_PROVISION, 9 * 60, $generation);
        $stuck = (int)DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->value('id');

        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        $this->post(admin_url("storage_conversion/{$id}/requeue"))->assertRedirect(admin_url('storage_conversion/' . $id));
        $this->assertSame(exmtrans('storage_conversion.message_queued'), strval(session('toastr')->get('message')[0] ?? ''));

        $this->assertSame(0, DB::table('jobs')->where('id', $stuck)->count(), 'the stuck row is deleted (not delivered again after retry_after)');
        $rows = StorageJobProgress::queueRows($id);
        $this->assertNotNull($rows);
        $this->assertCount(1, $rows, 'one new job');
        $this->assertNull($rows[0]['reserved_at'], 'waiting for a worker');
        $this->assertSame('provision', $rows[0]['operation']);
        $new = (string)(StorageJobProgress::get($id)['delivery'] ?? '');
        $this->assertNotSame('', $new);
        $this->assertNotSame($old, $new, 'a new delivery token');
        $this->assertSame($new, $rows[0]['delivery']);
        $status = StorageJobProgress::status($id);
        $this->assertSame(['queued', null], [$status['phase'] ?? null, $status === null ? 'x' : $status['hint']], 'the hint is gone');

        // the old delivery wakes up. Were it to run, it would refuse (conversion not available here) and keep a failure
        // in the history of the table: it must stop before that, and leave the page's entry alone
        $this->app->instance(ConversionAvailability::class, new UnavailableConversion());
        $this->assertTrue(StorageJobProgress::isSuperseded($id, $old));
        $before = $this->transitionCount($id);
        $progress = StorageJobProgress::get($id);
        (new StorageConversionJob($id, StorageConversionJob::OP_PROVISION, $generation, true, $old))->handle();
        $this->assertSame($before, $this->transitionCount($id), 'no failure, no transition: nothing done');
        $this->assertSame($progress, StorageJobProgress::get($id), 'the page still follows the new job (not started, not finished by the old one)');
        $this->assertSame($rows, StorageJobProgress::queueRows($id), 'the new job is untouched');

        // the new delivery is not stopped
        $this->assertFalse(StorageJobProgress::isSuperseded($id, $new));
        // a job without a token (queued before tokens, or run directly) is never stopped by this check
        $this->assertFalse(StorageJobProgress::isSuperseded($id, null));
    }

    /** No hint and nothing to queue again while the job runs normally; the button refuses then. */
    public function testRequeueRefusesWhileTheJobRuns(): void
    {
        $id = (int)$this->table()->id;
        $this->reservedJob(StorageConversionJob::OP_PROVISION, 30);
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        $this->post(admin_url("storage_conversion/{$id}/requeue"))->assertRedirect(admin_url('storage_conversion/' . $id));
        $this->assertStringContainsString(exmtrans('storage_conversion.message_requeue_nothing'), strval(session('toastr')->get('message')[0] ?? ''));
        $this->assertCount(1, StorageJobProgress::queueRows($id) ?? [], 'the running job is left alone');
    }

    /** The other hints stay: queued and not taken is "waiting for a worker"; no row is "not queued". */
    public function testWaitingForAWorkerAndNotQueuedStay(): void
    {
        $id = (int)$this->table()->id;
        $this->reservedJob(StorageConversionJob::OP_PROVISION, 0);
        DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->update(['reserved_at' => null, 'attempts' => 0]);
        $this->assertSame(StorageJobProgress::HINT_WAITING_WORKER, StorageJobProgress::status($id, time() + 5 * 60)['hint'] ?? null);

        DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->delete();
        $this->assertSame(StorageJobProgress::HINT_NOT_QUEUED, StorageJobProgress::status($id, time() + 5 * 60)['hint'] ?? null);
    }

    /** redis, sqs, sync...: the jobs cannot be looked into; the page follows the cache as before. */
    public function testOtherDriversFallBackToTheCache(): void
    {
        $id = (int)$this->table()->id;
        $this->reservedJob(StorageConversionJob::OP_PROVISION, 9 * 60);
        config(['queue.connections.redis' => ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default'], 'queue.default' => 'redis']);
        $this->assertNull(StorageJobProgress::queueRows($id));
        $this->assertNull(StorageJobProgress::jobOnQueue());
        $this->assertSame(StorageJobProgress::HINT_WAITING_WORKER, StorageJobProgress::status($id, time() + 5 * 60)['hint'] ?? null);
        StorageJobProgress::started($id, StorageConversionJob::OP_PROVISION);
        $this->assertSame(StorageJobProgress::HINT_STALLED, StorageJobProgress::status($id, time() + 5 * 60)['hint'] ?? null);
        config(['queue.default' => 'database']);
    }
}
