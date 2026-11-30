<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\DashboardType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Dashboard;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AuthUserOrgHelper;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * Guests, part 1 (ISS02980): "everyone" does not reach a guest, a guest has no system permission
 * and sees only the users of its places, and cannot sign in while the guests are off or after its
 * end date. A user (not a guest) keeps everything as before.
 */
class GuestPolicyTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        GuestPolicy::forgetVisibleUsers();
        $this->turn(true);
        // the two factors of the guests are tested in GuestRulesTest
        System::guest_policy(['require_2factor' => false]);
        System::clearCache();
    }

    protected function tearDown(): void
    {
        GuestPolicy::forgetVisibleUsers();
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        System::features([GuestPolicy::FEATURE => ['enabled' => $on], Features::API_KEYS => ['enabled' => true]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /**
     * user2 made a guest (as an invitation will, in part 2), invited by user1.
     */
    protected function guest(?Carbon $expires = null): LoginUser
    {
        $login = $this->user(TestDefine::TESTDATA_USER_LOGINID_USER2);
        DB::table('login_users')->where('id', $login->id)->update(['user_type' => GuestPolicy::GUEST]);
        GuestProfile::query()->create([
            'login_user_id' => $login->id, 'base_user_id' => $login->base_user_id, 'expires_at' => $expires,
            'invited_by' => $this->user(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id, 'company' => 'Example Co.',
        ]);
        System::clearCache();
        System::clearRequestSession();
        return $this->user($login->id);
    }

    /**
     * @param int|string $id
     */
    protected function user($id): LoginUser
    {
        $user = LoginUser::query()->findOrFail($id);
        $this->assertInstanceOf(LoginUser::class, $user);
        return $user;
    }

    protected function login(LoginUser $user): LoginUser
    {
        System::clearCache();
        System::clearRequestSession();
        $user = $this->user($user->id);
        $this->be($user);
        return $user;
    }

    /**
     * @return array<string, string>
     */
    protected function ajax(): array
    {
        return ['X-Requested-With' => 'XMLHttpRequest'];
    }

    public function testAUserIsNotAGuestAndKeepsEverything(): void
    {
        $user = $this->login($this->user(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $this->assertFalse(GuestPolicy::is($user));
        $this->assertNull(GuestPolicy::visibleUserIds($user));
        $this->assertTrue(GuestPolicy::mayEnter($user));
        $this->assertSame([], GuestPolicy::guestUserIds());
    }

    public function testEveryoneDoesNotReachAGuest(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $table->setOption('all_user_viewable_flg', '1');
        $table->save();
        System::clearCache();

        // as a user: "all users may view" lets them view all
        $this->login($this->user(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $this->assertTrue(CustomTable::getEloquent($table->table_name)->hasPermission(Permission::CUSTOM_VALUE_VIEW_ALL));

        // as a guest: not
        $guest = $this->login($this->guest());
        $this->assertTrue(GuestPolicy::is($guest));
        $this->assertFalse(CustomTable::getEloquent($table->table_name)->hasPermission(Permission::CUSTOM_VALUE_VIEW_ALL));

        // "all users" of that table, for the notifications and the lists: the users, not the guest
        $ids = AuthUserOrgHelper::getRoleUserAndOrgBelongsUserQueryTable($table, Permission::AVAILABLE_VIEW_CUSTOM_VALUE)->pluck('id')->map(function ($id) {
            return intval($id);
        })->all();
        $this->assertNotContains(intval($guest->base_user_id), $ids);
        $this->assertContains(intval($this->user(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id), $ids);
    }

    public function testAGuestHasNoSystemPermission(): void
    {
        $guest = $this->guest();
        // even when it is named as a system administrator
        System::system_admin_users(array_merge((array)System::system_admin_users(), [intval($guest->base_user_id)]));
        $guest = $this->login($guest);
        $this->assertFalse($guest->isAdministrator());
        $this->assertFalse($guest->hasPermission(Permission::SYSTEM));
        $this->assertFalse($guest->hasPermission(Permission::CUSTOM_TABLE));
        $this->get(admin_url('system'), $this->ajax())->assertStatus(403);
        // and makes no API key
        $this->post(admin_url('auth/api_keys'), ['name' => 'guest key'], $this->ajax())->assertStatus(403);
    }

    public function testAGuestSeesOnlyTheUsersOfItsPlaces(): void
    {
        $guest = $this->login($this->guest());
        $user1 = intval($this->user(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id);
        $self = intval($guest->base_user_id);
        $users = CustomTable::getEloquent(SystemTableName::USER);
        $select = function () use ($users) {
            $query = getModelName(SystemTableName::USER)::query();
            $users->filterDisplayTable($query, CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT), ['all' => true]);
            $ids = $query->pluck('id')->map(function ($id) {
                return intval($id);
            })->all();
            sort($ids);
            return $ids;
        };
        $expected = [$self, $user1];
        sort($expected);
        $this->assertSame($expected, $select());

        // an application adds the members of the guest's places (a project, a room...)
        $admin = intval($this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id);
        GuestPolicy::visibleUsersFor('test_project', function (LoginUser $who) use ($admin) {
            return [$admin];
        });
        System::clearRequestSession();
        $this->assertContains($admin, $select());

        // a user: no limit
        $this->login($this->user(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->assertGreaterThan(3, count($select()));
    }

    public function testAGuestSeesNoSystemDashboard(): void
    {
        $this->assertGreaterThan(0, Dashboard::withoutGlobalScopes()->where('dashboard_type', DashboardType::SYSTEM)->count());
        $this->login($this->user(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $this->assertGreaterThan(0, Dashboard::query()->where('dashboard_type', DashboardType::SYSTEM)->count());
        $this->login($this->guest());
        $this->assertSame(0, Dashboard::query()->where('dashboard_type', DashboardType::SYSTEM)->count());
    }

    public function testAGuestIsAPersonALoginMadeLaterBySsoTooAndItIsRefused(): void
    {
        $guest = $this->guest(Carbon::now()->addDays(30));
        // the person signs in by SSO for the first time: a new login of the same person
        $sso = new LoginUser();
        $sso->base_user_id = $guest->base_user_id;
        $sso->login_provider = 'test_saml';
        $sso->login_type = 'saml';
        $sso->password = 'x-' . uniqid();
        $sso->save();
        $sso = $this->user($sso->id);
        System::clearRequestSession();
        // a guest (taken from the person), with the profile of the person: its end date holds
        $this->assertSame(GuestPolicy::GUEST, $sso->user_type);
        $this->assertTrue(GuestPolicy::is($sso));
        $this->assertNotNull(GuestPolicy::profileOf($sso));
        GuestProfile::query()->where('base_user_id', $guest->base_user_id)->update(['expires_at' => Carbon::now()->subDay()]);
        System::clearRequestSession();
        $this->assertFalse(GuestPolicy::mayEnter($sso));

        // a login row without the mark (made before): a guest by the person all the same
        \DB::table('login_users')->where('id', $sso->id)->update(['user_type' => GuestPolicy::USER]);
        System::clearRequestSession();
        $this->assertTrue(GuestPolicy::is($this->user($sso->id)));
        $this->assertFalse(GuestPolicy::mayEnter($this->user($sso->id)));
    }

    public function testAGuestCannotSignInWhileOffOrAfterItsEnd(): void
    {
        $guest = $this->guest();
        $this->login($guest);
        $this->get(admin_url(), $this->ajax())->assertOk();

        // off: signed out, back to the login
        $this->turn(false);
        $this->login($guest);
        $this->assertFalse(GuestPolicy::mayEnter($guest));
        $this->get(admin_url(), $this->ajax())->assertRedirect(admin_url('auth/login'));

        // on, but the end date has come
        $this->turn(true);
        GuestProfile::query()->where('login_user_id', $guest->id)->update(['expires_at' => Carbon::now()->subMinute()]);
        $this->login($guest);
        $this->assertFalse(GuestPolicy::mayEnter($guest));
        $this->get(admin_url(), $this->ajax())->assertRedirect(admin_url('auth/login'));
    }

    public function testAnEndedGuestIsRefusedByTheApi(): void
    {
        $guest = $this->guest();
        $this->assertFalse(GuestPolicy::refusesApi($guest));
        $this->assertFalse(GuestPolicy::refusesApi($this->user(TestDefine::TESTDATA_USER_LOGINID_USER1)));
        // the end date has come: the API (an access token got before) refuses it with 401
        GuestProfile::query()->where('login_user_id', $guest->id)->update(['expires_at' => Carbon::now()->subMinute()]);
        $this->assertTrue(GuestPolicy::refusesApi($guest->refresh()));
        // the doors of the API: an access token (the guard of the API), a plugin's API, the web API of the pages
        \Auth::guard(\Exceedone\Exment\Model\Define::AUTHENTICATE_KEY_API)->setUser($guest);
        $next = fn () => response('passed');
        $response = (new \Exceedone\Exment\Middleware\AuthenticateApi())->handle(\Illuminate\Http\Request::create('/admin/api/me'), $next);
        $this->assertSame(401, $response->getStatusCode());
        \Auth::guard(\Exceedone\Exment\Model\Define::AUTHENTICATE_KEY_WEB)->setUser($guest);
        $response = (new \Exceedone\Exment\Middleware\AuthenticateWebApi())->handle(\Illuminate\Http\Request::create('/admin/webapi/x'), $next);
        $this->assertSame(401, $response->getStatusCode());
        // a user passes
        $user = $this->user(TestDefine::TESTDATA_USER_LOGINID_USER1);
        \Auth::guard(\Exceedone\Exment\Model\Define::AUTHENTICATE_KEY_WEB)->setUser($user);
        \Exment::setGuard(\Exceedone\Exment\Model\Define::AUTHENTICATE_KEY_WEB);
        $this->assertFalse(GuestPolicy::refusesApi($user));
    }

    public function testTheOAuthTokensOfAPersonAreRevoked(): void
    {
        if (!\Schema::hasTable('oauth_access_tokens')) {
            $this->markTestSkipped('no OAuth tables');
        }
        $guest = $this->guest();
        \DB::table('oauth_access_tokens')->insert(['id' => 'guest-token-1', 'user_id' => strval($guest->id), 'client_id' => 1, 'scopes' => '[]', 'revoked' => false,
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now(), 'expires_at' => Carbon::now()->addDay()]);
        if (\Schema::hasTable('oauth_refresh_tokens')) {
            \DB::table('oauth_refresh_tokens')->insert(['id' => 'guest-refresh-1', 'access_token_id' => 'guest-token-1', 'revoked' => false, 'expires_at' => Carbon::now()->addMonth()]);
        }
        // (a login id used before may have tokens of its own left: at least this one)
        $this->assertGreaterThanOrEqual(1, GuestPolicy::revokeOAuthTokens(intval($guest->base_user_id)));
        $this->assertTrue(boolval(\DB::table('oauth_access_tokens')->where('id', 'guest-token-1')->value('revoked')));
        if (\Schema::hasTable('oauth_refresh_tokens')) {
            $this->assertTrue(boolval(\DB::table('oauth_refresh_tokens')->where('id', 'guest-refresh-1')->value('revoked')));
        }
        $this->assertSame(0, GuestPolicy::revokeOAuthTokens(intval($guest->base_user_id)));
    }

    public function testAGuestSeesOnlyItsOwnOrganizations(): void
    {
        $this->login($this->guest());
        $this->assertSame([], GuestPolicy::visibleOrganizationIds());
        // the organizations to choose (a column of organizations, the targets of a notification...)
        $orgTable = CustomTable::getEloquent(SystemTableName::ORGANIZATION);
        $query = getModelName(SystemTableName::ORGANIZATION)::query();
        $orgTable->filterDisplayTable($query, CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT), ['all' => true]);
        $this->assertSame(0, $query->count());
        $this->login($this->user(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->assertNull(GuestPolicy::visibleOrganizationIds());
    }
}
