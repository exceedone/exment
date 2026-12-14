<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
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
}
