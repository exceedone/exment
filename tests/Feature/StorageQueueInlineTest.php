<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\StorageJobProgress;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * The backfill and the verification go on through the queue, a part at a time: on QUEUE_CONNECTION=sync the
 * job runs inside the request and dispatches the next part from inside itself, so the whole table is one
 * HTTP request. The action is refused before anything changes, and the page says so (ISS00064 H-09).
 */
class StorageQueueInlineTest extends FeatureTestBase
{
    use DatabaseTransactions;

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
        $this->app->instance(ConversionAvailability::class, new class () implements ConversionAvailability {
            public function isAvailable(): bool
            {
                return true;
            }

            public function missing(): array
            {
                return [];
            }
        });
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    private function table(): CustomTable
    {
        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
    }

    public function testBackfillAndVerifyAreRefusedOnTheSyncQueueBeforeAnythingChanges(): void
    {
        config(['queue.default' => 'sync']);
        Queue::fake();
        $table = $this->table();
        foreach (['backfill', 'verify'] as $action) {
            $this->post(admin_url("storage_conversion/{$table->id}/$action"))->assertRedirect(admin_url('storage_conversion/' . $table->id));
        }
        Queue::assertNothingPushed();
        $this->assertTrue(TableStorage::fresh($table)->isJson(), 'the table did not move');
        $this->assertSame(0, DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->count());
        $this->assertSame(0, DB::table('custom_table_storage_runs')->where('custom_table_id', $table->id)->count());
    }

    public function testAQueueWithAWorkerIsNotRefused(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $table = $this->table();
        $this->post(admin_url("storage_conversion/{$table->id}/provision"))->assertRedirect();
        Queue::assertPushed(StorageConversionJob::class);
    }

    public function testThePageWarnsOnTheSyncQueue(): void
    {
        $table = $this->table();
        config(['queue.default' => 'sync']);
        $this->get(admin_url('storage_conversion'))->assertSee(exmtrans('storage_conversion.execution_queue_inline', ['queues' => StorageJobProgress::workerQueues()]));
        config(['queue.default' => 'database']);
        $this->get(admin_url('storage_conversion/' . $table->id))->assertDontSee(exmtrans('storage_conversion.execution_queue_inline', ['queues' => StorageJobProgress::workerQueues()]));
    }

    /** The preparation is refused on the sync queue too, with the sentence the page shows under its button. */
    public function testProvisionIsRefusedOnTheSyncQueueWithThePageMessage(): void
    {
        config(['queue.default' => 'sync']);
        Queue::fake();
        $table = $this->table();
        $this->post(admin_url("storage_conversion/{$table->id}/provision"))->assertRedirect(admin_url('storage_conversion/' . $table->id));
        $message = strval(session('toastr')->get('message')[0] ?? '');
        $this->assertStringContainsString(exmtrans('storage_conversion.queue_worker_required', ['queues' => StorageJobProgress::workerQueues()]), $message);
        Queue::assertNothingPushed();
        $this->assertTrue(TableStorage::fresh($table)->isJson(), 'the table did not move');
        $this->assertSame(0, DB::table('custom_table_storage_runs')->where('custom_table_id', $table->id)->count());
    }

    /** The detail page: the button is disabled on the sync queue with one line why, and no internal names or D- numbers. */
    public function testTheDetailPageDisablesProvisionOnTheSyncQueue(): void
    {
        $table = $this->table();
        config(['queue.default' => 'sync']);
        $html = strval($this->get(admin_url('storage_conversion/' . $table->id))->assertStatus(200)->getContent());
        $this->assertStringContainsString(exmtrans('storage_conversion.queue_worker_required', ['queues' => StorageJobProgress::workerQueues()]), $html);
        $this->assertMatchesRegularExpression('#/provision"[^>]*>\s*<input[^>]*>\s*<button[^>]*disabled#', $html);
        $this->assertStringNotContainsString('driver_unverified', $html);
        $this->assertStringNotContainsString('D-3</code>', $html);
        $this->assertStringNotContainsString(strval(exmtrans('storage_conversion.dependencies')), $html);

        config(['queue.default' => 'database']);
        $html = strval($this->get(admin_url('storage_conversion/' . $table->id))->assertStatus(200)->getContent());
        $this->assertStringNotContainsString(exmtrans('storage_conversion.queue_worker_required', ['queues' => StorageJobProgress::workerQueues()]), $html);
        $this->assertDoesNotMatchRegularExpression('#/provision"[^>]*>\s*<input[^>]*>\s*<button[^>]*disabled#', $html);
    }
}
