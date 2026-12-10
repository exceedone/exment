<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Dashboard;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FeaturePacks;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\SalesApp;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\Feature\Support\LegacyBoards\LegacySalesApp;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The page of the sales outlook (SalesApp): the deals going on by stage, the deals won this month,
 * the next actions, the orders by month, the invoices not paid and past due; off at first; a
 * button on the lists of the pack.
 */
class SalesAppTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** The tables of the sales pack (as SalesFeatureTest): made by the test, taken away after it. */
    protected const TABLES = ['sales_customer', 'sales_customer_contact', 'sales_deal', 'sales_quote', 'sales_quote_detail', 'sales_contract', 'sales_activity', 'sales_item', 'sales_order', 'sales_delivery', 'sales_invoice', 'sales_receipt', 'sales_order_detail', 'sales_delivery_detail', 'sales_invoice_detail', 'sales_invoice_schedule', 'sales_invoice_schedule_detail'];

    /** @var mixed the features as they were (the pack writes there that it is installed) */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->features = System::features();
        config(['exment.features_locked' => '']);
        $this->turn(true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        // the tables made outside the transaction (MySQL) and the mark of the pack: as before the
        // test, so that the tests of the sales pack find it not installed
        $this->removePack();
        System::features($this->features);
        System::clearCache();
        Features::reset();
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function removePack(): void
    {
        System::clearCache();
        foreach (array_reverse(static::TABLES) as $name) {
            CustomTable::query()->where('table_name', $name)->get()->each(function ($table) {
                $table->delete();
            });
        }
        Dashboard::query()->where('dashboard_name', 'exment_sales_dashboard')->get()->each(function ($dashboard) {
            $dashboard->dashboard_boxes()->delete();
            $dashboard->delete();
        });
        RoleGroup::query()->where('role_group_name', 'sales_member_group')->get()->each(function ($group) {
            RoleGroupPermission::query()->where('role_group_id', $group->id)->delete();
            $group->delete();
        });
        Menu::query()->whereIn('menu_name', ['sales', 'sales_dashboard'])->delete();
        Notify::query()->where('suuid', 'e5967aaf67c9ae4b4398')->delete();
        System::clearCache();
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
        $this->assertEquals(LegacySalesApp::summary(), $summary, 'the same as when all the rows were read');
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

        // the rows at the edges: no amount, a next action on the last day and the day after, won
        // next month, an order without status and later this month, an invoice without due date
        $this->row(SalesApp::DEAL, ['deal_name' => 'E-no-amount', 'stage' => 'proposal', 'next_action_date' => '2027-06-22', 'owner' => 1]);
        $this->row(SalesApp::DEAL, ['deal_name' => 'E-day-after', 'stage' => 'lead', 'expected_amount' => 12.5, 'next_action_date' => '2027-06-23', 'owner' => 1]);
        $this->row(SalesApp::DEAL, ['deal_name' => 'E-late', 'stage' => 'quote', 'expected_amount' => 0.5, 'next_action_date' => '2027-01-02', 'owner' => 1]);
        $this->row(SalesApp::DEAL, ['deal_name' => 'E-won-next', 'stage' => 'won', 'expected_amount' => 80, 'won_date' => '2027-07-01', 'owner' => 1]);
        $this->row(SalesApp::DEAL, ['deal_name' => 'E-won-last', 'stage' => 'won', 'expected_amount' => 90, 'won_date' => '2027-06-30', 'owner' => 1]);
        $this->row(SalesApp::ORDER, ['order_no' => 'O-4', 'order_date' => '2027-06-30', 'total' => 250]);
        $this->row(SalesApp::ORDER, ['order_no' => 'O-5', 'order_date' => '2027-01-01', 'status' => 'received', 'total' => 125]);
        $this->row(SalesApp::INVOICE, ['invoice_no' => 'I-4', 'status' => 'overdue', 'total' => 75]);
        $this->assertEquals(LegacySalesApp::summary(), SalesApp::summary(), 'the same with the rows at the edges');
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
