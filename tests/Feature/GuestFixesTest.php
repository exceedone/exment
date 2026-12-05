<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\GuestInvitation;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\GuestSwitch;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Auth2factor\Auth2factorService;
use Exceedone\Exment\Services\Auth2factor\Providers\Email;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Guest\GuestDaily;
use Exceedone\Exment\Services\Guest\GuestInvitations;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Services\Guest\GuestRules;
use Exceedone\Exment\Services\Guest\GuestSwitches;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;

/**
 * Guests, the gaps found while writing the manual (ISS02980): a guest's end date made later, and
 * an ended guest brought back (a reason, in the records; not ended again the next night); the
 * records on the page; the page in the menu; a person who signed in only by SSO or LDAP gets a link
 * to choose a password when switched to a guest; a guest always gets a code by mail.
 */
class GuestFixesTest extends FeatureTestBase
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
        $this->be($this->admin());
    }

    protected function tearDown(): void
    {
        System::guest_policy([]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function admin(): LoginUser
    {
        return LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail();
    }

    protected function guest(string $email): LoginUser
    {
        [$invitation] = GuestInvitations::invite($email, 'Partner Co.', null, null, intval($this->admin()->base_user_id), false);
        return GuestInvitations::accept($invitation, 'Guest ' . $email, 'Guest-pass-1234');
    }

    public function testTheEndDateMadeLaterAndAGuestBroughtBack(): void
    {
        $login = $this->guest('later@partner.invalid');
        $adminId = intval($this->admin()->base_user_id);
        GuestProfile::query()->where('login_user_id', $login->id)->update(['expires_at' => Carbon::now()->addDays(3), 'expiry_warned_at' => Carbon::now()]);

        // a reason is needed; a date in the past is refused
        foreach ([[Carbon::now()->addDays(30), ' '], [Carbon::now()->subDay(), 'more work']] as [$until, $reason]) {
            try {
                GuestSwitches::extend($login, $until, $reason, $adminId);
                $this->fail('refused');
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $switch = GuestSwitches::extend($login, Carbon::now()->addDays(60), 'The project goes on', $adminId);
        $profile = GuestProfile::query()->where('login_user_id', $login->id)->firstOrFail();
        $this->assertSame(Carbon::now()->addDays(60)->toDateString(), $profile->expires_at->toDateString());
        // told again before the new end
        $this->assertNull($profile->expiry_warned_at);
        $this->assertSame(GuestSwitch::EXTEND, $switch->direction);
        $this->assertFalse($switch->changes['back']);

        // ended now (in the records), then brought back
        GuestInvitations::end($login, $adminId);
        $this->assertTrue(GuestPolicy::profileOf($login->refresh())->isExpired());
        $this->assertSame(1, GuestSwitch::query()->where('login_user_id', $login->id)->where('direction', GuestSwitch::END)->count());
        $back = GuestSwitches::extend($login, Carbon::now()->addDays(10), 'Back for the audit', $adminId);
        $this->assertTrue($back->changes['back']);
        $this->assertFalse(GuestPolicy::profileOf($login->refresh())->isExpired());
        $this->assertTrue(GuestRules::loginAllowed($login));

        // not a guest: refused
        $this->expectException(\InvalidArgumentException::class);
        GuestSwitches::extend($this->admin(), Carbon::now()->addDays(10), 'no', $adminId);
    }

    public function testAGuestBroughtBackIsNotEndedAgainTheNextNight(): void
    {
        System::guest_policy(['idle_days' => 30]);
        System::clearCache();
        $login = $this->guest('idle@partner.invalid');
        // made long ago and never signed in: ended by the night (in the records, by nobody)
        GuestProfile::query()->where('login_user_id', $login->id)->update(['created_at' => Carbon::now()->subDays(60)]);
        $this->assertSame(1, GuestDaily::stopIdle(Carbon::now()));
        $ended = GuestSwitch::query()->where('login_user_id', $login->id)->where('direction', GuestSwitch::END)->firstOrFail();
        $this->assertNull($ended->switched_user_id);

        // brought back: the idle days count from then
        GuestSwitches::extend($login, Carbon::now()->addDays(20), 'Back', intval($this->admin()->base_user_id));
        $this->assertSame(0, GuestDaily::stopIdle(Carbon::now()));
        $this->assertFalse(GuestPolicy::profileOf($login->refresh())->isExpired());
    }

    public function testThePageExtendsAndShowsTheRecords(): void
    {
        $login = $this->guest('page@partner.invalid');
        $this->post(admin_urls('guests', $login->id, 'extend'), ['guest_until' => Carbon::now()->addDays(40)->toDateString(), 'reason' => 'Longer contract'])
            ->assertRedirect();
        $this->assertSame(Carbon::now()->addDays(40)->toDateString(), GuestPolicy::profileOf($login->refresh())->expires_at->toDateString());
        // a reason is needed
        $this->post(admin_urls('guests', $login->id, 'extend'), ['guest_until' => Carbon::now()->addDays(50)->toDateString(), 'reason' => '']);
        $this->assertSame(Carbon::now()->addDays(40)->toDateString(), GuestPolicy::profileOf($login->refresh())->expires_at->toDateString());

        $guests = $this->get(admin_url('guests'))->assertOk()->getContent();
        $this->assertStringContainsString('data-guest-extend="' . $login->id . '"', strval($guests));
        $this->assertStringNotContainsString(strval(exmtrans('guest.records.help')), strval($guests));
        $records = $this->get(admin_url('guests') . '?tab=records')->assertOk()->getContent();
        $this->assertStringContainsString('data-direction="extend"', strval($records));
        $this->assertStringContainsString('Longer contract', strval($records));
    }

    public function testThePageIsInTheMenuWhileTheFeatureIsOn(): void
    {
        $definition = Features::definitions()[GuestPolicy::FEATURE] ?? null;
        $this->assertNotNull($definition);
        $this->assertSame('guests', array_get($definition, 'menu'));
        $this->assertSame('guest', array_get($definition, 'manual'));
        $this->assertSame('guests', array_get(\Exceedone\Exment\Model\Define::MENU_SYSTEM_DEFINITION, 'guests.uri'));
        // the migration puts it under the admin menu, once
        $migration = require dirname(__DIR__, 2) . '/database/migrations/2027_01_18_000001_add_guests_menu_under_admin.php';
        $migration->up();
        $migration->up();
        $table = config('admin.database.menu_table', 'admin_menu');
        if (\DB::table($table)->where('menu_name', 'admin')->where('menu_type', 'parent_node')->exists()) {
            $this->assertSame(1, \DB::table($table)->where('menu_type', 'system')->where('menu_name', 'guests')->count());
        }
    }

    public function testAPersonOfSsoOnlyGetsALinkToChooseAPassword(): void
    {
        $login = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER1)->firstOrFail();
        $userId = intval($login->base_user_id);
        // signs in only by SSO
        LoginUser::query()->where('base_user_id', $userId)->update(['login_provider' => 'test_saml', 'login_type' => 'saml']);
        $this->assertTrue(GuestSwitches::withoutPassword($userId));
        $form = $this->get(admin_url('guests/switch/to-guest') . '?user=' . urlencode(strval($login->base_user->getValue('email'))))->assertOk()->getContent();
        $this->assertStringContainsString('id="guest-switch-password-link"', strval($form));

        GuestSwitches::toGuest($login->refresh(), 'Now a contractor', null, [], null, intval($this->admin()->base_user_id));
        /** @var GuestInvitation $link */
        $link = GuestInvitation::query()->where('for_user_id', $userId)->firstOrFail();
        $this->assertTrue($link->usable());
        // not a guest to come: not counted against the limit
        $this->assertSame(0, GuestInvitation::query()->whereNull('for_user_id')->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', Carbon::now())->count() - GuestRules::waitingInvitations());

        // the link: only the password; a login with a password of Exment, a guest with the same end
        $token = 'ab' . str_repeat('cd', 19);
        GuestInvitation::query()->whereKey($link->id)->update(['token_hash' => GuestInvitations::hash($token)]);
        $page = $this->get(GuestInvitations::url($token))->assertOk()->getContent();
        $this->assertStringNotContainsString('name="user_name"', strval($page));
        $this->post(GuestInvitations::url($token), ['password' => 'Guest-pass-5678', 'password_confirmation' => 'Guest-pass-5678', 'terms' => '1'])->assertRedirect();
        /** @var LoginUser $pure */
        $pure = LoginUser::query()->where('base_user_id', $userId)->whereNull('login_provider')->firstOrFail();
        $this->assertTrue(GuestPolicy::is($pure));
        $this->assertTrue(GuestRules::loginAllowed($pure));
        $profiles = GuestProfile::query()->where('base_user_id', $userId)->get();
        $this->assertSame(1, $profiles->pluck('expires_at')->map(fn ($at) => $at->toDateString())->unique()->count());
        $this->assertNotNull(GuestProfile::query()->where('login_user_id', $pure->id)->value('terms_accepted_at'));
        $this->assertNull(GuestInvitations::find($token));
    }

    public function testTheLinkSentAgainAndStoppedWhenTheGuestEnds(): void
    {
        $login = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER1)->firstOrFail();
        $userId = intval($login->base_user_id);
        $adminId = intval($this->admin()->base_user_id);
        LoginUser::query()->where('base_user_id', $userId)->update(['login_provider' => 'test_saml', 'login_type' => 'saml']);
        GuestSwitches::toGuest($login->refresh(), 'Now a contractor', null, [], null, $adminId);
        $first = GuestInvitation::query()->where('for_user_id', $userId)->firstOrFail();

        // the page shows the button; sent again: a new link, the old one stopped, in the records
        $page = $this->get(admin_url('guests'))->assertOk()->getContent();
        $this->assertStringContainsString('data-guest-password-link="' . $login->id . '"', strval($page));
        $this->post(admin_urls('guests', $login->id, 'password-link'))->assertRedirect();
        $this->assertFalse($first->refresh()->usable());
        $links = GuestInvitation::query()->where('for_user_id', $userId)->orderBy('id')->get();
        $this->assertCount(2, $links);
        $this->assertTrue($links->last()->usable());
        $this->assertSame(1, GuestSwitch::query()->where('base_user_id', $userId)->where('direction', GuestSwitch::PASSWORD_LINK)->count());

        // the guest ended: the link not used stops, and cannot be sent again
        GuestInvitations::end($login->refresh(), $adminId);
        $this->assertFalse($links->last()->refresh()->usable());
        try {
            GuestSwitches::resendPasswordLink($login->refresh(), $adminId);
            $this->fail('refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(strval(exmtrans('guest.password.not_needed')), $e->getMessage());
        }

        // brought back, sent again, then a user again: the link stops
        GuestSwitches::extend($login->refresh(), Carbon::now()->addDays(10), 'Back', $adminId);
        GuestSwitches::resendPasswordLink($login->refresh(), $adminId);
        $last = GuestInvitation::query()->where('for_user_id', $userId)->orderByDesc('id')->firstOrFail();
        $this->assertTrue($last->usable());
        GuestSwitches::toUser($login->refresh(), 'Hired', [], [], false, $adminId);
        $this->assertFalse($last->refresh()->usable());
    }

    public function testTheNightStopsTheLinks(): void
    {
        System::guest_policy(['idle_days' => 30]);
        System::clearCache();
        $login = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER1)->firstOrFail();
        $userId = intval($login->base_user_id);
        LoginUser::query()->where('base_user_id', $userId)->update(['login_provider' => 'test_saml', 'login_type' => 'saml']);
        GuestSwitches::toGuest($login->refresh(), 'Now a contractor', null, [], null, intval($this->admin()->base_user_id));
        \DB::table('guest_switches')->where('base_user_id', $userId)->update(['created_at' => Carbon::now()->subDays(60)]);
        GuestProfile::query()->where('base_user_id', $userId)->update(['created_at' => Carbon::now()->subDays(60)]);
        \Exceedone\Exment\Model\LoginLog::query()->where('base_user_id', $userId)->delete();
        GuestDaily::stopIdle(Carbon::now());
        $this->assertSame(0, GuestInvitation::query()->where('for_user_id', $userId)->whereNull('revoked_at')->count());
    }

    public function testAnExtendedGuestOfADomainNowRefused(): void
    {
        $login = $this->guest('someone@closed.invalid');
        System::guest_policy(['denied_domains' => ['closed.invalid']]);
        System::clearCache();
        $before = GuestPolicy::profileOf($login)->expires_at->toDateTimeString();
        try {
            GuestSwitches::extend($login, Carbon::now()->addDays(200), 'More', intval($this->admin()->base_user_id));
            $this->fail('refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('closed.invalid', $e->getMessage());
        }
        $this->assertSame($before, GuestPolicy::profileOf($login->refresh())->expires_at->toDateTimeString());
    }

    public function testARecordSharedWithAGuest(): void
    {
        $table = \Exceedone\Exment\Model\CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $guest = $this->guest('shared@partner.invalid');
        $guestUserId = intval($guest->base_user_id);
        $records = $table->getValueModel()->query()->orderBy('id')->limit(2)->get();
        $this->assertCount(2, $records);
        [$shared, $other] = [$records[0], $records[1]];

        // without a role group on the table, a share gives nothing (as for a user): not a candidate
        [$before] = \Exceedone\Exment\Model\CustomValueAuthoritable::getUserOrgSelectOptions($table, null, false, null, true);
        $this->assertArrayNotHasKey('user_' . $guestUserId, $before);

        // a role group for the guest: only the data given to them (view), on this table
        $group = new \Exceedone\Exment\Model\RoleGroup();
        $group->role_group_name = 'partners_' . uniqid();
        $group->role_group_view_name = 'Partners';
        $group->save();
        $permission = new \Exceedone\Exment\Model\RoleGroupPermission();
        $permission->role_group_id = $group->id;
        $permission->role_group_permission_type = \Exceedone\Exment\Enums\RoleType::TABLE;
        $permission->role_group_target_id = $table->id;
        $permission->permissions = [\Exceedone\Exment\Enums\Permission::CUSTOM_VALUE_VIEW];
        $permission->save();
        $member = new \Exceedone\Exment\Model\RoleGroupUserOrganization();
        $member->role_group_id = $group->id;
        $member->role_group_user_org_type = \Exceedone\Exment\Enums\SystemTableName::USER;
        $member->role_group_target_id = $guestUserId;
        $member->save();
        System::clearCache();
        System::clearRequestSession();

        // the guest is a candidate of the share (as the administrator)
        [$options] = \Exceedone\Exment\Model\CustomValueAuthoritable::getUserOrgSelectOptions($table, null, false, null, true);
        $this->assertArrayHasKey('user_' . $guestUserId, $options);

        $share = function (string $type) use ($shared, $table, $guestUserId) {
            \DB::table('custom_value_authoritables')->where('parent_type', $table->table_name)->where('parent_id', $shared->id)
                ->where('authoritable_target_id', $guestUserId)->delete();
            \DB::table('custom_value_authoritables')->insert([
                'parent_type' => $table->table_name, 'parent_id' => $shared->id, 'authoritable_type' => $type,
                'authoritable_user_org_type' => 'user', 'authoritable_target_id' => $guestUserId,
                'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            ]);
            System::clearCache();
            System::clearRequestSession();
        };
        $share('custom_value_view');
        // the codes of the two factors are tested elsewhere (GuestRulesTest)
        System::guest_policy(['require_2factor' => false]);
        System::clearCache();
        $this->be($guest->refresh());
        $t = \Exceedone\Exment\Model\CustomTable::getEloquent($table->table_name);
        // only the record given, to view
        $this->assertTrue($t->hasPermissionData($shared->id));
        $this->assertFalse($t->hasPermissionEditData($shared->id));
        $this->assertFalse($t->hasPermissionData($other->id));
        $this->get(admin_urls('data', $table->table_name, $shared->id))->assertOk();
        // (as ajax: the page of an error ends the process)
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get(admin_urls('data', $table->table_name, $other->id))->assertForbidden();
        $this->flushHeaders();

        // given to edit: may edit that record, still not the other
        GuestPolicy::forgetVisibleUsers();
        $this->be($this->admin());
        $share('custom_value_edit');
        GuestPolicy::forgetVisibleUsers();
        $this->be(LoginUser::where('id', $guest->id)->firstOrFail());
        $t = \Exceedone\Exment\Model\CustomTable::getEloquent($table->table_name);
        $this->assertTrue($t->hasPermissionEditData($shared->id));
        $this->assertFalse($t->hasPermissionData($other->id));
    }

    public function testAPersonOfSsoOnlyWithoutAMailIsNotSwitched(): void
    {
        $login = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER1)->firstOrFail();
        $userId = intval($login->base_user_id);
        LoginUser::query()->where('base_user_id', $userId)->update(['login_provider' => 'test_saml', 'login_type' => 'saml']);
        $user = $login->base_user;
        $user->setValue('email', null);
        $user->saved_notify(false);
        $user->save();
        $this->expectException(\InvalidArgumentException::class);
        GuestSwitches::toGuest($login->refresh(), 'Now a contractor', null, [], null, intval($this->admin()->base_user_id));
    }

    public function testAGuestWhoSignsInBySsoTheFirstTimeIsRefused(): void
    {
        $guest = $this->guest('sso@partner.invalid');
        $this->assertTrue(GuestPolicy::mayEnter($guest));
        // the first sign-in of the person by SSO: a new login, a guest too, refused (a password of Exment only)
        $sso = new LoginUser();
        $sso->base_user_id = $guest->base_user_id;
        $sso->login_provider = 'test_saml';
        $sso->login_type = 'saml';
        $sso->password = 'x-' . uniqid();
        $sso->save();
        System::clearRequestSession();
        $sso = LoginUser::where('id', $sso->id)->firstOrFail();
        $this->assertTrue(GuestPolicy::is($sso));
        $this->assertFalse(GuestPolicy::mayEnter($sso));
        $this->assertTrue(GuestPolicy::refusesApi($sso));
    }

    public function testAGuestGetsACodeByMailWhateverTheSiteUses(): void
    {
        System::login_2factor_provider('google');
        System::clearCache();
        $login = $this->guest('code@partner.invalid');
        $this->be($login);
        $this->assertInstanceOf(Email::class, Auth2factorService::getProvider());
        // a user: as the site says
        $this->be($this->admin());
        $this->assertNotInstanceOf(Email::class, Auth2factorService::getProvider());
    }
}
