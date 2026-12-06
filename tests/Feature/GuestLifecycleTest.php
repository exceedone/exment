<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\LoginLog;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Guest\GuestAssignments;
use Exceedone\Exment\Services\Guest\GuestDaily;
use Exceedone\Exment\Services\Guest\GuestInvitations;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Services\Guest\GuestSwitches;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;

/**
 * Guests, part 5 (ISS02980): the nightly care (the user who invited a guest is told a week before
 * the guest ends, once; a guest who has not signed in for the idle days ends), and, when a user
 * becomes a guest, the notifications naming them and the data they are in charge of taken off,
 * kept or given to another user.
 */
class GuestLifecycleTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.throttle' => false, 'exment.guest_max' => null]);
        System::features([GuestPolicy::FEATURE => ['enabled' => true]]);
        System::guest_policy([]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        Notification::fake();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        System::guest_policy([]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function guest(string $email): LoginUser
    {
        [$invitation] = GuestInvitations::invite($email, 'Partner Co.', null, null, intval($this->admin()->base_user_id), false);
        return GuestInvitations::accept($invitation, 'Guest ' . $email, 'Guest-pass-1234');
    }

    protected function admin(): LoginUser
    {
        return LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    public function testTheInviterIsToldOnceBeforeTheEnd(): void
    {
        $login = $this->guest('ending@partner.invalid');
        GuestProfile::query()->where('login_user_id', $login->id)->update(['expires_at' => Carbon::now()->addDays(3)]);
        // a guest far from its end: not told
        $later = $this->guest('later@partner.invalid');
        GuestProfile::query()->where('login_user_id', $later->id)->update(['expires_at' => Carbon::now()->addDays(30)]);

        $result = GuestDaily::run();
        $this->assertSame(1, $result['warned']);
        Notification::assertSentTimes(\Exceedone\Exment\Jobs\MailSendJob::class, 1);
        $this->assertNotNull(GuestProfile::query()->where('login_user_id', $login->id)->value('expiry_warned_at'));
        $this->assertNull(GuestProfile::query()->where('login_user_id', $later->id)->value('expiry_warned_at'));
        // once
        $this->assertSame(0, GuestDaily::run()['warned']);
        Notification::assertSentTimes(\Exceedone\Exment\Jobs\MailSendJob::class, 1);
    }

    public function testAGuestWhoDoesNotSignInEnds(): void
    {
        $idle = $this->guest('idle@partner.invalid');
        $active = $this->guest('active@partner.invalid');
        GuestProfile::query()->whereIn('login_user_id', [$idle->id, $active->id])->update(['created_at' => Carbon::now()->subDays(120), 'expires_at' => Carbon::now()->addDays(60)]);
        // the active one signed in last week
        LoginLog::query()->insert(['login_user_id' => $active->id, 'base_user_id' => $active->base_user_id, 'result' => 'success', 'created_at' => Carbon::now()->subWeek()]);

        // the rules say never: nothing ends
        System::guest_policy(['idle_days' => 0]);
        System::clearCache();
        System::clearRequestSession();
        $this->assertSame(0, GuestDaily::run()['stopped']);

        // 90 days (the default)
        System::guest_policy([]);
        System::clearCache();
        System::clearRequestSession();
        $this->assertSame(1, GuestDaily::run()['stopped']);
        $this->assertFalse(GuestPolicy::mayEnter($idle->refresh()));
        $this->assertTrue(GuestPolicy::mayEnter($active->refresh()));

        // the feature off: nothing is done
        System::features([GuestPolicy::FEATURE => ['enabled' => false]]);
        System::clearCache();
        Features::reset();
        $this->assertSame(['warned' => 0, 'stopped' => 0], GuestDaily::run());
    }

    public function testNotificationsAndDataInChargeAreGiven(): void
    {
        $login = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $userId = intval($login->base_user_id);
        $to = intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2)->base_user_id);

        // a notification naming user1 among its fixed users
        $notify = new Notify();
        $notify->notify_view_name = 'to user1';
        $notify->notify_trigger = 1;
        $notify->action_settings = [['notify_action' => 1, 'notify_action_target' => ['fixed_user'], 'target_users' => [strval($userId), '999']]];
        $notify->save();

        // a record in charge of user1 (a column of one user)
        /** @var CustomColumn|null $column */
        $column = CustomColumn::query()->where('column_type', ColumnType::USER)->get()
            ->first(fn (CustomColumn $column) => !$column->isMultipleEnabled() && $column->custom_table_cache !== null);
        $this->assertNotNull($column, 'the test data: a table with a column of a user');
        $value = $column->custom_table_cache->getValueModel();
        $value->setValue($column->column_name, strval($userId));
        $value->saved_notify(false);
        $value->save();
        $before = GuestAssignments::count($userId);
        $this->assertGreaterThan(0, $before);
        $inventory = GuestSwitches::inventory($login);
        $this->assertSame(1, $inventory['notify_targets']);
        $this->assertSame($before, $inventory['assigned_data']);

        GuestSwitches::toGuest($login, 'left', null, ['notify_targets' => GuestSwitches::TRANSFER, 'assigned_data' => GuestSwitches::TRANSFER], null, 1, $to);
        $settings = $notify->refresh()->action_settings;
        $this->assertSame(['999', strval($to)], $settings[0]['target_users']);
        $this->assertSame(0, GuestAssignments::count($userId));
        $this->assertSame(strval($to), strval(array_get((array) $value->refresh()->value, $column->column_name)));
    }

    public function testNotificationsAreTakenOffByDefault(): void
    {
        $login = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $userId = intval($login->base_user_id);
        $notify = new Notify();
        $notify->notify_view_name = 'to user1';
        $notify->notify_trigger = 1;
        $notify->action_settings = [['notify_action' => 1, 'notify_action_target' => ['fixed_user'], 'target_users' => [strval($userId)]]];
        $notify->save();

        $switch = GuestSwitches::toGuest($login, 'left', null, [], null, 1);
        $this->assertSame([], $notify->refresh()->action_settings[0]['target_users']);
        $this->assertSame('take_off', $switch->changes['choices']['notify_targets'] ?? null);
        $this->assertSame('keep', $switch->changes['choices']['assigned_data'] ?? null);
    }
}
