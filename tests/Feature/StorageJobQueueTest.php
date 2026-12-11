<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Jobs\StorageColumnDropJob;
use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\StorageConversionStatus;
use Exceedone\Exment\Services\Storage\StorageJobProgress;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/**
 * ISS00064 (tester findings): the conversion jobs have their own queue (they waited 69 s behind thousands of
 * notification jobs on the default queue), the page follows the queued step (waiting for a worker, running, no
 * progress) and offers to queue a stalled step again (a worker restarted in the middle of a job leaves it
 * reserved until retry_after), and a state says "...ing" only while its work runs. No DDL.
 */
class StorageJobQueueTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    private function table(): CustomTable
    {
        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
    }

    private function forget(int $tableId): void
    {
        Cache::forget('exment_storage_job_progress_' . $tableId);
    }

    public function testTheStorageJobsHaveTheirOwnQueue(): void
    {
        $this->assertSame('exment-storage', (new StorageConversionJob(1, StorageConversionJob::OP_PROVISION, 0, true))->queue);
        $this->assertSame('exment-storage', (new StorageColumnDropJob(1, 'abc', 0))->queue);
        $this->assertSame('exment-storage,default', StorageJobProgress::workerQueues());

        config(['exment.storage_queue' => 'conv']);
        $this->assertSame('conv', (new StorageConversionJob(1, StorageConversionJob::OP_BACKFILL, 0, true))->queue);
        $this->assertSame('conv', (new StorageColumnDropJob(1, 'abc', 0))->queue);
        $this->assertSame('conv,default', StorageJobProgress::workerQueues());

        // empty: the default queue of the connection, as before
        config(['exment.storage_queue' => '']);
        $this->assertNull((new StorageConversionJob(1, StorageConversionJob::OP_VERIFY, 0, true))->queue);
        $this->assertSame('default', StorageJobProgress::workerQueues());
    }

    public function testAQueuedStepGoesOnTheStorageQueueAndThePageFollowsIt(): void
    {
        // a driver whose jobs cannot be looked at: a late step is "waiting for a worker" (the database driver: see
        // StorageJobDatabaseQueueTest)
        config(['queue.default' => 'sync']);
        Queue::fake();
        $id = (int)$this->table()->id;
        $this->forget($id);
        StorageConversionJob::enqueue($id, StorageConversionJob::OP_PROVISION, 987654, true);
        Queue::assertPushedOn('exment-storage', StorageConversionJob::class);

        $now = time();
        $status = StorageJobProgress::status($id, $now);
        $this->assertSame(['provision', 'queued', null], [$status['step'] ?? null, $status['phase'] ?? null, $status === null ? 'x' : $status['hint']]);
        // no worker took it for the wait (5 minutes by default): the page says to run one for the queue
        $this->assertSame(StorageJobProgress::HINT_WAITING_WORKER, StorageJobProgress::status($id, $now + 5 * 60)['hint'] ?? null);

        // a worker took it: running, and no progress for the wait is "stalled"
        StorageJobProgress::started($id, 'provision');
        $running = StorageJobProgress::status($id);
        $this->assertSame(['running', null], [$running['phase'] ?? null, $running === null ? 'x' : $running['hint']]);
        $this->assertSame(StorageJobProgress::HINT_STALLED, StorageJobProgress::status($id, time() + 5 * 60)['hint'] ?? null);

        // finished: nothing to show
        StorageJobProgress::finished($id, 'provision');
        $this->assertNull(StorageJobProgress::status($id));

        // a next part queued from inside the job (with a delay) is what the page follows; the end of the job leaves it
        StorageJobProgress::started($id, 'backfill');
        StorageConversionJob::enqueue($id, StorageConversionJob::OP_BACKFILL, 987654, true, 60);
        StorageJobProgress::finished($id, 'backfill');
        $this->assertSame('queued', StorageJobProgress::status($id)['phase'] ?? null);
        $delayed = StorageJobProgress::status($id);
        $this->assertNotNull($delayed);
        $this->assertNull($delayed['hint'], 'a delayed part is not late before its time');
    }

    /** "Queue the job again" only for a step without progress; it puts the same step on the storage queue. */
    public function testRequeueOnlyAStalledStep(): void
    {
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        Queue::fake();
        $table = $this->table();
        $id = (int)$table->id;
        $this->forget($id);

        StorageJobProgress::queued($id, 'provision');
        StorageJobProgress::started($id, 'provision');
        $this->post(admin_url("storage_conversion/{$id}/requeue"))->assertRedirect(admin_url('storage_conversion/' . $id));
        Queue::assertNothingPushed();
        $this->assertStringContainsString(exmtrans('storage_conversion.message_requeue_nothing'), strval(session('toastr')->get('message')[0] ?? ''));

        // a uniqueness lock left by another test with the same step and generation (a cache kept between tests) is not this test's
        (new \Illuminate\Bus\UniqueLock(app(\Illuminate\Contracts\Cache\Repository::class)))
            ->release(new StorageConversionJob($id, StorageConversionJob::OP_PROVISION, \Exceedone\Exment\Services\Storage\TableStorage::fresh($table)->generation(), true));
        // the job started 10 minutes ago and nothing moved since (the worker was restarted)
        Cache::put('exment_storage_job_progress_' . $id, ['step' => 'provision', 'queued_at' => time() - 700, 'started_at' => time() - 600, 'finished_at' => null], 3600);
        $this->post(admin_url("storage_conversion/{$id}/requeue"))->assertRedirect(admin_url('storage_conversion/' . $id));
        Queue::assertPushedOn('exment-storage', StorageConversionJob::class, function (StorageConversionJob $job) use ($id) {
            return $job->tableId === $id && $job->operation === StorageConversionJob::OP_PROVISION;
        });
        $this->assertSame('queued', StorageJobProgress::status($id)['phase'] ?? null);
    }

    /** @param array<string, mixed> $status */
    private function render(string $state, array $status = []): string
    {
        $table = $this->table();
        return view('exment::storage-conversion.show', [
            'execution' => ['available' => true, 'missing' => [], 'driver' => 'mysql', 'installed' => true, 'queue_inline' => false, 'worker_queues' => 'exment-storage,default'],
            'table' => $table,
            'status' => $status + [
                'provision_complete' => false,
                'storage' => ['mode' => 'json', 'state' => $state, 'generation' => 1],
                'preflight' => ['eligible' => true, 'blockers' => [], 'warnings' => [], 'dependencies' => [], 'plan_error' => null],
                'plan' => null,
                'runs' => [],
                'l5_report' => null,
                'transitions' => [],
            ],
            'attestationCodes' => DrainAttestation::REQUIRED,
            'actionBase' => admin_url('storage_conversion/' . $table->id),
        ])->render();
    }

    public function testThePageSaysPreparingUntilEveryColumnIsThere(): void
    {
        $html = $this->render('provisioning', ['job' => ['step' => 'provision', 'phase' => 'running', 'since' => time(), 'minutes' => 5, 'hint' => null]]);
        $this->assertStringContainsString('sc-state">' . e(exmtrans('storage_conversion.state_provisioning')) . '<', $html, 'not "prepared" while the columns are added');
        $this->assertStringContainsString(e(exmtrans('storage_conversion.provisioning_help')), $html);
        $this->assertStringNotContainsString('/dualwrite"', $html, 'dual-write is offered only once prepared');
        $this->assertStringNotContainsString('/provision"', $html, 'not queued twice while it runs');
        $this->assertStringNotContainsString('/deprovision"', $html, 'not undone while it runs');
        $this->assertStringContainsString('sc-job-running', $html);

        // stalled: queue it again, or undo it
        $html = $this->render('provisioning', ['job' => ['step' => 'provision', 'phase' => 'running', 'since' => time() - 600, 'minutes' => 5, 'hint' => 'stalled']]);
        $this->assertStringContainsString('/requeue"', $html);
        $this->assertStringContainsString('/deprovision"', $html);

        // prepared: the next step
        $html = $this->render('provisioned', ['provision_complete' => true]);
        $this->assertStringContainsString('sc-state">' . e(exmtrans('storage_conversion.state_provisioned')) . '<', $html);
        $this->assertStringContainsString('/dualwrite"', $html);
    }

    public function testThePageTellsToRunAWorkerForTheStorageQueue(): void
    {
        $html = $this->render('json', ['job' => ['step' => 'provision', 'phase' => 'queued', 'since' => time() - 600, 'minutes' => 5, 'hint' => 'waiting_worker']]);
        $this->assertStringContainsString('sc-job-hint-waiting', $html);
        $this->assertStringContainsString('php artisan queue:work --queue=exment-storage,default', $html);
        // and always, below the page, while the queue is not sync
        $this->assertStringContainsString('sc-worker-queue', $html);
    }

    /** A state whose queued work is done says so; the stored state moves only on the next action. */
    public function testDisplayStateOfFinishedWork(): void
    {
        $running = ['status' => 'running', 'pending' => 0, 'result' => null];
        $completed = ['status' => 'completed', 'pending' => 0, 'result' => null];
        $this->assertSame('backfilling', StorageConversionStatus::displayState('backfilling', ['backfill' => $running]));
        $this->assertSame('backfilling', StorageConversionStatus::displayState('backfilling', ['backfill' => ['pending' => 3] + $completed]));
        $this->assertSame('backfilled', StorageConversionStatus::displayState('backfilling', ['backfill' => $completed]));
        $this->assertSame('verifying', StorageConversionStatus::displayState('verifying', ['verify' => $running]));
        $this->assertSame('verifying', StorageConversionStatus::displayState('verifying', ['verify' => ['result' => 'failed'] + $completed]));
        $this->assertSame('verified', StorageConversionStatus::displayState('verifying', ['verify' => ['result' => 'passed'] + $completed]));
        $this->assertSame('provisioning', StorageConversionStatus::displayState('provisioning', []));
        foreach (['provisioning', 'backfilled', 'verified'] as $state) {
            $this->assertNotSame('storage_conversion.state_' . $state, exmtrans('storage_conversion.state_' . $state), "text of $state");
        }
    }
}
