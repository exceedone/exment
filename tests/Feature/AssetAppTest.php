<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AssetApp;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\Feature\Support\LegacyBoards\LegacyAssetApp;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The page of the assets (AssetApp): the assets by state and category (not the disposed ones),
 * what is lent out and late, the warranties and maintenance due; off at first; a button on the
 * lists of the pack.
 */
class AssetAppTest extends FeatureTestBase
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
        Features::save([AssetApp::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function installPack(): void
    {
        if (!CustomTable::getEloquent(AssetApp::ITEM)) {
            (new TemplateImporter())->importTemplate([json_encode(['template_type' => 'local', 'template_name' => 'asset_pack'])]);
            System::clearCache();
        }
        foreach ([AssetApp::LENDING, AssetApp::ITEM] as $name) {
            $table = CustomTable::getEloquent($name);
            $this->assertInstanceOf(CustomTable::class, $table);
            // only the rows of the test (the pack may have been installed with rows before)
            \DB::table(getDBTableName($table))->delete();
        }
    }

    /** @param array<string, mixed> $values */
    protected function row(string $name, array $values): int
    {
        $value = CustomTable::getEloquent($name)->getValueModel();
        $value->setValue($values);
        $value->save();
        return intval($value->id);
    }

    public function testTheFiguresAndTheLists(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-06-15 10:00'));
        $this->installPack();
        $pc = $this->row(AssetApp::ITEM, ['asset_no' => 'A-1', 'asset_name' => 'PC', 'category' => 'it', 'status' => 'lending', 'purchase_price' => 200000, 'warranty_end' => '2027-07-01']);
        $this->row(AssetApp::ITEM, ['asset_no' => 'A-2', 'asset_name' => 'Desk', 'category' => 'furniture', 'status' => 'in_use', 'purchase_price' => 50000, 'warranty_end' => '2028-01-01']);
        $car = $this->row(AssetApp::ITEM, ['asset_no' => 'A-3', 'asset_name' => 'Car', 'category' => 'vehicle', 'status' => 'repair', 'purchase_price' => 1000000, 'next_maintenance' => '2027-06-01']);
        $this->row(AssetApp::ITEM, ['asset_no' => 'A-4', 'asset_name' => 'Old PC', 'category' => 'it', 'status' => 'disposed', 'purchase_price' => 99999, 'warranty_end' => '2027-06-20']);
        $late = $this->row(AssetApp::LENDING, ['asset' => $pc, 'borrower' => 1, 'lend_date' => '2027-06-01', 'due_date' => '2027-06-10']);
        $this->row(AssetApp::LENDING, ['asset' => $car, 'borrower' => 1, 'lend_date' => '2027-06-12', 'due_date' => '2027-06-30']);
        $this->row(AssetApp::LENDING, ['asset' => $car, 'borrower' => 1, 'lend_date' => '2027-05-01', 'due_date' => '2027-05-10', 'return_date' => '2027-05-09']);

        $summary = AssetApp::summary();
        $this->assertEquals(LegacyAssetApp::summary(), $summary, 'the same as when all the rows were read');
        $this->assertSame(3, $summary['items']['count'], 'not the disposed one');
        $this->assertSame(1250000.0, (float) $summary['items']['amount']);
        $this->assertSame(['in_use' => 1, 'stock' => 0, 'lending' => 1, 'repair' => 1], $summary['items']['states']);
        $this->assertSame(['warranty_end', 'next_maintenance'], $summary['items']['due_columns']);
        $this->assertSame([[$car, 'next_maintenance', true], [$pc, 'warranty_end', false]], array_map(fn ($r) => [$r['id'], $r['kind'], $r['late']], $summary['items']['due']), 'within 60 days and past, the nearest first');
        $this->assertSame(2, $summary['lending']['out'], 'not the returned one');
        $this->assertSame([$late], array_column($summary['lending']['late'], 'id'));
        $this->assertSame(5, $summary['lending']['late'][0]['days']);

        $this->get(admin_url('asset_board'))->assertOk()
            ->assertSee('data-asset-tile="count"', false)
            ->assertSee('data-asset-due="' . $car . '-next_maintenance"', false)
            ->assertSee('data-asset-late="' . $late . '"', false)
            ->assertSee('data-asset-state="repair"', false);
        $this->get(admin_url('data/' . AssetApp::ITEM))->assertOk()->assertSee('id="asset-app-open"', false);

        // the rows at the edges: no state, category or price; the last day looked ahead; a
        // lending whose return is empty, and one with no due date
        $this->row(AssetApp::ITEM, ['asset_no' => 'A-5', 'asset_name' => 'No state']);
        $this->row(AssetApp::ITEM, ['asset_no' => 'A-6', 'asset_name' => 'Edge', 'category' => 'it', 'status' => 'stock', 'purchase_price' => 1.5, 'warranty_end' => '2027-06-15', 'next_maintenance' => '2027-08-14']);
        $this->row(AssetApp::ITEM, ['asset_no' => 'A-7', 'asset_name' => 'Day after', 'category' => 'furniture', 'status' => 'in_use', 'purchase_price' => 2.25, 'warranty_end' => '2027-08-15']);
        $this->row(AssetApp::LENDING, ['asset' => $pc, 'borrower' => 1, 'lend_date' => '2027-06-14', 'due_date' => '2027-06-14', 'return_date' => null]);
        $this->row(AssetApp::LENDING, ['asset' => $car, 'borrower' => 1, 'lend_date' => '2027-06-14']);
        $this->assertEquals(LegacyAssetApp::summary(), AssetApp::summary(), 'the same with the rows at the edges');
    }

    public function testOffAtFirst(): void
    {
        $this->installPack();
        $this->turn(false);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('asset_board'))->assertNotFound();
        $this->get(admin_url('data/' . AssetApp::ITEM))->assertOk()->assertDontSee('id="asset-app-open"', false);
    }
}
