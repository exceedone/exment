<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\StorageConversionStatus;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Two sentences of the conversion page: "created as physical" only for a table that was created so (not for a
 * converted one), and the attestation that cannot be sent says what is missing - on the page and from the server.
 */
class StorageConversionPageMessagesTest extends FeatureTestBase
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

    private function editTable(): CustomTable
    {
        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
    }

    private function step(int $tableId, string $from, string $to): void
    {
        DB::table('custom_table_storage_transitions')->insert(['custom_table_id' => $tableId, 'from_state' => $from, 'to_state' => $to,
            'from_generation' => 1, 'to_generation' => 2, 'created_at' => now()]);
    }

    /**
     * @param array<string, mixed> $status
     */
    private function pageHtml(string $state, array $status): string
    {
        $table = $this->editTable();
        return view('exment::storage-conversion.show', [
            'execution' => ['available' => true, 'missing' => [], 'driver' => 'mysql', 'installed' => true, 'queue_inline' => false],
            'table' => $table,
            'status' => $status + [
                'storage' => ['mode' => $state === StorageState::PHYSICAL_READ ? 'physical' : 'json', 'state' => $state, 'generation' => 2],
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

    public function testCreatedAsPhysicalOnlyForATableCreatedSo(): void
    {
        $id = (int)$this->editTable()->id;
        DB::table('custom_table_storage_transitions')->where('custom_table_id', $id)->delete();
        $this->assertFalse(StorageConversionStatus::createdPhysical($id), 'no history: not said');

        // converted: the cutover, then a column step that stays physical_read
        $this->step($id, StorageState::AWAITING_CONFIRMATION, StorageState::PHYSICAL_READ);
        $this->step($id, StorageState::PHYSICAL_READ, StorageState::PHYSICAL_READ);
        $this->assertFalse(StorageConversionStatus::createdPhysical($id), 'converted');

        // created as physical
        DB::table('custom_table_storage_transitions')->where('custom_table_id', $id)->delete();
        $this->step($id, StorageState::INITIALIZING, StorageState::PHYSICAL_READ);
        $this->assertTrue(StorageConversionStatus::createdPhysical($id), 'created as physical');

        $help = e(strval(exmtrans('storage_conversion.direct_physical_help')));
        // a converted table after the cutover has no run of the new generation: the sentence is not said for it
        $this->assertStringNotContainsString($help, $this->pageHtml(StorageState::PHYSICAL_READ, ['created_physical' => false]));
        $this->assertStringContainsString($help, $this->pageHtml(StorageState::PHYSICAL_READ, ['created_physical' => true]));
    }

    public function testTheAttestationSaysWhatIsMissingOnThePage(): void
    {
        $html = $this->pageHtml(StorageState::DUALWRITE, []);
        $this->assertStringContainsString('sc-attest-missing', $html);
        $this->assertStringContainsString(e(strval(exmtrans('storage_conversion.attest_incomplete'))), $html);
        $this->assertMatchesRegularExpression('#<textarea[^>]*name="attest_measures"[^>]*required#', $html);
    }

    public function testTheServerRefusesAnIncompleteAttestationWithTheSameSentence(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $table = $this->editTable();
        DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::DUALWRITE]);
        $all = [];
        foreach (DrainAttestation::REQUIRED as $code) {
            $all['attest_' . $code] = '1';
        }
        $oneMissing = $all;
        array_pop($oneMissing);

        foreach ([$all, $oneMissing + ['attest_measures' => 'restarted the workers']] as $form) {
            $this->post(admin_url("storage_conversion/{$table->id}/backfill"), $form)->assertRedirect(admin_url('storage_conversion/' . $table->id));
            $message = strval(session('toastr')->get('message')[0] ?? '');
            $this->assertStringContainsString(strval(exmtrans('storage_conversion.attest_incomplete')), $message);
        }
        Queue::assertNothingPushed();
        $this->assertSame(StorageState::DUALWRITE, TableStorage::fresh($table)->state(), 'the table did not move');
    }
}
