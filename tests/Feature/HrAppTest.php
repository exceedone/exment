<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\HrApp;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\Feature\Support\LegacyBoards\LegacyHrApp;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The page of the people (HrApp): the headcount by state, department and type (not the retired),
 * the joining and leaving to come, the contracts and qualifications due; personal data: only the
 * rows the viewer may read (none without the role, only the shared rows with "view"); off at
 * first; a button on the lists of the pack.
 */
class HrAppTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const GROUP = 'hr_app_test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->turn(true);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    protected function tearDown(): void
    {
        // made after the tables of the template (MySQL ends the transaction there): taken away here
        RoleGroup::query()->where('role_group_name', static::GROUP)->get()->each(function ($group) {
            RoleGroupPermission::query()->where('role_group_id', $group->id)->delete();
            RoleGroupUserOrganization::query()->where('role_group_id', $group->id)->delete();
            $group->delete();
        });
        \DB::table('custom_value_authoritables')->where('parent_type', HrApp::EMPLOYEE)->delete();
        $this->turn(false);
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function login(string $loginId): LoginUser
    {
        System::clearCache();
        System::clearRequestSession();
        $user = LoginUser::findOrFail($loginId);
        $this->be($user);
        return $user;
    }

    protected function turn(bool $on): void
    {
        Features::save([HrApp::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function installPack(): void
    {
        if (!CustomTable::getEloquent(HrApp::EMPLOYEE)) {
            (new TemplateImporter())->importTemplate([json_encode(['template_type' => 'local', 'template_name' => 'hr_pack'])]);
            System::clearCache();
        }
        foreach (['hr_procedure_task', HrApp::PROCEDURE, HrApp::EMPLOYEE] as $name) {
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

    /**
     * The people of the tests, made by the administrator.
     *
     * @return array<string, int>
     */
    protected function people(): array
    {
        $this->installPack();
        return [
            'contract' => $this->row(HrApp::EMPLOYEE, ['employee_no' => 'E-CONTRACT', 'employment_type' => 'contract', 'status' => 'active', 'join_date' => '2026-04-01', 'contract_end' => '2027-07-01']),
            'qualified' => $this->row(HrApp::EMPLOYEE, ['employee_no' => 'E-QUALIFIED', 'employment_type' => 'regular', 'status' => 'active', 'join_date' => '2020-04-01', 'qualification' => 'Forklift', 'qualification_expiry' => '2027-06-01']),
            'leave' => $this->row(HrApp::EMPLOYEE, ['employee_no' => 'E-LEAVE', 'employment_type' => 'regular', 'status' => 'leave', 'join_date' => '2019-04-01', 'contract_end' => '2028-01-01']),
            'retired' => $this->row(HrApp::EMPLOYEE, ['employee_no' => 'E-RETIRED', 'employment_type' => 'part_time', 'status' => 'retired', 'join_date' => '2018-04-01', 'contract_end' => '2027-06-20']),
            'join' => $this->row(HrApp::PROCEDURE, ['title' => 'Join', 'procedure_type' => 'join', 'person_name' => 'P-JOIN', 'scheduled_date' => '2027-07-01', 'status' => 'todo']),
            'leaving' => $this->row(HrApp::PROCEDURE, ['title' => 'Leave', 'procedure_type' => 'leave', 'person_name' => 'P-LEAVING', 'scheduled_date' => '2027-06-10', 'status' => 'doing']),
            'done' => $this->row(HrApp::PROCEDURE, ['title' => 'Done', 'procedure_type' => 'join', 'person_name' => 'P-DONE', 'scheduled_date' => '2027-06-20', 'status' => 'done']),
            'far' => $this->row(HrApp::PROCEDURE, ['title' => 'Far', 'procedure_type' => 'join', 'person_name' => 'P-FAR', 'scheduled_date' => '2027-09-01', 'status' => 'todo']),
            'transfer' => $this->row(HrApp::PROCEDURE, ['title' => 'Transfer', 'procedure_type' => 'transfer', 'person_name' => 'P-TRANSFER', 'scheduled_date' => '2027-06-20', 'status' => 'todo']),
        ];
    }

    public function testTheFiguresAndTheLists(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-06-15 10:00'));
        $ids = $this->people();

        $summary = HrApp::summary();
        $this->assertEquals(LegacyHrApp::summary(), $summary, 'the same as when all the rows were read');
        $this->assertSame(3, $summary['people']['count'], 'not the retired');
        $this->assertSame(['active' => 2, 'leave' => 1], $summary['people']['states']);
        $this->assertSame(3, array_sum($summary['people']['by_department']));
        $this->assertSame(['contract_end', 'qualification_expiry'], $summary['people']['due_columns']);
        $this->assertSame([[$ids['qualified'], 'qualification_expiry', true, 'Forklift'], [$ids['contract'], 'contract_end', false, $summary['people']['due'][1]['detail']]], array_map(fn ($r) => [$r['id'], $r['kind'], $r['late'], $r['detail']], $summary['people']['due']));
        $this->assertSame([$ids['leaving'], $ids['join']], array_column($summary['plans']['list'], 'id'), 'not done, within 30 days, joining and leaving only');
        $this->assertSame([1, 1], [$summary['plans']['join'], $summary['plans']['leave']]);

        $this->get(admin_url('hr_board'))->assertOk()
            ->assertSee('data-hr-tile="count"', false)
            ->assertSee('data-hr-plan="' . $ids['leaving'] . '"', false)
            ->assertSee('data-hr-due="' . $ids['qualified'] . '-qualification_expiry"', false)
            ->assertSee('E-CONTRACT')->assertDontSee('E-RETIRED');
        $this->get(admin_url('data/' . HrApp::EMPLOYEE))->assertOk()->assertSee('id="hr-app-open"', false);
    }

    /** Personal data: a person without the role sees nothing of the pack. */
    public function testNothingWithoutTheRole(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-06-15 10:00'));
        $this->people();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        // a page of an error ends the request (exit): asked as ajax
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);

        $this->assertSame(['people' => null, 'plans' => null], HrApp::summary());
        $this->get(admin_url('hr_board'))->assertOk()
            ->assertSee('id="hr-app-none"', false)
            ->assertDontSee('data-hr-tile', false)
            ->assertDontSee('E-CONTRACT')->assertDontSee('P-JOIN');
    }

    /** Personal data: with "view" (not "view all"), only the rows shared with the person count. */
    public function testOnlyTheRowsSharedWithAViewer(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-06-15 10:00'));
        $ids = $this->people();
        // user2: a plain user (user1 is in the group of the data administrators, who read every row)
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $group = RoleGroup::create(['role_group_name' => static::GROUP, 'role_group_view_name' => 'hr app test']);
        RoleGroupPermission::create([
            'role_group_id' => $group->id, 'role_group_permission_type' => RoleType::TABLE,
            'role_group_target_id' => CustomTable::getEloquent(HrApp::EMPLOYEE)->id, 'permissions' => [Permission::CUSTOM_VALUE_VIEW],
        ]);
        $member = new RoleGroupUserOrganization();
        $member->role_group_id = $group->id;
        $member->role_group_user_org_type = 'user';
        $member->role_group_target_id = $user->base_user_id;
        $member->save();
        \DB::table('custom_value_authoritables')->insert([
            'parent_type' => HrApp::EMPLOYEE, 'parent_id' => $ids['qualified'], 'authoritable_type' => Permission::CUSTOM_VALUE_VIEW,
            'authoritable_user_org_type' => 'user', 'authoritable_target_id' => $user->base_user_id,
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);

        $summary = HrApp::summary();
        $this->assertEquals(LegacyHrApp::summary(), $summary, 'the same as when all the rows were read');
        $this->assertSame(1, $summary['people']['count'], 'the shared row only');
        $this->assertSame([$ids['qualified']], array_column($summary['people']['due'], 'id'));
        $this->assertNull($summary['plans'], 'no role on the procedures');
        $this->get(admin_url('hr_board'))->assertOk()
            ->assertSee('E-QUALIFIED')
            ->assertDontSee('E-CONTRACT')->assertDontSee('E-LEAVE')->assertDontSee('P-JOIN')
            ->assertDontSee('id="hr-app-plans"', false);
    }

    /** The pages of the packs open for a plain user (not only for the system administrators). */
    public function testThePagesOfThePacksOpenForAUser(): void
    {
        $this->installPack();
        $keys = [\Exceedone\Exment\Services\ContractApp::FEATURE, \Exceedone\Exment\Services\SalesApp::FEATURE, \Exceedone\Exment\Services\AssetApp::FEATURE];
        Features::save(array_fill_keys($keys, ['enabled' => true, 'role_groups' => null]));
        Features::reset();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        try {
            foreach (['hr_board', 'contracts', 'sales_board', 'asset_board'] as $endpoint) {
                $this->get(admin_url($endpoint))->assertOk();
            }
        } finally {
            Features::save(array_fill_keys($keys, ['enabled' => false, 'role_groups' => null]));
            Features::reset();
        }
    }

    public function testOffAtFirst(): void
    {
        $this->installPack();
        $this->turn(false);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('hr_board'))->assertNotFound();
        $this->get(admin_url('data/' . HrApp::EMPLOYEE))->assertOk()->assertDontSee('id="hr-app-open"', false);
    }
}
