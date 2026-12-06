<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FeaturePacks;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\SalesApp;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The page of the sales outlook (SalesApp): the deals going on by stage, the deals won this month,
 * the next actions, the orders by month, the invoices not paid and past due; off at first; a
 * button on the lists of the pack.
 */
class SalesAppTest extends FeatureTestBase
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
        Features::save([SalesApp::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function installPack(): void
    {
        if (!CustomTable::getEloquent(SalesApp::DEAL)) {
            Features::save([Features::SALES => ['enabled' => true, 'role_groups' => null]]);
            FeaturePacks::install(Features::SALES);
            System::clearCache();
        }
        foreach ([SalesApp::DEAL, SalesApp::ORDER, SalesApp::INVOICE] as $name) {
            $table = CustomTable::getEloquent($name);
            $this->assertInstanceOf(CustomTable::class, $table);
            // only the rows of the test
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
        $next = $this->row(SalesApp::DEAL, ['deal_name' => 'D-proposal', 'stage' => 'proposal', 'expected_amount' => 100, 'next_action_date' => '2027-06-18', 'owner' => 1]);
        $this->row(SalesApp::DEAL, ['deal_name' => 'D-quote', 'stage' => 'quote', 'expected_amount' => 300, 'next_action_date' => '2027-07-30', 'owner' => 1]);
        $this->row(SalesApp::DEAL, ['deal_name' => 'D-lead', 'stage' => 'lead', 'expected_amount' => 50, 'owner' => 1]);
        $this->row(SalesApp::DEAL, ['deal_name' => 'D-won', 'stage' => 'won', 'expected_amount' => 700, 'won_date' => '2027-06-02', 'owner' => 1]);
        $this->row(SalesApp::DEAL, ['deal_name' => 'D-lost', 'stage' => 'lost', 'expected_amount' => 999, 'owner' => 1]);
        $this->row(SalesApp::ORDER, ['order_no' => 'O-1', 'order_date' => '2027-06-01', 'status' => 'received', 'total' => 1000]);
        $this->row(SalesApp::ORDER, ['order_no' => 'O-2', 'order_date' => '2027-05-20', 'status' => 'invoiced', 'total' => 500]);
        $this->row(SalesApp::ORDER, ['order_no' => 'O-3', 'order_date' => '2027-06-10', 'status' => 'canceled', 'total' => 9999]);
        $late = $this->row(SalesApp::INVOICE, ['invoice_no' => 'I-1', 'due_date' => '2027-06-05', 'status' => 'sent', 'total' => 200]);
        $this->row(SalesApp::INVOICE, ['invoice_no' => 'I-2', 'due_date' => '2027-06-30', 'status' => 'issued', 'total' => 300]);
        $this->row(SalesApp::INVOICE, ['invoice_no' => 'I-3', 'due_date' => '2027-05-30', 'status' => 'paid', 'total' => 400]);

        $summary = SalesApp::summary();
        $this->assertSame(3, $summary['deals']['open_count']);
        $this->assertSame(450.0, (float) $summary['deals']['open_amount']);
        $this->assertSame(1, $summary['deals']['stages']['proposal']['count']);
        $this->assertSame([1, 700.0], [$summary['deals']['won_month']['count'], (float) $summary['deals']['won_month']['amount']]);
        $this->assertSame([$next], array_column($summary['deals']['next'], 'id'), 'within 7 days only');
        $this->assertSame(1000.0, (float) $summary['orders']['month'], 'not the canceled one');
        $this->assertSame(500.0, (float) $summary['orders']['months']['2027-05']);
        $this->assertCount(SalesApp::MONTHS, $summary['orders']['months']);
        $this->assertSame(500.0, (float) $summary['invoices']['unpaid'], 'not the paid one');
        $this->assertSame([$late], array_column($summary['invoices']['overdue'], 'id'));

        $this->get(admin_url('sales_board'))->assertOk()
            ->assertSee('data-sales-tile="open"', false)
            ->assertSee('data-sales-next="' . $next . '"', false)
            ->assertSee('data-sales-overdue="' . $late . '"', false)
            ->assertSee('data-sales-month="2027-06"', false);
        // the button on the lists of the pack (the deals open as a board at first: the list of the orders)
        $this->get(admin_url('data/' . SalesApp::ORDER))->assertOk()->assertSee('id="sales-app-open"', false);
    }

    public function testOffAtFirst(): void
    {
        $this->installPack();
        $this->turn(false);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('sales_board'))->assertNotFound();
        $this->get(admin_url('data/' . SalesApp::ORDER))->assertOk()->assertDontSee('id="sales-app-open"', false);
    }
}
