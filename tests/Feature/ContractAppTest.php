<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\ContractApp;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\Feature\Support\LegacyBoards\LegacyContractApp;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The page of the contracts (ContractApp): the contracts in force of the contract pack, the ones
 * that end soon, the notices due soon and the amounts; off at first; a button on their list; a
 * site without the pack is told how to get it.
 */
class ContractAppTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->turn(true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        $this->turn(false);
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save([ContractApp::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function installPack(): CustomTable
    {
        if (!CustomTable::getEloquent(ContractApp::TABLE)) {
            (new \Exceedone\Exment\Services\TemplateImportExport\TemplateImporter())->importTemplate([json_encode(['template_type' => 'local', 'template_name' => 'contract_pack'])]);
            System::clearCache();
        }
        $table = CustomTable::getEloquent(ContractApp::TABLE);
        $this->assertInstanceOf(CustomTable::class, $table);
        // only the contracts of the test (the pack may have been installed with rows before)
        \DB::table(getDBTableName($table))->delete();
        return $table;
    }

    /** @param array<string, mixed> $values */
    protected function contract(CustomTable $table, array $values): int
    {
        $value = $table->getValueModel();
        $value->setValue($values + ['partner' => 'Test party', 'staff' => 1, 'contract_type' => 'service']);
        $value->save();
        return intval($value->id);
    }

    public function testTheFiguresAndTheLists(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-04-01 10:00'));
        $table = $this->installPack();
        $soon = $this->contract($table, ['contract_no' => 'T-1', 'title' => 'ends in 20 days', 'end_date' => '2027-04-21', 'notice_period' => 10, 'amount' => 1000, 'status' => 'active', 'auto_renewal' => 1]);
        $this->contract($table, ['contract_no' => 'T-2', 'title' => 'ends in 60 days', 'end_date' => '2027-05-31', 'notice_period' => 0, 'amount' => 2000, 'status' => 'renewing', 'contract_type' => 'lease']);
        $late = $this->contract($table, ['contract_no' => 'T-3', 'title' => 'ends in a year', 'end_date' => '2028-03-31', 'notice_period' => 400, 'amount' => 3000, 'status' => 'active']);
        // not in force
        $this->contract($table, ['contract_no' => 'T-4', 'title' => 'ended', 'end_date' => '2027-04-10', 'amount' => 9999, 'status' => 'ended']);

        $summary = ContractApp::summary($table);
        $this->assertEquals(LegacyContractApp::summary($table), $summary, 'the same as when all the rows were read');
        $this->assertSame(3, $summary['in_force']);
        $this->assertSame(1, $summary['end_30']);
        $this->assertSame(2, $summary['end_90']);
        // the notice of T-3 was due on 2027-02-25 (passed, the contract goes on: shown, late), of T-1
        // on 04-11; the ended T-4 is not there
        $this->assertSame([$late, $soon], array_column($summary['notices'], 'id'));
        $this->assertSame([true, false], array_column($summary['notices'], 'notice_late'));
        $this->assertSame(6000.0, (float) $summary['amount']);
        $this->assertSame(['T-1', 'T-2'], array_column($summary['ending'], 'contract_no'), 'the nearest end first');

        $this->get(admin_url('contracts'))->assertOk()
            ->assertSee('data-contract-tile="in_force"', false)
            ->assertSee('data-contract-notice="' . $soon . '"', false)
            ->assertSee('data-contract-total', false)
            ->assertDontSee('ended</a>', false);

        // the button on the list of the contracts
        $this->get(admin_url('data/' . ContractApp::TABLE))->assertOk()->assertSee('id="contract-app-open"', false);

        // the rows at the edges: ends today, ends on the last day looked ahead and the day after, no
        // type or amount, no end date
        $this->contract($table, ['contract_no' => 'T-5', 'title' => 'ends today', 'end_date' => '2027-04-01', 'notice_period' => 1, 'amount' => 0.5, 'status' => 'active']);
        $this->contract($table, ['contract_no' => 'T-6', 'title' => 'last day', 'end_date' => '2027-06-30', 'status' => 'renewing', 'contract_type' => 'lease']);
        $this->contract($table, ['contract_no' => 'T-7', 'title' => 'day after', 'end_date' => '2027-07-01', 'notice_period' => 91, 'amount' => 10, 'status' => 'active']);
        $this->contract($table, ['contract_no' => 'T-8', 'title' => 'no end', 'amount' => 20, 'status' => 'active']);
        $this->assertEquals(LegacyContractApp::summary($table), ContractApp::summary($table), 'the same with the rows at the edges');
    }

    public function testOffAtFirst(): void
    {
        $this->installPack();
        $this->turn(false);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('contracts'))->assertNotFound();
        $this->get(admin_url('data/' . ContractApp::TABLE))->assertOk()->assertDontSee('id="contract-app-open"', false);
    }
}
