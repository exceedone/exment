<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AssetApp;
use Exceedone\Exment\Services\ContractApp;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\ExpenseApp;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\GeneralApp;
use Exceedone\Exment\Services\HrApp;
use Exceedone\Exment\Services\SalesApp;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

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

    /**
     * The columns of text kept encrypted are shown in the lists of the pages as everywhere in Exment: masked,
     * also the name of a row that is linked, also to the administrator.
     */
    public function testEncryptedColumnsAreMaskedInTheListsOfThePages(): void
    {
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        DataKeys::reset();
        $this->installPacks();
        if (!CustomTable::getEloquent(SalesApp::DEAL)) {
            $folder = exment_package_path('templates/sales_pack');
            $importer = new TemplateImporter();
            $importer->import($importer->getMergeJson(strval(file_get_contents($folder . '/config.json')), ['basePath' => $folder]));
            System::clearCache();
        }
        $soon = now()->addDays(5)->format('Y-m-d');
        $past = now()->subDays(5)->format('Y-m-d');
        $rows = [
            'contracts' => [
                [ContractApp::TABLE, ['status' => 'active', 'end_date' => $soon, 'notice_period' => 3], ['contract_no', 'title', 'partner']],
            ],
            'sales_board' => [
                [SalesApp::DEAL, ['stage' => SalesApp::OPEN_STAGES[0], 'next_action_date' => $soon], ['deal_name']],
                [SalesApp::INVOICE, ['status' => SalesApp::UNPAID[0], 'due_date' => $past, 'total' => 100], ['invoice_no', 'subject']],
            ],
            'asset_board' => [
                [AssetApp::ITEM, ['status' => 'in_use', 'warranty_end' => $soon], ['asset_no', 'asset_name', 'location']],
                [AssetApp::LENDING, ['asset' => AssetApp::ITEM, 'lend_date' => $past, 'due_date' => $past], []],
            ],
            'hr_board' => [
                [HrApp::EMPLOYEE, ['status' => 'active', 'contract_end' => $soon, 'qualification_expiry' => $soon], ['employee_no', 'qualification']],
                [HrApp::PROCEDURE, ['procedure_type' => 'join', 'status' => 'todo', 'scheduled_date' => $soon], ['person_name']],
            ],
            'general_board' => [
                [GeneralApp::RESOURCE, ['resource_type' => 'room', 'active' => 1], ['resource_name']],
                [GeneralApp::BOOKING, ['resource' => GeneralApp::RESOURCE, 'start_at' => now()->addDays(2)->format('Y-m-d H:i:s'), 'end_at' => now()->addDays(3)->format('Y-m-d H:i:s')], ['title']],
                [GeneralApp::FILING, ['filing_type' => 'other', 'status' => 'todo', 'due_date' => $soon], ['filing_name', 'authority']],
                [GeneralApp::INSPECTION, ['cycle' => 'yearly', 'next_date' => $soon], ['title', 'target', 'vendor']],
            ],
        ];
        $ids = [];
        $marks = [];
        // the columns as they were (the index of a column is made and taken away with DDL: not rolled back)
        $columns = [];
        try {
            foreach ($rows as $endpoint => $tables) {
                foreach ($tables as [$name, $values, $texts]) {
                    $table = CustomTable::getEloquent($name);
                    $this->assertInstanceOf(CustomTable::class, $table, $name);
                    foreach ($texts as $text) {
                        $column = CustomColumn::getEloquent($text, $table);
                        $this->assertInstanceOf(CustomColumn::class, $column, $name . '.' . $text);
                        $columns[$column->id] = $column->options;
                        foreach (['index_enabled' => '0', 'unique' => '0', 'encrypted' => '1'] as $option => $value) {
                            $column->setOption($option, $value);
                        }
                        $column->save();
                        // four letters of its own at the end: what a masked value still shows
                        $marks[$endpoint][$name . '.' . $text] = $last = sprintf('%04d', 7000 + count($marks, COUNT_RECURSIVE));
                        $values[$text] = 'PPE-HIDDEN-' . $last;
                    }
                    System::clearCache();
                    System::clearRequestSession();
                    foreach ($values as $key => $value) {
                        $values[$key] = $ids[$value] ?? $value;
                    }
                    $row = CustomTable::getEloquent($name)->getValueModel();
                    $row->setValue($values);
                    $row->save();
                    $ids[$name] = $row->id;
                }
            }
            $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
            foreach ($marks as $endpoint => $names) {
                $response = $this->get(admin_url($endpoint))->assertOk()->assertDontSee('PPE-HIDDEN')->assertDontSee('enc:v1:');
                foreach ($names as $column => $last) {
                    $this->assertStringContainsString('****' . $last, strval($response->getContent()), $endpoint . ' ' . $column);
                }
            }
        } finally {
            foreach ($ids as $name => $id) {
                DB::table(getDBTableName($name))->where('id', $id)->delete();
                DB::table('revisions')->where('revisionable_type', $name)->where('revisionable_id', $id)->delete();
            }
            foreach ($columns as $id => $options) {
                $column = CustomColumn::query()->find($id);
                if ($column instanceof CustomColumn) {
                    // (an option left out of the array would stay)
                    foreach (['index_enabled', 'unique', 'encrypted'] as $option) {
                        $column->setOption($option, $options[$option] ?? '0');
                    }
                    $column->save();
                }
            }
            config(['exment.data_encryption_keys' => '']);
            DataKeys::reset();
            System::clearCache();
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
