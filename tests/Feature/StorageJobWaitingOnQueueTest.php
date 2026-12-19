<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\StorageJobProgress;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 207 (2026-12-18): the worker stopped, "prepare the typed columns" pressed: the page said nothing of the job that
 * waited in the jobs table, and the button could be pressed again. A job of the table that no worker took is read
 * from the jobs table (database driver) when the cache says nothing: "waiting in the queue", after the wait "no
 * worker", the button disabled and a second post refused. Not transactional (the jobs table); it removes what it adds.
 */
class StorageJobWaitingOnQueueTest extends FeatureTestBase
{
    /** @var bool whether this test made the jobs table */
    private $madeJobsTable = false;

    protected function setUp(): void
    {
        parent::setUp();
        // EXMENT_TEST_FORCE_PHYSICAL_ONLY makes every table physical only and the conversion available: this file tests
        // the conversion of a JSON table
        if (\Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forcedForTests()) {
            $this->markTestSkipped('every table is physical only (EXMENT_TEST_FORCE_PHYSICAL_ONLY)');
        }
        $this->initAllTest();
        if (!TableStorage::installed()) {
            $this->markTestSkipped('storage columns are not installed');
        }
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
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    protected function tearDown(): void
    {
        DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->delete();
        Cache::forget('exment_storage_job_progress_' . (int)CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT)->id);
        if ($this->madeJobsTable) {
            Schema::dropIfExists('jobs');
        }
        parent::tearDown();
    }

    public function testAJobThatWaitsIsShownAndNotRegisteredTwice(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $id = (int)$table->id;
        $this->assertTrue(TableStorage::fresh($table)->isJson());
        // a generation that is not the table's: a worker would find the job stale and do nothing
        $generation = 987660 + random_int(0, 9);
        DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->delete();
        (new \Illuminate\Bus\UniqueLock(app(\Illuminate\Contracts\Cache\Repository::class)))
            ->release(new StorageConversionJob($id, StorageConversionJob::OP_PROVISION, $generation, true));
        StorageConversionJob::enqueue($id, StorageConversionJob::OP_PROVISION, $generation, true);
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->count());

        // the cache says nothing: the jobs table tells that it waits, and after the wait that no worker takes it
        Cache::forget('exment_storage_job_progress_' . $id);
        $status = StorageJobProgress::status($id);
        $this->assertSame(['provision', 'queued', null], [$status['step'] ?? null, $status['phase'] ?? null, $status === null ? 'x' : $status['hint']]);
        $late = StorageJobProgress::status($id, time() + StorageJobProgress::waitMinutes() * 60);
        $this->assertSame(StorageJobProgress::HINT_WAITING_WORKER, $late['hint'] ?? null);

        // the page: waiting in the queue, the button disabled
        $html = strval($this->get(admin_url('storage_conversion/' . $id))->assertStatus(200)->getContent());
        $this->assertStringContainsString('sc-job-queued', $html);
        $this->assertMatchesRegularExpression('#/provision"[^>]*>\s*<input[^>]*>\s*<button[^>]*disabled#', $html);

        // a second post is refused: still one job
        $this->post(admin_url("storage_conversion/{$id}/provision"))->assertRedirect(admin_url('storage_conversion/' . $id));
        $message = strval(session('toastr')->get('message')[0] ?? '');
        $this->assertStringContainsString(strval(exmtrans('storage_conversion.job_already_queued')), $message);
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%StorageConversionJob%')->count());
        $this->assertTrue(TableStorage::fresh($table)->isJson());
    }
}
