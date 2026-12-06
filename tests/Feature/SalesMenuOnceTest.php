<?php

namespace Exceedone\Exment\Tests\Feature;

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
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The menu of the pack "Sales" once (7.3.0): two saves of Feature management at once installed the
 * pack twice, both made the parent 「営業・顧客」 and the items (at the same second). Now one install
 * of a pack at a time, and a migration keeps once the menus made twice.
 *
 * The pack makes tables (DDL commits): no DatabaseTransactions; tearDown removes the pack and puts
 * back the features, as SalesFeatureTest.
 */
class SalesMenuOnceTest extends FeatureTestBase
{
    protected const TABLES = ['sales_customer', 'sales_customer_contact', 'sales_deal', 'sales_quote', 'sales_quote_detail', 'sales_contract', 'sales_activity',
        'sales_item', 'sales_order', 'sales_delivery', 'sales_invoice', 'sales_receipt', 'sales_order_detail', 'sales_delivery_detail', 'sales_invoice_detail', 'sales_invoice_schedule', 'sales_invoice_schedule_detail'];
    protected const MENUS = ['sales', 'sales_dashboard', 'sales_customer', 'sales_deal', 'sales_quote', 'sales_contract', 'sales_activity',
        'sales_order', 'sales_delivery', 'sales_invoice', 'sales_invoice_schedule', 'sales_receipt', 'sales_item'];

    /** @var mixed */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->removePack();
        $this->features = System::features();
        Features::reset();
        config(['exment.features_locked' => '']);
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        FeaturePacks::$lockWaitSeconds = 600;
        \Cache::lock(FeaturePacks::LOCK_PREFIX . Features::SALES)->forceRelease();
        $this->removePack();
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
        Menu::query()->whereIn('menu_name', static::MENUS)->delete();
        Notify::query()->where('suuid', 'e5967aaf67c9ae4b4398')->delete();
        System::clearCache();
    }

    /**
     * How many of each menu of the pack.
     *
     * @return array<string, int>
     */
    protected function counts(): array
    {
        $counts = [];
        foreach (static::MENUS as $name) {
            $counts[$name] = Menu::query()->where('menu_name', $name)->count();
        }
        return $counts;
    }

    protected function assertOnce(string $when): void
    {
        System::clearCache();
        $this->assertSame(array_fill_keys(static::MENUS, 1), $this->counts(), $when);
        $parent = Menu::query()->where('menu_name', 'sales')->firstOrFail();
        $this->assertSame(12, Menu::query()->where('parent_id', $parent->id)->count(), $when . ': the items under the parent');
    }

    public function testTwiceOnThenOffAndOnAgain(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        $this->assertOnce('on');
        FeaturePacks::install(Features::SALES);
        $this->assertOnce('installed again');
        FeaturePacks::turnOff(Features::SALES);
        FeaturePacks::turnOn(Features::SALES);
        $this->assertOnce('off, then on');
    }

    public function testAnInstallStoppedOnTheWayIsDoneAgainOnce(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        // as if it stopped on the way: a menu item and the link to the dashboard not made
        Menu::query()->whereIn('menu_name', ['sales_activity', 'sales_dashboard'])->delete();
        System::clearCache();
        FeaturePacks::install(Features::SALES);
        $this->assertOnce('done again');
    }

    public function testASecondInstallWaitsForTheFirst(): void
    {
        // the first install holds the lock: the second waits, and gives up after its time
        $lock = \Cache::lock(FeaturePacks::LOCK_PREFIX . Features::SALES, 60);
        $this->assertTrue($lock->get());
        FeaturePacks::$lockWaitSeconds = 1;
        try {
            FeaturePacks::install(Features::SALES);
            $this->fail('two installs of the pack at once');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('another install', $e->getMessage());
        } finally {
            $lock->release();
        }
        $this->assertSame(array_fill_keys(static::MENUS, 0), $this->counts());

        // the first is over: the second goes on
        FeaturePacks::install(Features::SALES);
        $this->assertOnce('after the first');
    }

    public function testTheMigrationKeepsOnceTheMenusMadeTwice(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        $parent = Menu::query()->where('menu_name', 'sales')->firstOrFail();
        // as on a site where two installs ran at once: a second parent with nothing under it, the
        // items twice under the first (the same values), the dashboard link with another order
        $table = config('admin.database.menu_table', 'admin_menu');
        $second = DB::table($table)->insertGetId(collect((array)DB::table($table)->where('id', $parent->id)->first())->except('id')->all());
        foreach (Menu::query()->where('parent_id', $parent->id)->get() as $item) {
            if ($item->menu_name === 'sales_quote') {
                continue;
            }
            $row = collect((array)DB::table($table)->where('id', $item->id)->first())->except('id')->all();
            $row['order'] = intval($row['order']) + 1;
            DB::table($table)->insert($row);
        }
        // an item an administrator renamed stays, as one under the second parent
        $renamed = collect((array)DB::table($table)->where('menu_name', 'sales_deal')->first())->except('id')->all();
        $renamed['title'] = 'Deals (ours)';
        $renamedId = DB::table($table)->insertGetId($renamed);
        $moved = collect((array)DB::table($table)->where('menu_name', 'sales_contract')->first())->except('id')->all();
        $moved['parent_id'] = $second;
        $movedId = DB::table($table)->insertGetId($moved);
        System::clearCache();
        $this->assertSame(2, Menu::query()->where('menu_name', 'sales')->count());

        $migration = require base_path('vendor/exceedone/exment/database/migrations/2026_12_15_000000_merge_menus_made_twice_by_a_pack.php');
        $migration->up();
        System::clearCache();

        $this->assertSame(1, Menu::query()->where('menu_name', 'sales')->count());
        $this->assertFalse(Menu::query()->whereKey($second)->exists());
        $this->assertSame(1, Menu::query()->where('menu_name', 'sales_customer')->count());
        $this->assertSame(1, Menu::query()->where('menu_name', 'sales_dashboard')->count());
        $this->assertSame(1, Menu::query()->where('menu_name', 'sales_quote')->count());
        // the renamed one stays; the one under the second parent goes under the first, and is the
        // same as the one there: kept once
        $this->assertTrue(Menu::query()->whereKey($renamedId)->exists());
        $this->assertSame(2, Menu::query()->where('menu_name', 'sales_deal')->count());
        $this->assertFalse(Menu::query()->whereKey($movedId)->exists());
        $this->assertSame(1, Menu::query()->where('menu_name', 'sales_contract')->count());
        $this->assertSame(13, Menu::query()->where('parent_id', $parent->id)->count());

        // run again: nothing more
        $before = Menu::query()->whereIn('menu_name', static::MENUS)->orderBy('id')->pluck('id')->all();
        $migration->up();
        System::clearCache();
        $this->assertSame($before, Menu::query()->whereIn('menu_name', static::MENUS)->orderBy('id')->pluck('id')->all());
    }

    public function testThePageSendsTheSaveOnce(): void
    {
        $this->get(admin_url('feature'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertSee('form.dataset.sending', false);
    }
}
