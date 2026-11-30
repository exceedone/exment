<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Dashboard;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FeaturePacks;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Sales\InvoiceSchedules;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The invoices made every month (ISS02990, S6): a schedule of the sales pack makes a draft invoice
 * on its day (the end of the month here), with its lines, its totals and its due date; once a
 * date; the dates missed are made in one run; nothing after its end date, nor while it is
 * stopped; made the days before it says; who made it is told. The pack is made and removed again.
 */
class SalesInvoiceScheduleTest extends FeatureTestBase
{
    protected const TABLES = ['sales_customer', 'sales_customer_contact', 'sales_deal', 'sales_quote', 'sales_quote_detail', 'sales_contract',
        'sales_activity', 'sales_item', 'sales_order', 'sales_delivery', 'sales_invoice', 'sales_receipt', 'sales_order_detail',
        'sales_delivery_detail', 'sales_invoice_detail', 'sales_invoice_schedule', 'sales_invoice_schedule_detail'];

    /** @var mixed the setting of the features before the test */
    protected $features;

    /** @var array<int, array<string, mixed>> the counters of the numbers before the test (an invoice made takes a number) */
    protected array $sequences = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->removePack();
        // the notices a run before left (this test is not rolled back)
        NotifyNavbar::query()->withoutGlobalScopes()->whereIn('parent_type', ['sales_invoice', InvoiceSchedules::TABLE])->delete();
        $this->sequences = \DB::table('document_number_sequences')->get()->map(fn ($row) => (array) $row)->all();
        $this->features = System::features();
        config(['exment.features_locked' => '']);
        Features::reset();
        FeaturePacks::turnOn(Features::SALES);
        Features::save([InvoiceSchedules::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        $this->removePack();
        NotifyNavbar::query()->withoutGlobalScopes()->whereIn('parent_type', ['sales_invoice', InvoiceSchedules::TABLE])->delete();
        \DB::table(InvoiceSchedules::RUNS)->delete();
        // the numbers as they were: the tests after this one count from their first number
        \DB::table('document_number_sequences')->delete();
        foreach ($this->sequences as $row) {
            \DB::table('document_number_sequences')->insert($row);
        }
        System::features($this->features);
        System::clearCache();
        Features::reset();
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

    /**
     * @param array<string, mixed> $values
     */
    protected function schedule(array $values): CustomValue
    {
        $customer = CustomTable::getEloquent('sales_customer')->getValueModel();
        $customer->setValue(['customer_name' => '株式会社お客様', 'customer_type' => 'customer']);
        $customer->save();
        $schedule = CustomTable::getEloquent('sales_invoice_schedule')->getValueModel();
        $schedule->setValue($values + [
            'schedule_name' => '保守料',
            'customer' => $customer->id,
            'subject' => 'システム保守',
            'start_date' => '2026-12-01',
            'invoice_day' => 'end',
            'interval_months' => 1,
            'due_months' => 1,
            'due_day' => 'end',
            'create_days_before' => 0,
            'active' => 1,
        ]);
        $schedule->save();
        foreach ([['保守', 2, 1000, 10], ['お弁当', 1, 500, 8]] as [$name, $qty, $price, $rate]) {
            $line = CustomTable::getEloquent('sales_invoice_schedule_detail')->getValueModel();
            $line->parent_id = $schedule->id;
            $line->parent_type = 'sales_invoice_schedule';
            $line->setValue(['item_name' => $name, 'quantity' => $qty, 'unit_price' => $price, 'amount' => $qty * $price, 'tax_rate' => $rate]);
            $line->save();
        }
        return $schedule;
    }

    /**
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    protected function invoices()
    {
        return CustomTable::getEloquent('sales_invoice')->getValueQuery()->withoutGlobalScopes()->orderBy('id')->get();
    }

    public function testInvoicesOnTheirDays(): void
    {
        $schedule = $this->schedule([]);
        $this->assertSame('2026-12-31', InvoiceSchedules::nextDate($schedule)?->toDateString());

        // the day before: nothing
        $this->assertSame(['made' => 0, 'failed' => 0], InvoiceSchedules::run(Carbon::parse('2026-12-30')));
        // its day: a draft invoice with its lines, totals and due date
        $this->assertSame(['made' => 1, 'failed' => 0], InvoiceSchedules::run(Carbon::parse('2026-12-31')));
        $invoices = $this->invoices();
        $this->assertCount(1, $invoices);
        $invoice = $invoices->first();
        $this->assertSame('2026-12-31', strval(array_get($invoice->value, 'invoice_date')));
        $this->assertSame('2027-01-31', strval(array_get($invoice->value, 'due_date')));
        $this->assertSame('draft', strval(array_get($invoice->value, 'status')));
        $this->assertSame('システム保守', strval(array_get($invoice->value, 'subject')));
        $lines = CustomTable::getEloquent('sales_invoice_detail')->getValueQuery()->withoutGlobalScopes()->where('parent_id', $invoice->id)->get();
        $this->assertCount(2, $lines);
        // 2000 at 10% + 500 at 8%: 2200 + 540
        $this->assertSame(2740, intval(array_get($invoice->value, 'total')));
        $schedule = CustomTable::getEloquent('sales_invoice_schedule')->getValueModel($schedule->id);
        $this->assertSame('2027-01-31', strval(array_get($schedule->value, 'next_date')));
        $this->assertSame(strval($invoice->id), strval(array_get($schedule->value, 'last_invoice')));
        // who made the schedule is told
        $this->assertSame(1, NotifyNavbar::query()->where('parent_type', 'sales_invoice')->where('parent_id', $invoice->id)->count());

        // once a date
        $this->assertSame(0, InvoiceSchedules::run(Carbon::parse('2026-12-31'))['made']);
        // the job did not run for a while: only the latest period (March), January and February passed over and told
        $this->assertSame(1, InvoiceSchedules::run(Carbon::parse('2027-03-31'))['made']);
        $this->assertSame(['2026-12-31', '2027-03-31'],
            $this->invoices()->map(fn ($value) => strval(array_get($value->value, 'invoice_date')))->all());
        $march = $this->invoices()->last();
        $notice = NotifyNavbar::query()->where('parent_type', 'sales_invoice')->where('parent_id', $march->id)->value('notify_body');
        $this->assertStringContainsString('2', strval($notice));
        // made by who made the schedule
        $this->assertSame(intval($this->adminId()), intval($march->created_user_id));

        // each period once in the database: a period made already (a run at the same time) is not made again
        $this->assertSame(2, \DB::table(InvoiceSchedules::RUNS)->where('schedule_id', $schedule->id)->count());
        $this->assertSame(0, \DB::table(InvoiceSchedules::RUNS)->where('schedule_id', $schedule->id)->whereNull('invoice_id')->count());
        \DB::table(InvoiceSchedules::RUNS)->insert(['schedule_id' => $schedule->id, 'period' => '2027-04-30', 'created_at' => now()]);
        $this->assertSame(0, InvoiceSchedules::run(Carbon::parse('2027-04-30'))['made']);
        $this->assertCount(2, $this->invoices());
        $this->assertSame('2027-05-31', strval(array_get((array) CustomTable::getEloquent('sales_invoice_schedule')->getValueQuery()->withoutGlobalScopes()->whereKey($schedule->id)->first()->value, 'next_date')));

        // the end date: nothing after it (read again: the model kept by the table is the one of before)
        /** @var CustomValue $schedule */
        $schedule = CustomTable::getEloquent('sales_invoice_schedule')->getValueQuery()->withoutGlobalScopes()->whereKey($schedule->id)->first();
        $schedule->setValue('end_date', '2027-05-15');
        $schedule->save();
        $saved = CustomTable::getEloquent('sales_invoice_schedule')->getValueQuery()->withoutGlobalScopes()->whereKey($schedule->id)->first();
        $this->assertSame('2027-05-15', substr(strval(array_get((array) $saved->value, 'end_date')), 0, 10), strval(json_encode($saved->value)));
        $this->assertSame(0, InvoiceSchedules::run(Carbon::parse('2027-06-30'))['made']);
    }

    public function testStoppedAndMadeBefore(): void
    {
        $schedule = $this->schedule(['invoice_day' => '10', 'create_days_before' => 5, 'active' => 0]);
        // stopped: nothing
        $this->assertSame(0, InvoiceSchedules::run(Carbon::parse('2026-12-10'))['made']);
        // used again: made 5 days before the 10th
        $schedule->setValue('active', 1);
        $schedule->save();
        $this->assertSame(0, InvoiceSchedules::run(Carbon::parse('2026-12-04'))['made']);
        $this->assertSame(1, InvoiceSchedules::run(Carbon::parse('2026-12-05'))['made']);
        $this->assertSame('2026-12-10', strval(array_get($this->invoices()->first()->value, 'invoice_date')));

        // the feature off: nothing
        Features::save([InvoiceSchedules::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        $this->assertSame(['made' => 0, 'failed' => 0], InvoiceSchedules::run(Carbon::parse('2027-01-31')));
    }

    /**
     * The notices of a schedule that made nothing, to a user (read again each time).
     *
     * @phpstan-impure
     */
    protected function deniedNotices(int $scheduleId, int $userId): int
    {
        return NotifyNavbar::query()->withoutGlobalScopes()->where('parent_type', InvoiceSchedules::TABLE)
            ->where('parent_id', $scheduleId)->where('target_user_id', $userId)->count();
    }

    protected function adminId(): int
    {
        return intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id);
    }

    public function testASchedulInTheTrashMakesNothing(): void
    {
        $schedule = $this->schedule([]);
        $schedule->delete();
        $this->assertSame(['made' => 0, 'failed' => 0], InvoiceSchedules::run(Carbon::parse('2026-12-31')));
        $this->assertCount(0, $this->invoices());
    }

    public function testAMakerWhoMayNotMakeInvoicesIsToldOnce(): void
    {
        // a schedule made by a user who may not make invoices (not in the sales role group)
        $user2 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->be($user2);
        System::clearRequestSession();
        $this->assertNotTrue(CustomTable::getEloquent('sales_invoice')->enableCreate(true), 'the test data: user2 may not make invoices');
        $schedule = $this->schedule([]);
        $this->assertSame(intval($user2->base_user_id), intval($schedule->created_user_id));
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();

        $this->assertSame(0, InvoiceSchedules::run(Carbon::parse('2026-12-31'))['made']);
        $this->assertCount(0, $this->invoices());
        $this->assertSame(1, $this->deniedNotices(intval($schedule->id), intval($user2->base_user_id)));
        // not again while it is unread
        InvoiceSchedules::run(Carbon::parse('2027-01-01'));
        $this->assertSame(1, $this->deniedNotices(intval($schedule->id), intval($user2->base_user_id)));
    }
}
