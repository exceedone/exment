<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\AccountStatusLog;
use Exceedone\Exment\Model\LoginLog;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AccountGate;
use Exceedone\Exment\Services\AccountInactivity;
use Exceedone\Exment\Services\AccountSuspensions;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;

/**
 * The accounts not used and stopped (ISS00151, stage 1): a stopped account may not come in by any
 * door (AccountGate) and comes back; the last system administrator is never stopped; the nightly
 * care tells first, stops after, counts again after a sign-in, and does not count the
 * administrators; off at first.
 */
class AccountInactivityTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<int, int> the logins stopped before the test (physical-only users: see tearDown) */
    protected $stoppedBefore = [];

    /** @var mixed the system administrators before the test (physical-only users: see tearDown) */
    protected $adminsBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->stoppedBefore = LoginUser::query()->whereNotNull('suspended_at')->pluck('id')->map(fn ($id) => intval($id))->all();
        $this->adminsBefore = System::system_admin_users();
        config(['exment.features_locked' => '']);
        AccountSuspensions::reset();
        $this->turn(true);
        Notification::fake();
        // the care ran long ago (the tests of the night look 400 days ahead)
        System::account_inactivity_since(Carbon::now()->subYears(5)->format('Y-m-d H:i:s'));
        $this->be($this->admin());
    }

    protected function tearDown(): void
    {
        try {
            $this->takeBackWhatWasCommitted();
        } finally {
            System::account_inactivity([]);
            System::account_inactivity_since(null);
            System::account_inactivity_ran(null);
            $this->turn(false);
            parent::tearDown();
        }
    }

    /**
     * Users without the JSON copy of their single values (EXMENT_TEST_FORCE_PHYSICAL_ONLY=all): adding the column of the
     * leaving date is an ALTER TABLE of the users, which ends the transaction of the test on MySQL, so what the test
     * changed after it stays: the logins stopped by the test are brought back and the column is taken away.
     */
    protected function takeBackWhatWasCommitted(): void
    {
        $userTable = \Exceedone\Exment\Model\CustomTable::getEloquent(\Exceedone\Exment\Enums\SystemTableName::USER);
        if (!\Exceedone\Exment\Services\Storage\ShadowlessQuery::appliesTo($userTable)) {
            return;
        }
        $column = \Exceedone\Exment\Model\CustomColumn::getEloquent('leave_date', $userTable);
        if (!($column instanceof \Exceedone\Exment\Model\CustomColumn)) {
            return;
        }
        \DB::table('login_users')->whereNotIn('id', $this->stoppedBefore)
            ->update(['suspended_at' => null, 'suspended_reason' => null, 'suspended_by' => null, 'inactivity_warned_at' => null]);
        System::system_admin_users($this->adminsBefore);
        try {
            $column->delete();
        } catch (\Throwable $e) {
            // a column left over is found again by the next test (leaveColumn)
        }
        System::clearCache();
    }

    protected function turn(bool $on): void
    {
        Features::save([AccountInactivity::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function admin(): LoginUser
    {
        return LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail();
    }

    protected function user1(): LoginUser
    {
        return LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER1)->firstOrFail();
    }

    public function testAStoppedAccountComesInByNoDoorAndComesBack(): void
    {
        $user = $this->user1();
        $this->assertTrue(AccountGate::mayEnter($user));
        AccountSuspensions::suspend($user, 'Left the company', intval($this->admin()->base_user_id));
        $user->refresh();
        $this->assertTrue(AccountSuspensions::isSuspended($user));
        $this->assertFalse(AccountGate::mayEnter($user));
        $this->assertTrue(AccountGate::refusesApi($user));
        $this->assertSame(strval(exmtrans('account_inactivity.suspended_message')), AccountGate::refusal($user));
        $this->assertSame(1, AccountStatusLog::query()->where('base_user_id', $user->base_user_id)->where('action', AccountStatusLog::SUSPENDED)->count());

        // the pages: signed out, told why
        $this->be($user);
        $this->get(admin_url())->assertRedirect(admin_url('auth/login'));

        $this->be($this->admin());
        AccountSuspensions::restore($user, 'Came back', intval($this->admin()->base_user_id));
        $this->assertTrue(AccountGate::mayEnter($user->refresh()));
        $this->assertSame(1, AccountStatusLog::query()->where('base_user_id', $user->base_user_id)->where('action', AccountStatusLog::RESTORED)->count());
    }

    /**
     * A stopped account signs in (ID and password; SAML and OAuth go the same way, under the
     * buttons of the providers): refused at once, and the login page says why, with the user name
     * still in the form.
     */
    public function testTheLoginPageSaysTheAccountIsStopped(): void
    {
        $user = $this->user1();
        AccountSuspensions::suspend($user, 'Left the company', intval($this->admin()->base_user_id));
        \Auth::guard('admin')->logout();
        $this->flushSession();

        $message = strval(exmtrans('account_inactivity.suspended_message'));
        $this->post(admin_url('auth/login'), ['username' => 'user1', 'password' => 'user1user1'])
            ->assertRedirect(admin_url('auth/login'))
            ->assertSessionHasErrors(['username' => $message])
            ->assertSessionHasInput('username', 'user1');
        // (the login page shows the errors and the old input of the session under "username")
        $this->assertGuest('admin');

        AccountSuspensions::restore($user->refresh(), 'Came back', intval($this->admin()->base_user_id));
    }

    public function testTheLastAdministratorAndOneselfAreNeverStopped(): void
    {
        $admin = $this->admin();
        $adminId = intval($admin->base_user_id);
        System::system_admin_users([$adminId]);
        System::clearCache();
        foreach ([[$adminId, null], [$adminId, $adminId]] as [$target, $by]) {
            try {
                AccountSuspensions::suspend($admin, 'test', $by);
                $this->fail('refused');
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertFalse(AccountSuspensions::isSuspended($admin->refresh()));
        // with another administrator who may come in: may be stopped by hand
        $other = intval($this->user1()->base_user_id);
        System::system_admin_users([$adminId, $other]);
        System::clearCache();
        $this->assertFalse(AccountSuspensions::isLastAdministrator($adminId));
        AccountSuspensions::suspend($this->user1(), 'test', $adminId);
        // the other one stopped: the first is the last again
        $this->assertTrue(AccountSuspensions::isLastAdministrator($adminId));
    }

    public function testAStoppedPersonIsStoppedByEveryLoginAMadeLaterOneToo(): void
    {
        $user = $this->user1();
        AccountSuspensions::suspend($user, 'Left', intval($this->admin()->base_user_id));
        // the first sign-in by SSO after: a new login of the person, stopped too
        $sso = new LoginUser();
        $sso->base_user_id = $user->base_user_id;
        $sso->login_provider = 'test_saml';
        $sso->login_type = 'saml';
        $sso->password = 'x-' . uniqid();
        $sso->save();
        $sso = LoginUser::where('id', $sso->id)->firstOrFail();
        $this->assertNotNull($sso->suspended_at);
        $this->assertFalse(AccountGate::mayEnter($sso));
        $this->assertTrue(AccountGate::refusesApi($sso));
        // a login without the mark: stopped by the person all the same
        \DB::table('login_users')->where('id', $sso->id)->update(['suspended_at' => null]);
        $this->assertFalse(AccountGate::mayEnter(LoginUser::where('id', $sso->id)->firstOrFail()));

        // bringing back needs a reason, and brings every login back
        try {
            AccountSuspensions::restore($user, ' ', intval($this->admin()->base_user_id));
            $this->fail('refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        AccountSuspensions::restore($user, 'Back', intval($this->admin()->base_user_id));
        $this->assertTrue(AccountGate::mayEnter(LoginUser::where('id', $sso->id)->firstOrFail()));
    }

    public function testAnAdministratorByARoleGroupCountsForTheLastOne(): void
    {
        $adminId = intval($this->admin()->base_user_id);
        $user = $this->user1();
        System::system_admin_users([$adminId]);
        System::clearCache();
        $this->assertTrue(AccountSuspensions::isLastAdministrator($adminId));
        // user1 gets the permission of the system by a role group
        $group = new \Exceedone\Exment\Model\RoleGroup();
        $group->role_group_name = 'sysadmins_' . uniqid();
        $group->role_group_view_name = 'System administrators';
        $group->save();
        $permission = new \Exceedone\Exment\Model\RoleGroupPermission();
        $permission->role_group_id = $group->id;
        $permission->role_group_permission_type = \Exceedone\Exment\Enums\RoleType::SYSTEM;
        $permission->role_group_target_id = null;
        $permission->permissions = [\Exceedone\Exment\Enums\Permission::SYSTEM];
        $permission->save();
        $member = new \Exceedone\Exment\Model\RoleGroupUserOrganization();
        $member->role_group_id = $group->id;
        $member->role_group_user_org_type = \Exceedone\Exment\Enums\SystemTableName::USER;
        $member->role_group_target_id = $user->base_user_id;
        $member->save();
        System::clearCache();
        $this->assertContains(intval($user->base_user_id), AccountSuspensions::administratorIds());
        $this->assertFalse(AccountSuspensions::isLastAdministrator($adminId));
        // and user1 is the last one when the setting's administrator is stopped
        AccountSuspensions::suspend($this->admin(), 'test', intval($user->base_user_id));
        $this->assertTrue(AccountSuspensions::isLastAdministrator(intval($user->base_user_id)));
        try {
            AccountSuspensions::suspend($user, 'test', null);
            $this->fail('refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(strval(exmtrans('account_inactivity.last_administrator')), $e->getMessage());
        }
    }

    public function testAGroupGivenToAnUpperOrganizationMakesAnAdministratorBelow(): void
    {
        $adminId = intval($this->admin()->base_user_id);
        $user = $this->user1();
        System::system_admin_users([$adminId]);
        System::org_joined_type_role_group(\Exceedone\Exment\Enums\JoinedOrgFilterType::ALL);
        System::clearCache();
        // an upper organization and one under it; user1 is in the lower one only
        $orgModel = getModelName(\Exceedone\Exment\Enums\SystemTableName::ORGANIZATION);
        $ids = [];
        foreach (['upper', 'lower'] as $name) {
            $org = new $orgModel();
            $org->setValue(['organization_code' => 'iss00151_' . $name . uniqid(), 'organization_name' => 'iss00151 ' . $name]);
            $org->save();
            $ids[$name] = intval($org->id);
        }
        \DB::table(getDBTableName(\Exceedone\Exment\Enums\SystemTableName::ORGANIZATION))->where('id', $ids['lower'])
            ->update([\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::ORGANIZATION, 'parent_organization') => strval($ids['upper'])]);
        $pivot = \Exceedone\Exment\Model\CustomRelation::getRelationNameByTables(\Exceedone\Exment\Enums\SystemTableName::ORGANIZATION, \Exceedone\Exment\Enums\SystemTableName::USER);
        \DB::table($pivot)->where('child_id', $user->base_user_id)->delete();
        \DB::table($pivot)->insert(['parent_id' => $ids['lower'], 'child_id' => $user->base_user_id]);
        // the permission of the system given to the upper organization
        $group = new \Exceedone\Exment\Model\RoleGroup();
        $group->role_group_name = 'upper_admins_' . uniqid();
        $group->role_group_view_name = 'Upper administrators';
        $group->save();
        $permission = new \Exceedone\Exment\Model\RoleGroupPermission();
        $permission->role_group_id = $group->id;
        $permission->role_group_permission_type = \Exceedone\Exment\Enums\RoleType::SYSTEM;
        $permission->role_group_target_id = null;
        $permission->permissions = [\Exceedone\Exment\Enums\Permission::SYSTEM];
        $permission->save();
        $member = new \Exceedone\Exment\Model\RoleGroupUserOrganization();
        $member->role_group_id = $group->id;
        $member->role_group_user_org_type = \Exceedone\Exment\Enums\SystemTableName::ORGANIZATION;
        $member->role_group_target_id = $ids['upper'];
        $member->save();
        System::clearCache();
        System::clearRequestSession();

        // user1 is an administrator through the upper organization: the setting's one is not the last
        $this->assertContains(intval($user->base_user_id), AccountSuspensions::administratorIds());
        $this->assertFalse(AccountSuspensions::isLastAdministrator($adminId));
        // the same rule as the pages of the settings: and so user1 may bring a stopped account back
        $this->be($user->refresh());
        System::clearRequestSession();
        $this->assertTrue(AccountSuspensions::isAdministratorLogin(LoginUser::where('id', $user->id)->firstOrFail()));
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get(admin_url('account_inactivity'))->assertOk();
        $this->flushHeaders();
    }

    public function testTheNightTellsFirstThenStops(): void
    {
        System::account_inactivity(['warn_days' => 30, 'stop_days' => 10, 'exclude_admins' => true, 'exclude_api' => true]);
        System::clearCache();
        $admin = $this->admin();
        $user1 = $this->user1();
        $user2 = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER2)->firstOrFail();
        $later = Carbon::now()->addDays(400);
        // user2 signs in a day before: used
        (new LoginLog())->forceFill(['login_user_id' => $user2->id, 'base_user_id' => $user2->base_user_id, 'login_name' => 'u2', 'provider' => 'pure',
            'result' => LoginLog::RESULT_SUCCESS, 'ip' => '192.0.2.1', 'created_at' => $later->copy()->subDay()])->save();

        $first = $this->night($later);
        $this->assertGreaterThanOrEqual(1, $first['warned']);
        $this->assertSame(0, $first['suspended']);
        $this->assertNotNull($user1->refresh()->inactivity_warned_at);
        $this->assertNull($user2->refresh()->inactivity_warned_at);
        // the administrators are not counted
        $this->assertNull($admin->refresh()->inactivity_warned_at);
        $this->assertFalse(AccountSuspensions::isSuspended($user1));

        // before the days after telling: not stopped
        $this->assertSame(0, $this->night($later->copy()->addDays(5))['suspended']);
        $this->assertFalse(AccountSuspensions::isSuspended($user1->refresh()));
        // after: stopped, by nobody (the night)
        $this->night($later->copy()->addDays(11));
        $this->assertTrue(AccountSuspensions::isSuspended($user1->refresh()));
        $this->assertNull($user1->suspended_by);
        $this->assertFalse(AccountSuspensions::isSuspended($admin->refresh()));
    }

    public function testNobodyIsToldBeforeTheDaysAfterTheFirstNight(): void
    {
        // a site updated from 7.2: no sign-in logged before 7.3.0; the first night counts from itself
        System::account_inactivity(['warn_days' => 30, 'stop_days' => 10]);
        System::account_inactivity_since(null);
        System::account_inactivity_ran(null);
        System::clearCache();
        $user1 = $this->user1();
        $later = Carbon::now()->addDays(400);
        $this->assertSame(0, $this->night($later)['warned']);
        $this->assertNull($user1->refresh()->inactivity_warned_at);
        $this->assertSame(0, $this->night($later->copy()->addDays(29))['warned']);
        // warn_days after the first night: told
        $this->assertGreaterThanOrEqual(1, $this->night($later->copy()->addDays(31))['warned']);
        $this->assertNotNull($user1->refresh()->inactivity_warned_at);
    }

    /**
     * A night of the care, as if it had run every night before (no gap: the counting goes on).
     *
     * @return array{warned: int, suspended: int, back: int}
     */
    protected function night(Carbon $at): array
    {
        System::account_inactivity_ran($at->copy()->subDay()->format('Y-m-d H:i:s'));
        return AccountInactivity::run($at);
    }

    public function testTurnedOffAndOnAgainCountsFromThatNight(): void
    {
        System::account_inactivity(['warn_days' => 30, 'stop_days' => 10]);
        System::account_inactivity_since(null);
        System::clearCache();
        $user1 = $this->user1();
        $later = Carbon::now()->addDays(400);
        $this->night($later);
        // off for 100 days (no night ran), then on again: counted from that night, nobody told at once
        $again = $later->copy()->addDays(100);
        $this->assertSame(0, AccountInactivity::run($again)['warned']);
        $this->assertNull($user1->refresh()->inactivity_warned_at);
        // the days after that night: told
        $this->assertGreaterThanOrEqual(1, $this->night($again->copy()->addDays(31))['warned']);
    }

    public function testASignInCountsAgain(): void
    {
        System::account_inactivity(['warn_days' => 30, 'stop_days' => 10]);
        System::clearCache();
        $user1 = $this->user1();
        $later = Carbon::now()->addDays(400);
        $this->night($later);
        $this->assertNotNull($user1->refresh()->inactivity_warned_at);
        (new LoginLog())->forceFill(['login_user_id' => $user1->id, 'base_user_id' => $user1->base_user_id, 'login_name' => 'u1', 'provider' => 'pure',
            'result' => LoginLog::RESULT_SUCCESS, 'ip' => '192.0.2.1', 'created_at' => $later->copy()->addDays(2)])->save();
        $result = $this->night($later->copy()->addDays(11));
        $this->assertGreaterThanOrEqual(1, $result['back']);
        $this->assertNull($user1->refresh()->inactivity_warned_at);
        $this->assertFalse(AccountSuspensions::isSuspended($user1));
    }

    protected function leaveColumn(): void
    {
        $userTable = \Exceedone\Exment\Model\CustomTable::getEloquent(\Exceedone\Exment\Enums\SystemTableName::USER);
        // made once: a column left by a test before (physical-only users, see tearDown) is not made twice
        if (\Exceedone\Exment\Model\CustomColumn::getEloquent('leave_date', $userTable) instanceof \Exceedone\Exment\Model\CustomColumn) {
            return;
        }
        $column = new \Exceedone\Exment\Model\CustomColumn();
        $column->forceFill(['suuid' => short_uuid(), 'custom_table_id' => $userTable->id, 'column_name' => 'leave_date', 'column_view_name' => 'Leaving date',
            'column_type' => \Exceedone\Exment\Enums\ColumnType::DATE, 'options' => []])->save();
        System::clearCache();
    }

    protected function leaveOn(LoginUser $login, string $date): void
    {
        \DB::table(getDBTableName(\Exceedone\Exment\Enums\SystemTableName::USER))->where('id', $login->base_user_id)->update([\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::USER, 'leave_date') => $date]);
    }

    public function testTheLeavingDayItselfIsNotPastAnyFormOfDate(): void
    {
        $this->leaveColumn();
        $user = $this->user1();
        AccountInactivity::save(['leave_column' => 'leave_date', 'leave_action' => 'list']);
        System::clearCache();
        // the leaving day: not yet; the day after: past
        $this->leaveOn($user, Carbon::today()->toDateString());
        $this->assertArrayNotHasKey(intval($user->base_user_id), AccountInactivity::leavers());
        $this->assertArrayHasKey(intval($user->base_user_id), AccountInactivity::leavers(Carbon::tomorrow()));
        // a date written with slashes is a date too
        $this->leaveOn($user, Carbon::now()->subDays(3)->format('Y/m/d'));
        $this->assertSame(Carbon::now()->subDays(3)->toDateString(), AccountInactivity::leavers()[intval($user->base_user_id)] ?? null);
    }

    public function testTooManyAtOnceNobodyIsStoppedAndStoppingIsConfirmed(): void
    {
        $this->leaveColumn();
        // everyone past the date (a wrong column): more than the limit of a night
        foreach (LoginUser::query()->get() as $login) {
            $this->leaveOn($login, Carbon::now()->subDays(10)->toDateString());
        }
        $count = count(AccountInactivity::leavers(null, 'leave_date'));
        $this->assertGreaterThan(AccountInactivity::leaveLimit(), $count);

        // turning on "stop": asked first, with the number; saved when it is confirmed
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $form = ['warn_days' => 90, 'stop_days' => 30, 'leave_column' => 'leave_date', 'leave_action' => 'stop'];
        $this->post(admin_url('account_inactivity/settings'), $form)->assertRedirect()->assertSessionHas('account_inactivity_confirm', $count);
        $this->assertNotSame('stop', AccountInactivity::settings()['leave_action']);
        $this->post(admin_url('account_inactivity/settings'), $form + ['confirm_stop' => strval($count)])->assertRedirect();
        System::clearCache();
        $this->assertSame('stop', AccountInactivity::settings()['leave_action']);
        $this->flushHeaders();

        // the night: too many, nobody stopped
        $this->assertSame(0, AccountInactivity::run()['left']);
        $this->assertSame(0, LoginUser::query()->whereNotNull('suspended_at')->count());
    }

    public function testTheLeavingDate(): void
    {
        // a date column of the users: the leaving date
        $this->leaveColumn();
        $this->assertArrayHasKey('leave_date', AccountInactivity::dateColumns());
        $user = $this->user1();
        \DB::table(getDBTableName(\Exceedone\Exment\Enums\SystemTableName::USER))->where('id', $user->base_user_id)
            ->update([\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::USER, 'leave_date') => Carbon::yesterday()->toDateString()]);
        $other = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        \DB::table(getDBTableName(\Exceedone\Exment\Enums\SystemTableName::USER))->where('id', $other->base_user_id)
            ->update([\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::USER, 'leave_date') => Carbon::tomorrow()->toDateString()]);

        // listed: shown, not stopped
        AccountInactivity::save(['leave_column' => 'leave_date', 'leave_action' => 'list']);
        System::clearCache();
        $leavers = AccountInactivity::leavers();
        $this->assertArrayHasKey(intval($user->base_user_id), $leavers);
        $this->assertArrayNotHasKey(intval($other->base_user_id), $leavers);
        $this->assertSame(0, AccountInactivity::run()['left']);
        $this->assertFalse(AccountSuspensions::isSuspended($user->refresh()));
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('account_inactivity'))->assertOk()->assertSee('data-account-leaver="' . $user->base_user_id . '"', false);
        $this->flushHeaders();

        // stopped by the night, with the reason; not listed any more
        AccountInactivity::save(['leave_action' => 'stop']);
        System::clearCache();
        $this->assertSame(1, AccountInactivity::run()['left']);
        $this->assertTrue(AccountSuspensions::isSuspended($user->refresh()));
        $this->assertStringContainsString(Carbon::yesterday()->toDateString(), strval($user->suspended_reason));
        $this->assertNull($user->suspended_by);
        $this->assertSame([], AccountInactivity::leavers());

        // the last system administrator: never, even past the date
        $admin = $this->admin();
        System::system_admin_users([intval($admin->base_user_id)]);
        \DB::table(getDBTableName(\Exceedone\Exment\Enums\SystemTableName::USER))->where('id', $admin->base_user_id)
            ->update([\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::USER, 'leave_date') => Carbon::yesterday()->toDateString()]);
        System::clearCache();
        System::clearRequestSession();
        AccountInactivity::run();
        $this->assertFalse(AccountSuspensions::isSuspended($admin->refresh()));
    }

    public function testThePageAndOffAtFirst(): void
    {
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('account_inactivity'))->assertOk()->assertSee('account-inactivity-settings', false);
        $this->post(admin_url('account_inactivity/suspend'), ['user' => strval($this->user1()->base_user->getValue('email')), 'reason' => 'Moved'])->assertRedirect();
        $this->assertTrue(AccountSuspensions::isSuspended($this->user1()));
        $this->get(admin_url('account_inactivity'))->assertSee('data-account-restore="', false);

        $this->turn(false);
        $this->get(admin_url('account_inactivity'))->assertNotFound();
        $this->assertSame(['warned' => 0, 'suspended' => 0, 'back' => 0, 'left' => 0], AccountInactivity::run(Carbon::now()->addDays(400)));
        // the gate still holds a stopped account while the feature is off
        $this->assertFalse(AccountGate::mayEnter($this->user1()));
    }
}
