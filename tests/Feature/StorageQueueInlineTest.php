<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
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
        $this->assertSame(0, DB::table('custom_table_storage_transitions')->count());
        $this->assertSame(0, DB::table('custom_table_storage_runs')->count());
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
        $this->get(admin_url('storage_conversion'))->assertSee(exmtrans('storage_conversion.execution_queue_inline'));
        config(['queue.default' => 'database']);
        $this->get(admin_url('storage_conversion/' . $table->id))->assertDontSee(exmtrans('storage_conversion.execution_queue_inline'));
    }
}
