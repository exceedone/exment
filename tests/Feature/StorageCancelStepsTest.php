<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageConversionStatus;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A cancelled conversion is not back to JSON: the table is "provisioned" again and the way back is two steps, the
 * staging cleanup and then the deprovision (207: the page did not say so, and the deprovision before the cleanup was
 * refused with a developer's English text). The message after the cancel, the page and the refusal say the steps in
 * the user's language. The behaviour is unchanged. No DDL (the storage row is set directly, rolled back with the test).
 */
class StorageCancelStepsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        if (!TableStorage::installed()) {
            $this->markTestSkipped('the storage columns are not installed');
        }
    }

    private function table(): CustomTable
    {
        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
    }

    private function setState(CustomTable $table, string $state, int $generation): void
    {
        // no history of its creation: the generations of a table only go up
        \DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->delete();
        \DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => $state, 'storage_mode' => 'json', 'storage_generation' => $generation]);
        System::clearCache();
    }

    /** The cancel says that the table is not back to JSON yet, and the two steps that bring it back. */
    public function testTheMessageAfterTheCancelSaysTheNextSteps(): void
    {
        $table = $this->table();
        $id = (int)$table->id;
        $this->setState($table, 'dualwrite', 1);

        $this->post(admin_url("storage_conversion/{$id}/cancel"))->assertRedirect(admin_url('storage_conversion/' . $id));

        $this->assertSame(['provisioned', 2], [TableStorage::fresh($table)->state(), TableStorage::fresh($table)->generation()], 'the behaviour is unchanged');
        $this->assertSame('success', session('toastr')->get('type')[0] ?? null);
        $this->assertSame(strval(exmtrans('storage_conversion.message_cancelled')), session('toastr')->get('message')[0] ?? null);
        $this->assertStringContainsString(strval(exmtrans('storage_conversion.action_cleanup')), strval(exmtrans('storage_conversion.message_cancelled')));
        $this->assertStringContainsString(strval(exmtrans('storage_conversion.action_deprovision')), strval(exmtrans('storage_conversion.message_cancelled')));

        // the history says it came back by a cancel of this generation: the cleanup comes first, until it completed
        $this->assertTrue(StorageConversionStatus::cleanupNeeded($id, 2, null));
        $this->assertTrue((bool)app(StorageConversionStatus::class)->table($table)['cleanup_needed']);
        $this->assertFalse(StorageConversionStatus::cleanupNeeded($id, 2, ['status' => StorageRunRepository::STATUS_COMPLETED]));
        $this->assertTrue(StorageConversionStatus::cleanupNeeded($id, 2, ['status' => StorageRunRepository::STATUS_RUNNING]));
        // another generation (a new dual-write and its own cancel) is a question of its own
        $this->assertFalse(StorageConversionStatus::cleanupNeeded($id, 3, null));
    }

    /** A table that never dual-wrote (provisioned from JSON) needs no cleanup. */
    public function testAProvisionedTableThatNeverDualWroteNeedsNoCleanup(): void
    {
        $table = $this->table();
        $id = (int)$table->id;
        $this->setState($table, 'provisioned', 0);
        \DB::table('custom_table_storage_transitions')->insert(['custom_table_id' => $id, 'from_state' => 'provisioning', 'to_state' => 'provisioned', 'from_generation' => 0, 'to_generation' => 0, 'created_at' => now()]);
        $this->assertFalse(StorageConversionStatus::cleanupNeeded($id, 0, null));
    }

    /** The deprovision refused because a staging column holds values: plain words of the language, what to do first. */
    public function testTheRefusalOfTheDeprovisionSaysToCleanUpFirst(): void
    {
        $table = $this->table();
        $id = (int)$table->id;
        $this->setState($table, 'provisioned', 2);
        $this->mock(PhysicalSchemaManager::class, function ($mock): void {
            $mock->shouldReceive('deprovision')->once()->andThrow(new StorageConversionException('pcol_x holds values; nothing dropped', ['code' => PhysicalSchemaManager::REFUSAL_HOLDS_VALUES]));
        });

        $this->post(admin_url("storage_conversion/{$id}/deprovision"), ['confirm_table_name' => $table->table_name])
            ->assertRedirect(admin_url('storage_conversion/' . $id));

        $this->assertSame('error', session('toastr')->get('type')[0] ?? null);
        $message = strval(session('toastr')->get('message')[0] ?? '');
        $this->assertSame(exmtrans('storage_conversion.message_refused') . ' ' . exmtrans('storage_conversion.message_deprovision_holds_values'), $message);
        $this->assertStringNotContainsString('holds values', $message, 'no developer text');
        $this->assertStringNotContainsString('pcol_', $message);
        $this->assertSame('provisioned', TableStorage::fresh($table)->state());
    }

    /** Another refusal of the deprovision keeps its own text. */
    public function testAnotherRefusalOfTheDeprovisionIsUnchanged(): void
    {
        $table = $this->table();
        $id = (int)$table->id;
        $this->setState($table, 'provisioned', 2);
        $this->mock(PhysicalSchemaManager::class, function ($mock): void {
            $mock->shouldReceive('deprovision')->once()->andThrow(new StorageConversionException('deprovision needs state provisioned', []));
        });

        $this->post(admin_url("storage_conversion/{$id}/deprovision"), ['confirm_table_name' => $table->table_name]);

        $this->assertSame(exmtrans('storage_conversion.message_refused') . ' deprovision needs state provisioned', session('toastr')->get('message')[0] ?? null);
    }

    /** @param array<string, mixed> $status */
    private function render(array $status = []): string
    {
        $table = $this->table();
        return view('exment::storage-conversion.show', [
            'execution' => ['available' => true, 'missing' => [], 'driver' => 'mysql', 'installed' => true, 'queue_inline' => false, 'worker_queues' => 'exment-storage,default'],
            'table' => $table,
            'status' => $status + [
                'provision_complete' => true,
                'storage' => ['mode' => 'json', 'state' => 'provisioned', 'generation' => 2],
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

    private function deprovisionButton(string $html): string
    {
        $this->assertSame(1, preg_match('#/deprovision".*?(<button[^>]*>)#s', $html, $m), 'the deprovision form is on the page');
        return $m[1] ?? '';
    }

    /** The provisioned page says the order, and the deprovision waits for the cleanup after a cancel. */
    public function testThePageSaysTheOrderAndTheDeprovisionWaitsForTheCleanup(): void
    {
        $html = $this->render(['cleanup_needed' => true]);
        $this->assertStringContainsString(e(exmtrans('storage_conversion.steps_back_to_json')), $html);
        $this->assertStringContainsString(e(exmtrans('storage_conversion.cleanup_help')), $html);
        $this->assertStringContainsString(e(exmtrans('storage_conversion.deprovision_help')), $html);
        $this->assertStringContainsString('sc-deprovision-after-cleanup', $html);
        $this->assertStringContainsString(e(exmtrans('storage_conversion.deprovision_after_cleanup')), $html);
        $this->assertMatchesRegularExpression('#\sdisabled[\s>]#', $this->deprovisionButton($html));
        // the cleanup stays offered
        $this->assertStringContainsString('/cleanup"', $html);

        // the cleanup finished (or the table never dual-wrote): the deprovision is offered, no note
        $html = $this->render(['cleanup_needed' => false]);
        $this->assertStringContainsString(e(exmtrans('storage_conversion.steps_back_to_json')), $html);
        $this->assertStringNotContainsString('sc-deprovision-after-cleanup', $html);
        $this->assertDoesNotMatchRegularExpression('#\sdisabled[\s>]#', $this->deprovisionButton($html));
    }

    /** A provision that stopped keeps its own help (there is no step 1 there). */
    public function testAStoppedProvisionKeepsItsOwnHelp(): void
    {
        $html = $this->render([
            'storage' => ['mode' => 'json', 'state' => 'provisioning', 'generation' => 0],
            'provision_complete' => false,
            'job' => ['step' => 'provision', 'phase' => 'running', 'since' => time() - 600, 'minutes' => 5, 'hint' => 'stalled'],
        ]);
        $this->assertStringContainsString(e(exmtrans('storage_conversion.deprovision_stopped_help')), $html);
        $this->assertStringNotContainsString(e(exmtrans('storage_conversion.steps_back_to_json')), $html);
    }

    /** The new texts are in every language of Exment. */
    public function testTheTextsAreInEveryLanguage(): void
    {
        foreach (['de', 'en', 'es', 'ja', 'ko', 'vi', 'zh_CN'] as $locale) {
            foreach (['message_cancelled', 'message_deprovision_holds_values', 'steps_back_to_json', 'deprovision_after_cleanup', 'deprovision_stopped_help'] as $key) {
                $this->assertTrue(trans()->hasForLocale('exment::exment.storage_conversion.' . $key, $locale), "$locale: $key");
            }
        }
    }
}
