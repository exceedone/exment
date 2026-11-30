<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\GuestSwitch;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\UserApiKey;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Services\Guest\GuestSwitches;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Guests, part 3 (ISS02980): a user becomes a guest, and a guest a user, by a system
 * administrator with a reason. To a guest: what the user has is shown first; role groups and
 * organizations are taken off or kept as chosen; the API keys and app passwords always stop; the
 * sessions end. To a user: the end date goes, the role groups and organizations chosen are given, a
 * new password is asked. Each switch is written; refusals: no reason, oneself, not an
 * administrator, the feature off.
 */
class GuestSwitchTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.throttle' => false]);
        $this->turn(true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        System::features([GuestPolicy::FEATURE => ['enabled' => $on]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function user1(): LoginUser
    {
        return LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
    }

    /** @return array<int, int> */
    protected function groupsOf(int $userId): array
    {
        return RoleGroupUserOrganization::query()->where('role_group_user_org_type', SystemTableName::USER)
            ->where('role_group_target_id', $userId)->pluck('role_group_id')->map(fn ($id) => intval($id))->sort()->values()->all();
    }

    /** @return array<int, int> */
    protected function orgsOf(int $userId): array
    {
        $pivot = CustomRelation::getRelationNameByTables(SystemTableName::ORGANIZATION, SystemTableName::USER);
        return \DB::table($pivot)->where('child_id', $userId)->pluck('parent_id')->map(fn ($id) => intval($id))->sort()->values()->all();
    }

    public function testAUserBecomesAGuestAndAUserAgain(): void
    {
        $login = $this->user1();
        $userId = intval($login->base_user_id);
        $email = strval($login->base_user->getValue('email'));
        // a role group and an organization at least, and a key
        /** @var RoleGroup $group */
        $group = RoleGroup::query()->orderBy('id')->firstOrFail();
        if (!in_array(intval($group->id), $this->groupsOf($userId), true)) {
            $member = new RoleGroupUserOrganization();
            $member->role_group_id = $group->id;
            $member->role_group_user_org_type = SystemTableName::USER;
            $member->role_group_target_id = $userId;
            $member->save();
        }
        if (count($this->orgsOf($userId)) === 0) {
            $org = getModelName(SystemTableName::ORGANIZATION)::query()->withoutGlobalScopes()->orderBy('id')->firstOrFail();
            \DB::table(CustomRelation::getRelationNameByTables(SystemTableName::ORGANIZATION, SystemTableName::USER))
                ->insert(['parent_id' => $org->id, 'child_id' => $userId]);
        }
        $groups = $this->groupsOf($userId);
        $orgs = $this->orgsOf($userId);
        UserApiKeys::create($userId, 'PC of user1', UserApiKeys::readOnlyScopes(), null, null, Carbon::now()->addDays(30), null, $userId, intval($login->id));

        // what the user has, shown first
        $page = (string) $this->get(admin_url('guests/switch/to-guest') . '?user=' . rawurlencode($email))->assertOk()->getContent();
        $this->assertStringContainsString('id="guest-switch-to-guest"', $page);
        $this->assertStringContainsString('PC of user1', $page);
        $this->assertStringContainsString('data-guest-switch-kind="role_groups"', $page);

        // a guest: the role groups taken off, the organizations kept, the keys stopped, the sessions ended
        $this->post(admin_url('guests/switch/to-guest'), [
            'login_user_id' => $login->id,
            'reason' => 'left; works on contract',
            'guest_until' => Carbon::now()->addMonths(3)->toDateString(),
            'company' => 'Contract Co.',
            'choice_role_groups' => 'take_off',
            'choice_organizations' => 'keep',
            'choice_share_links' => 'take_off',
        ])->assertRedirect(admin_url('guests'));
        $login->refresh();
        $this->assertTrue(GuestPolicy::is($login));
        $this->assertSame([], $this->groupsOf($userId));
        $this->assertSame($orgs, $this->orgsOf($userId));
        $this->assertSame(0, UserApiKey::query()->where('user_id', $userId)->whereNull('revoked_at')->count());
        $this->assertNotNull($login->sessions_valid_from);
        /** @var GuestProfile $profile */
        $profile = GuestProfile::query()->where('login_user_id', $login->id)->firstOrFail();
        $this->assertSame('Contract Co.', $profile->company);
        $this->assertNotNull($profile->expires_at);
        /** @var GuestSwitch $switch */
        $switch = GuestSwitch::query()->where('login_user_id', $login->id)->where('direction', GuestSwitch::TO_GUEST)->firstOrFail();
        $this->assertSame('left; works on contract', $switch->reason);
        $this->assertSame($groups, collect((array) ($switch->changes['role_groups'] ?? []))->sort()->values()->all());
        $this->assertSame(['role_groups' => 'take_off', 'organizations' => 'keep', 'share_links' => 'take_off', 'workflows' => 'take_off', 'own_items' => 'keep', 'notify_targets' => 'take_off', 'assigned_data' => 'keep'], $switch->changes['choices'] ?? null);
        // the guests page offers the way back
        $list = (string) $this->get(admin_url('guests'))->assertOk()->getContent();
        $this->assertStringContainsString(admin_urls('guests', $login->id, 'switch', 'to-user'), $list);

        // a user again: the end date gone, the group chosen given, a new password asked
        $form = (string) $this->get(admin_urls('guests', $login->id, 'switch', 'to-user'))->assertOk()->getContent();
        $this->assertStringContainsString('id="guest-switch-to-user"', $form);
        $this->post(admin_urls('guests', $login->id, 'switch', 'to-user'), [
            'reason' => 'joined again',
            'role_groups' => [$group->id],
            'organizations' => [],
            'new_password' => '1',
        ])->assertRedirect(admin_url('guests'));
        $login->refresh();
        $this->assertFalse(GuestPolicy::is($login));
        $this->assertNull(GuestProfile::query()->where('login_user_id', $login->id)->first());
        $this->assertSame([intval($group->id)], $this->groupsOf($userId));
        $this->assertTrue(boolval($login->password_reset_flg));
        $this->assertSame(1, GuestSwitch::query()->where('login_user_id', $login->id)->where('direction', GuestSwitch::TO_USER)->count());
    }

    public function testTheSessionsSignedInBeforeEnd(): void
    {
        $login = $this->user1();
        $this->assertTrue(GuestSwitches::sessionValid($login, null), 'nothing switched: every session goes on');
        GuestSwitches::endSessions($login);
        $login->refresh();
        $this->assertFalse(GuestSwitches::sessionValid($login, null));
        $this->assertFalse(GuestSwitches::sessionValid($login, time() - 60));
        $this->assertTrue(GuestSwitches::sessionValid($login, time() + 1));

        // a page opened in a session signed in before: signed out
        $this->be($login);
        $this->withSession([UserApiKeys::SESSION_SIGNED_IN_AT => time() - 60])
            ->get(admin_url('dashboard'))->assertRedirect(admin_url('auth/login'));
    }

    public function testRefusals(): void
    {
        $login = $this->user1();
        $email = strval($login->base_user->getValue('email'));

        // no reason
        $this->post(admin_url('guests/switch/to-guest'), ['login_user_id' => $login->id, 'reason' => '']);
        $this->assertFalse(GuestPolicy::is($login->refresh()));
        $this->assertSame(0, GuestSwitch::query()->where('login_user_id', $login->id)->count());
        // oneself
        $admin = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        try {
            GuestSwitches::toGuest($admin, 'why', null, [], null, intval($admin->base_user_id));
            $this->fail('an administrator made themselves a guest');
        } catch (\InvalidArgumentException $e) {
            $this->assertFalse(GuestPolicy::is($admin->refresh()));
        }
        // a user who is not a guest cannot be made a user; nobody unknown
        $this->get(admin_urls('guests', $login->id, 'switch', 'to-user'))->assertRedirect(admin_url('guests'));
        $this->get(admin_url('guests/switch/to-guest') . '?user=nobody@example.invalid')->assertRedirect(admin_url('guests'));

        // the feature off; a user who is not an administrator
        $this->turn(false);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(admin_url('guests/switch/to-guest') . '?user=' . rawurlencode($email))->assertForbidden();
        $this->flushHeaders();
        $this->turn(true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post(admin_url('guests/switch/to-guest'), ['login_user_id' => $login->id, 'reason' => 'x'])->assertForbidden();
        $this->assertFalse(GuestPolicy::is($login->refresh()));
    }

    public function testASystemAdministratorIsNotMadeAGuest(): void
    {
        $login = $this->user1();
        $before = System::system_admin_users();
        System::system_admin_users(array_merge(array_map('intval', (array) ($before ?? [])), [intval($login->base_user_id)]));
        System::clearCache();
        try {
            GuestSwitches::toGuest($login, 'left', null, [], null, 1);
            $this->fail('a system administrator was made a guest');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(exmtrans('guest.switch.admin_first'), $e->getMessage());
            $this->assertFalse(GuestPolicy::is($login->refresh()));
        } finally {
            System::system_admin_users($before);
            System::clearCache();
        }
    }
}
