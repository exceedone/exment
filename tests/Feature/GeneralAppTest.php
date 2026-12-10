<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FeaturePacks;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\GeneralApp;
use Exceedone\Exment\Tests\Feature\Support\LegacyBoards\LegacyGeneralApp;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The page of general affairs (GeneralApp): the bookings of today, in use now and of the next 7
 * days; the filings not done due within 60 days or past; the staff see the bookings and not the
 * filings; off at first; a button on the lists of the pack. The pack is made outside a
 * transaction, so the test takes it away itself.
 */
class GeneralAppTest extends FeatureTestBase
{
    protected const TABLES = ['general_resource', 'general_booking', 'general_filing', 'general_inspection'];

    protected const GROUPS = ['general_admin_group', 'general_member_group'];

    /** @var mixed the features as they were */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->removePack();
        $this->features = System::features();
        config(['exment.features_locked' => '']);
        FeaturePacks::turnOn(Features::GENERAL_AFFAIRS);
        $this->turn(true);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    protected function tearDown(): void
    {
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
        RoleGroup::query()->whereIn('role_group_name', static::GROUPS)->get()->each(function ($group) {
            RoleGroupPermission::query()->where('role_group_id', $group->id)->delete();
            RoleGroupUserOrganization::query()->where('role_group_id', $group->id)->delete();
            $group->delete();
        });
        Menu::query()->whereIn('menu_name', array_merge(['general'], static::TABLES))->delete();
        $config = json_decode((string) file_get_contents(exment_package_path('templates/general_pack/config.json')), true);
        Notify::query()->whereIn('suuid', array_column($config['notifies'], 'suuid'))->delete();
        System::clearCache();
    }

