<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\StorageJobFailure;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\UnavailableConversion;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Queue;

/**
 * A queued step of the conversion that fails is kept in the storage history of the table, shown on the
 * conversion page ("failed (step: reason)") with "again", and not left as "in progress". A worker started
 * before EXMENT_STORAGE_CONVERSION_ENABLED was turned on says "restart the queue workers". No DDL.
 */
class StorageJobFailureTest extends FeatureTestBase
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
            $this->markTestSkipped('the storage columns are not migrated');
        }
        config(['exment.storage_conversion_enabled' => false]);
        $this->app->instance(ConversionAvailability::class, new UnavailableConversion([\Exceedone\Exment\Services\Storage\ConversionSwitch::MISSING_SERVER]));
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    private function table(): CustomTable
    {
        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
    }

    private function runProvision(?bool $serverSwitch): void
    {
        $table = $this->table();
        (new StorageConversionJob((int)$table->id, StorageConversionJob::OP_PROVISION, TableStorage::fresh($table)->generation(), $serverSwitch))->handle();
    }

    /** The page had the server switch on, the worker (this process) has it off: "restart the workers". */
    public function testAWorkerStartedBeforeTheSwitchSaysToRestartIt(): void
    {
        $this->runProvision(true);
        $failure = StorageJobFailure::latest((int)$this->table()->id);
        $this->assertNotNull($failure, 'the failure is kept');
        $this->assertSame('provision', $failure['step']);
        $this->assertSame(StorageJobFailure::REASON_WORKER_RESTART, $failure['reason']);
        $this->assertSame(StorageConversionException::class, $failure['error']);
        $this->assertTrue(TableStorage::fresh($this->table())->isJson(), 'nothing changed');
    }

    public function testASwitchOffEverywhereIsUnavailable(): void
    {
        $this->runProvision(false);
        $this->assertSame(StorageJobFailure::REASON_UNAVAILABLE, StorageJobFailure::latest((int)$this->table()->id)['reason'] ?? null);
    }

    /** A job that fails for good on another error (tries used up, a timeout) is kept by failed(). */
    public function testTheFailedHookKeepsOtherErrors(): void
    {
        $table = $this->table();
        $job = new StorageConversionJob((int)$table->id, StorageConversionJob::OP_BACKFILL, TableStorage::fresh($table)->generation(), true);
        $job->failed(new \RuntimeException('x'));
        $failure = StorageJobFailure::latest((int)$table->id);
        $this->assertSame(['backfill', StorageJobFailure::REASON_ERROR, \RuntimeException::class], [$failure['step'] ?? null, $failure['reason'] ?? null, $failure['error'] ?? null]);

        // a refusal was kept by handle() already: not twice
        $count = \DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->count();
        $job->failed(new StorageConversionException('refused', []));
        $this->assertSame($count, \DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->count());
    }

    /** The page says it failed and why, does not show the step as in progress, and "again" queues it once more. */
    public function testThePageShowsTheFailureAndAgainQueuesTheStep(): void
    {
        // a real queue (not sync): the page says that a worker keeps its settings
        config(['queue.default' => 'database']);
        $this->runProvision(true);
        $table = $this->table();
        $page = $this->get(admin_url('storage_conversion/' . $table->id));
        $page->assertStatus(200);
        $page->assertSee(exmtrans('storage_conversion.job_failed', [
            'step' => exmtrans('storage_conversion.job_step.provision'),
            'reason' => exmtrans('storage_conversion.job_reason.worker_restart'),
        ]));
        $page->assertSee(exmtrans('storage_conversion.action_retry'));
        // the form of the button: its word is a common one, also in the notices every page carries
        $retry = 'action="' . admin_url('storage_conversion/' . $table->id) . '/retry"';
        $page->assertSee($retry, false);
        $page->assertSee(exmtrans('storage_conversion.worker_restart_note'));
        // the state at the top of the page says it failed too, not only the state the table is in
        $page->assertSee('sc-state-failed', false);

        // the list of the tables says it too (the state alone reads as in progress)
        $this->assertArrayHasKey((int)$table->id, StorageJobFailure::latestOfTables());
        $this->get(admin_url('storage_conversion'))->assertStatus(200)->assertSee(exmtrans('storage_conversion.job_failed', [
            'step' => exmtrans('storage_conversion.job_step.provision'),
            'reason' => exmtrans('storage_conversion.job_reason.worker_restart'),
        ]));

        // still off: "again" is refused and says which switch; the failure stays
        Queue::fake();
        $this->post(admin_url("storage_conversion/{$table->id}/retry"))->assertRedirect(admin_url('storage_conversion/' . $table->id));
        Queue::assertNothingPushed();
        $this->assertNotNull(StorageJobFailure::latest((int)$table->id));

        // the workers restarted with the switch on: "again" queues the same step and closes the failure
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        $this->post(admin_url("storage_conversion/{$table->id}/retry"))->assertRedirect(admin_url('storage_conversion/' . $table->id));
        Queue::assertPushed(StorageConversionJob::class, function (StorageConversionJob $job) use ($table) {
            return $job->tableId === (int)$table->id && $job->operation === StorageConversionJob::OP_PROVISION;
        });
        $this->assertNull(StorageJobFailure::latest((int)$table->id), 'the failure is closed (job_retried)');
        $this->get(admin_url('storage_conversion/' . $table->id))->assertDontSee($retry, false)->assertDontSee('sc-state-failed', false);
    }

    public function testAgainWithoutAFailureIsRefused(): void
    {
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        Queue::fake();
        $table = $this->table();
        $this->post(admin_url("storage_conversion/{$table->id}/retry"))->assertRedirect(admin_url('storage_conversion/' . $table->id));
        Queue::assertNothingPushed();
        $this->assertStringContainsString(exmtrans('storage_conversion.message_retry_nothing'), strval(session('toastr')->get('message')[0] ?? ''));
    }
}
