<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\ConversionEligibility;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The actions of the conversion page follow the step the table is at: once "prepare the typed columns" is
 * complete it is not offered again (the next step is), and it is offered again while the preparation is not
 * complete (an interrupted one, a column added since). Renders the view only.
 */
class StorageConversionPageStepsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    private function render(string $state, bool $provisionComplete): string
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        return view('exment::storage-conversion.show', [
            'execution' => ['available' => true, 'missing' => [], 'driver' => 'mysql', 'installed' => true, 'queue_inline' => false],
            'table' => $table,
            'status' => [
                'provision_complete' => $provisionComplete,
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

    public function testPrepareIsOfferedUntilItIsComplete(): void
    {
        $provision = '/provision"';
        $dualwrite = '/dualwrite"';

        $html = $this->render('json', false);
        $this->assertStringContainsString($provision, $html, 'json: prepare');

        $html = $this->render('provisioned', false);
        $this->assertStringContainsString($provision, $html, 'provisioned but not complete: prepare again');

        $html = $this->render('provisioned', true);
        $this->assertStringNotContainsString($provision, $html, 'complete: not offered again');
        $this->assertStringContainsString($dualwrite, $html, 'complete: the next step');
    }

    /**
     * The preflight speaks to the user: no internal codes (driver_unverified), no open points of the development
     * (D-3 ...), one plain sentence for the database. The data of ConversionEligibility is unchanged.
     */
    public function testThePreflightShowsNoDeveloperWords(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $html = view('exment::storage-conversion.show', [
            'execution' => ['available' => true, 'missing' => [], 'driver' => 'mysql', 'installed' => true, 'queue_inline' => false],
            'table' => $table,
            'status' => [
                'provision_complete' => false,
                'storage' => ['mode' => 'json', 'state' => 'json', 'generation' => 1],
                'preflight' => ['eligible' => true, 'blockers' => [], 'plan_error' => null,
                    'warnings' => [['code' => 'driver_unverified', 'message' => 'MySQL: implemented, not yet verified on MySQL 8'], ['code' => 'orphan_staging_column', 'message' => 'pcol_62ba0000 has no current column; it is not dropped']],
                    'dependencies' => ConversionEligibility::DEPENDENCIES],
                'plan' => null,
                'runs' => [],
                'l5_report' => null,
                'transitions' => [],
            ],
            'attestationCodes' => DrainAttestation::REQUIRED,
            'actionBase' => admin_url('storage_conversion/' . $table->id),
        ])->render();
        foreach (['driver_unverified', 'D-3', 'D-1/D-2', 'not yet verified', 'orphan_staging_column', 'pcol_62ba0000', 'has no current column', strval(exmtrans('storage_conversion.dependencies'))] as $word) {
            $this->assertStringNotContainsString($word, $html, $word);
        }
        $this->assertStringContainsString(e(strval(exmtrans('storage_conversion.blocker_text.driver_unverified', ['driver' => 'MySQL 8']))), $html);
        $this->assertStringContainsString(e(strval(exmtrans('storage_conversion.blocker_text.orphan_staging_column'))), $html);
    }

    /**
     * A table that already reads the typed columns (from 8.0 every new table): the preflight says so in one sentence,
     * not as a problem, and without the internal state.
     */
    public function testATableReadingPhysicalIsNotAProblemOfThePreflight(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $html = view('exment::storage-conversion.show', [
            'execution' => ['available' => true, 'missing' => [], 'driver' => 'mysql', 'installed' => true, 'queue_inline' => false],
            'table' => $table,
            'status' => [
                'provision_complete' => false,
                'storage' => ['mode' => 'physical', 'state' => 'physical_read', 'generation' => 3],
                'preflight' => ['eligible' => false, 'plan_error' => null,
                    'blockers' => [['code' => 'state_not_json', 'message' => 'storage state is physical_read']],
                    'warnings' => [], 'dependencies' => ConversionEligibility::DEPENDENCIES],
                'plan' => null,
                'runs' => [],
                'l5_report' => null,
                'transitions' => [],
            ],
            'attestationCodes' => DrainAttestation::REQUIRED,
            'actionBase' => admin_url('storage_conversion/' . $table->id),
        ])->render();
        $this->assertStringContainsString(e(strval(exmtrans('storage_conversion.preflight_physical'))), $html);
        foreach (['storage state is', e(strval(exmtrans('storage_conversion.preflight_blocked'))), e(strval(exmtrans('storage_conversion.blocker_text.state_not_json')))] as $word) {
            $this->assertStringNotContainsString($word, $html, $word);
        }
    }
}