    protected function login(string $loginId): void
    {
        System::clearCache();
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail($loginId));
    }

    protected function turn(bool $on): void
    {
        Features::save([GeneralApp::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /** @param array<string, mixed> $values */
    protected function row(string $name, array $values): int
    {
        $value = CustomTable::getEloquent($name)->getValueModel();
        $value->setValue($values);
        $value->save();
        return intval($value->id);
    }

    /** @return array<string, int> */
    protected function data(): array
    {
        $room = $this->row(GeneralApp::RESOURCE, ['resource_name' => 'Room A', 'resource_type' => 'room', 'active' => 1]);
        $this->row(GeneralApp::RESOURCE, ['resource_name' => 'Old car', 'resource_type' => 'vehicle', 'active' => 0]);
        return [
            'now' => $this->row(GeneralApp::BOOKING, ['resource' => $room, 'title' => 'B-NOW', 'start_at' => '2027-06-15 09:30:00', 'end_at' => '2027-06-15 11:00:00']),
            'later' => $this->row(GeneralApp::BOOKING, ['resource' => $room, 'title' => 'B-LATER', 'start_at' => '2027-06-15 15:00:00', 'end_at' => '2027-06-15 16:00:00']),
            'soon' => $this->row(GeneralApp::BOOKING, ['resource' => $room, 'title' => 'B-SOON', 'start_at' => '2027-06-18 10:00:00', 'end_at' => '2027-06-18 11:00:00']),
            'far' => $this->row(GeneralApp::BOOKING, ['resource' => $room, 'title' => 'B-FAR', 'start_at' => '2027-06-30 10:00:00', 'end_at' => '2027-06-30 11:00:00']),
            'past' => $this->row(GeneralApp::BOOKING, ['resource' => $room, 'title' => 'B-PAST', 'start_at' => '2027-06-14 10:00:00', 'end_at' => '2027-06-14 11:00:00']),
            'late' => $this->row(GeneralApp::FILING, ['filing_name' => 'F-LATE', 'filing_type' => 'government', 'due_date' => '2027-06-10', 'status' => 'todo']),
            'due' => $this->row(GeneralApp::FILING, ['filing_name' => 'F-DUE', 'filing_type' => 'license', 'due_date' => '2027-06-25', 'status' => 'doing']),
            'later_filing' => $this->row(GeneralApp::FILING, ['filing_name' => 'F-AUGUST', 'filing_type' => 'insurance', 'due_date' => '2027-08-01', 'status' => 'todo']),
            'far_filing' => $this->row(GeneralApp::FILING, ['filing_name' => 'F-FAR', 'filing_type' => 'insurance', 'due_date' => '2027-12-01', 'status' => 'todo']),
            'done' => $this->row(GeneralApp::FILING, ['filing_name' => 'F-DONE', 'filing_type' => 'inspection', 'due_date' => '2027-06-12', 'status' => 'done']),
            'i_late' => $this->row(GeneralApp::INSPECTION, ['title' => 'I-ELEVATOR', 'target' => 'Elevator', 'cycle' => 'yearly', 'next_date' => '2027-06-01', 'owner' => 1]),
            'i_mine' => $this->row(GeneralApp::INSPECTION, ['title' => 'I-EXTINGUISHER', 'target' => 'Fire extinguishers', 'cycle' => 'half', 'next_date' => '2027-07-10', 'owner' => LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2)->base_user_id]),
            'i_far' => $this->row(GeneralApp::INSPECTION, ['title' => 'I-FAR', 'target' => 'Roof', 'cycle' => 'yearly', 'next_date' => '2027-12-01', 'owner' => 1]),
        ];
    }

    public function testTheFiguresAndTheLists(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-06-15 10:00'));
        $ids = $this->data();

        $summary = GeneralApp::summary();
        $this->assertEquals(LegacyGeneralApp::summary(), $summary, 'the same as when all the rows were read');
        $this->assertSame([2, 1, 1], [$summary['bookings']['today'], $summary['bookings']['now'], $summary['bookings']['bookable']]);
        $this->assertSame([$ids['now'], $ids['later'], $ids['soon']], array_column($summary['bookings']['list'], 'id'), 'today and the next 7 days');
        $this->assertSame([$ids['late'], $ids['due'], $ids['later_filing']], array_column($summary['filings']['list'], 'id'), 'not done, within 60 days or past');
        $this->assertSame([1, 1], [$summary['filings']['late'], $summary['filings']['soon']]);
        $this->assertSame([$ids['i_late'], $ids['i_mine']], array_column($summary['inspections']['list'], 'id'), 'within 60 days or past');
        $this->assertSame(1, $summary['inspections']['late']);

        $this->get(admin_url('general_board'))->assertOk()
            ->assertSee('data-general-tile="today"', false)
            ->assertSee('data-general-booking="' . $ids['now'] . '"', false)
            ->assertSee('data-general-filing="' . $ids['late'] . '"', false)
            ->assertSee('data-general-inspection="' . $ids['i_late'] . '"', false)
            ->assertDontSee('B-FAR')->assertDontSee('F-DONE');
        $this->get(admin_url('data/' . GeneralApp::BOOKING))->assertOk()->assertSee('id="general-app-open"', false);
    }

    /** The staff (the role group of the pack): the bookings, not the filings. */
    public function testTheStaffSeeTheBookingsNotTheFilings(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-06-15 10:00'));
        // in the group first: a row is shared with its owner only when the owner may use the table
        $member = new RoleGroupUserOrganization();
        $member->role_group_id = RoleGroup::query()->where('role_group_name', 'general_member_group')->value('id');
        $member->role_group_user_org_type = 'user';
        $member->role_group_target_id = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2)->base_user_id;
        $member->save();
        System::clearCache();
        System::clearRequestSession();
        $ids = $this->data();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);

        $summary = GeneralApp::summary();
        $this->assertEquals(LegacyGeneralApp::summary(), $summary, 'the same as when all the rows were read');
        $this->assertSame(2, $summary['bookings']['today']);
        $this->assertNull($summary['filings'], 'the staff do not see the filings');
        $this->assertSame(['I-EXTINGUISHER'], array_column($summary['inspections']['list'], 'title'), 'the inspections they own only');
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('general_board'))->assertOk()
            ->assertSee('B-NOW')
            ->assertDontSee('F-LATE')->assertDontSee('id="general-app-filings"', false)
            ->assertSee('data-general-inspection="' . $ids['i_mine'] . '"', false)->assertDontSee('I-ELEVATOR');
    }

    public function testOffAtFirst(): void
    {
        $this->turn(false);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('general_board'))->assertNotFound();
        $this->get(admin_url('data/' . GeneralApp::BOOKING))->assertOk()->assertDontSee('id="general-app-open"', false);
    }
}
