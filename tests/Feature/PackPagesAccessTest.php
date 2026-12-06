<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AssetApp;
use Exceedone\Exment\Services\ContractApp;
use Exceedone\Exment\Services\ExpenseApp;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\GeneralApp;
use Exceedone\Exment\Services\HrApp;
use Exceedone\Exment\Services\SalesApp;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The pages of the packs (contracts, sales, assets, people, expenses, general affairs): a plain user opens each of
 * them (not only the system administrators), and sees nothing of a table they may not read; the
 * administrator sees the data. Each page answers 404 while its feature is off.
 */
class PackPagesAccessTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /**
     * endpoint => [feature, the box of no data, a tile of the data, a mark written in a row, the template, the table and the values of the row]
     *
     * @return array<string, array<int, mixed>>
     */
    protected function pages(): array
    {
        return [
            'contracts' => [ContractApp::FEATURE, 'id="contract-app-none"', 'id="contract-app-tiles"', 'contract_pack', ContractApp::TABLE, ['contract_no' => 'PPA-CONTRACT', 'title' => 'PPA-CONTRACT', 'status' => 'active', 'end_date' => now()->addDays(10)->format('Y-m-d')]],
            'sales_board' => [SalesApp::FEATURE, 'id="sales-app-none"', 'data-sales-tile="open"', null, null, []],
            'asset_board' => [AssetApp::FEATURE, 'id="asset-app-none"', 'data-asset-tile="count"', 'asset_pack', AssetApp::ITEM, ['asset_no' => 'PPA-ASSET', 'asset_name' => 'PPA-ASSET', 'status' => 'in_use', 'warranty_end' => now()->addDays(10)->format('Y-m-d')]],
            'hr_board' => [HrApp::FEATURE, 'id="hr-app-none"', 'data-hr-tile="count"', 'hr_pack', HrApp::EMPLOYEE, ['employee_no' => 'PPA-PERSON', 'status' => 'active', 'contract_end' => now()->addDays(10)->format('Y-m-d')]],
            'expense_board' => [ExpenseApp::FEATURE, 'id="expense-app-none"', 'data-expense-tile="month"', 'request_pack', ExpenseApp::EXPENSE, ['title' => 'PPA-EXPENSE', 'apply_date' => now()->format('Y-m-d'), 'total' => 100]],
            'general_board' => [GeneralApp::FEATURE, 'id="general-app-none"', 'data-general-tile="soon"', 'general_pack', GeneralApp::FILING, ['filing_name' => 'PPA-FILING', 'filing_type' => 'other', 'status' => 'todo', 'due_date' => now()->addDays(10)->format('Y-m-d')]],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->turn(true);
    }

    protected function tearDown(): void
    {
        $this->turn(false);
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save(array_fill_keys(array_column($this->pages(), 0), ['enabled' => $on, 'role_groups' => null]));
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function login(string $loginId): void
    {
        System::clearCache();
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail($loginId));
        // a page of an error ends the request (exit): asked as ajax
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
    }

    /** The templates of the packs and a row in each (the sales pack is left out: a pack of Feature management). */
    protected function installPacks(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        foreach ($this->pages() as [, , , $template, $tableName, $values]) {
            if (!isset($template)) {
                continue;
            }
            if (!CustomTable::getEloquent($tableName)) {
                (new TemplateImporter())->importTemplate([json_encode(['template_type' => 'local', 'template_name' => $template])]);
                System::clearCache();
            }
            $table = CustomTable::getEloquent($tableName);
            $this->assertInstanceOf(CustomTable::class, $table, $template);
            $value = $table->getValueModel();
            $value->setValue($values);
            $value->save();
        }
    }

    public function testAPlainUserOpensThePagesAndSeesNoTableTheyMayNotRead(): void
    {
        $this->installPacks();
        // user2: a plain user, with no role on the tables of the packs
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        foreach ($this->pages() as $endpoint => [, $none, $tile, , , $values]) {
            $response = $this->get(admin_url($endpoint));
            $response->assertOk()->assertSee($none, false)->assertDontSee($tile, false);
            foreach ($values as $value) {
                if (is_string($value) && str_starts_with($value, 'PPA-')) {
                    $response->assertDontSee($value);
                }
            }
        }
    }

    public function testTheAdministratorSeesTheData(): void
    {
        $this->installPacks();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        foreach ($this->pages() as $endpoint => [, $none, $tile, $template]) {
            $response = $this->get(admin_url($endpoint))->assertOk();
            if (isset($template)) {
                $response->assertSee($tile, false)->assertDontSee($none, false);
            }
        }
    }

    public function testEachPageIsNotFoundWhileItsFeatureIsOff(): void
    {
        $this->turn(false);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        foreach (array_keys($this->pages()) as $endpoint) {
            $this->get(admin_url($endpoint))->assertNotFound();
        }
    }
}
