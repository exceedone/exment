<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FeaturePacks;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The general affairs pack (Features::GENERAL_AFFAIRS): off at first, nothing installed; turning
 * it on installs its tables, menu, notify and role groups; installing again makes nothing twice.
 * The tables are made outside a transaction, so the test takes them away itself.
 */
class GeneralAffairsFeatureTest extends FeatureTestBase
{
    protected const TABLES = ['general_resource', 'general_booking', 'general_filing', 'general_inspection'];

    protected const GROUPS = ['general_admin_group', 'general_member_group'];


    /** @var mixed the features as they were (the pack writes there that it is installed) */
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
        RoleGroup::query()->whereIn('role_group_name', static::GROUPS)->get()->each(function ($group) {
            RoleGroupPermission::query()->where('role_group_id', $group->id)->delete();
            $group->delete();
        });
        Menu::query()->whereIn('menu_name', array_merge(['general'], static::TABLES))->delete();
        $config = json_decode((string) file_get_contents(exment_package_path('templates/general_pack/config.json')), true);
        Notify::query()->whereIn('suuid', array_column($config['notifies'], 'suuid'))->delete();
        System::clearCache();
    }

    public function testItIsOffUntilItIsTurnedOn(): void
    {
        $this->assertTrue(Features::exists(Features::GENERAL_AFFAIRS));
        $this->assertSame('general_pack', Features::pack(Features::GENERAL_AFFAIRS));
        $this->assertContains(Features::GENERAL_AFFAIRS, FeaturePacks::keys());
        $this->assertFalse(Features::enabled(Features::GENERAL_AFFAIRS));
        foreach (static::TABLES as $name) {
            $this->assertNull(CustomTable::getEloquent($name), $name);
        }
    }

    public function testTurningItOnInstallsThePack(): void
    {
        FeaturePacks::turnOn(Features::GENERAL_AFFAIRS);
        System::clearCache();
        Features::reset();

        $this->assertTrue(Features::enabled(Features::GENERAL_AFFAIRS));
        $this->assertNotNull(FeaturePacks::installedAt(Features::GENERAL_AFFAIRS));
        foreach (static::TABLES as $name) {
            $table = CustomTable::getEloquent($name);
            $this->assertNotNull($table, $name);
            $this->assertTrue(\Schema::hasTable(getDBTableName($table)), $name);
        }
        $this->assertSame(static::GROUPS, RoleGroup::query()->whereIn('role_group_name', static::GROUPS)->orderBy('id')->pluck('role_group_name')->all());
        $parent = Menu::query()->where('menu_name', 'general')->where('menu_type', 'parent_node')->first();
        $this->assertNotNull($parent);
        $this->assertSame(4, Menu::query()->where('parent_id', $parent->id)->count());
        $filing = CustomTable::getEloquent('general_filing');
        $this->assertSame(1, Notify::query()->where('target_id', $filing->id)->count(), 'the notice before the due date');
        $this->assertSame(1, Notify::query()->where('target_id', CustomTable::getEloquent('general_inspection')->id)->count(), 'the notice before the inspection');

        // a booking refers to a room
        $room = CustomTable::getEloquent('general_resource')->getValueModel();
        $room->setValue(['resource_name' => 'Room A', 'resource_type' => 'room', 'active' => 1]);
        $room->save();
        $booking = CustomTable::getEloquent('general_booking')->getValueModel();
        $booking->setValue(['resource' => $room->id, 'title' => 'Meeting', 'start_at' => '2027-06-15 10:00:00', 'end_at' => '2027-06-15 11:00:00']);
        $booking->save();
        $this->assertSame(intval($room->id), intval($booking->getValue('resource')->id));
    }

    public function testInstallingAgainMakesNothingTwice(): void
    {
        FeaturePacks::turnOn(Features::GENERAL_AFFAIRS);
        System::clearCache();
        $count = fn () => [
            CustomTable::query()->whereIn('table_name', static::TABLES)->count(),
            RoleGroup::query()->whereIn('role_group_name', static::GROUPS)->count(),
            Menu::query()->whereIn('menu_name', array_merge(['general'], static::TABLES))->count(),
        ];
        $before = $count();
        FeaturePacks::install(Features::GENERAL_AFFAIRS);
        System::clearCache();
        $this->assertSame([4, 2, 5], $before);
        $this->assertSame($before, $count());
    }
}
