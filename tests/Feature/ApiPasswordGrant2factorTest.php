<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * API token: the password grant is refused for users who need two-factor sign-in (a guest whose
 * rules ask for it, or anybody when the site uses it). Other users get a token as before, and an
 * API key gives a token whatever the two-factor settings are.
 */
class ApiPasswordGrant2factorTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected const PASSWORD = 'Guest2fa-Pass-1234';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.throttle' => false]);
        System::features([GuestPolicy::FEATURE => ['enabled' => true]]);
        System::guest_policy(['require_2factor' => true]);
        $this->site2factor(false);
        Features::reset();
        GuestPolicy::forgetVisibleUsers();
    }

    protected function tearDown(): void
    {
        System::guest_policy([]);
        GuestPolicy::forgetVisibleUsers();
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    public function testAGuestWhoseRulesAskForTwoFactorGetsNoTokenByPassword(): void
    {
        $guest = $this->guest();

        $this->assertTwoFactorRequired($this->getPasswordToken($this->userCode($guest), static::PASSWORD));
    }

    public function testAUserWithoutTwoFactorStillGetsATokenByPassword(): void
    {
        // the rules of the guests ask for two-factor sign-in; a user who is not a guest is not asked
        $this->guest();

        $this->assertTokenIssued($this->getPasswordToken('user1', 'user1user1'));
        $this->assertTokenIssued($this->getPasswordToken('admin', 'adminadmin'));
    }

    public function testNoUserGetsATokenByPasswordWhenTheSiteUsesTwoFactor(): void
    {
        $this->site2factor(true);

        $this->assertTwoFactorRequired($this->getPasswordToken('admin', 'adminadmin'));
        $this->assertTwoFactorRequired($this->getPasswordToken('user1', 'user1user1'));
    }

    public function testAnApiKeyStillGivesATokenWhenTheSiteUsesTwoFactor(): void
    {
        $this->site2factor(true);

        $this->assertTokenIssued($this->getApiKey());
    }

    /**
     * @param \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    protected function assertTwoFactorRequired($response): void
    {
        // in 7.3 every OAuth error of the token endpoint is answered as 401 {"message": ...}
        // (Exceptions\Handler::render)
        $response->assertStatus(401);
        $this->assertStringContainsString('Two-factor sign-in is required', strval($response->json('message')));
        $this->assertNull($response->json('access_token'));
    }

    /**
     * @param \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    protected function assertTokenIssued($response): void
    {
        $response->assertStatus(200);
        $this->assertNotEmpty($response->json('access_token'));
    }

    protected function site2factor(bool $on): void
    {
        config(['exment.login_use_2factor' => $on]);
        System::login_use_2factor($on);
        System::clearCache();
        System::clearRequestSession();
    }

    /**
     * user2 made a guest (as Guest2factorLoginTest does), with a password to sign in.
     */
    protected function guest(): LoginUser
    {
        $login = $this->loginUser(TestDefine::TESTDATA_USER_LOGINID_USER2);
        DB::table('login_users')->where('id', $login->id)->update(['user_type' => GuestPolicy::GUEST]);
        GuestProfile::query()->create([
            'login_user_id' => $login->id, 'base_user_id' => $login->base_user_id, 'expires_at' => null,
            'invited_by' => $this->loginUser(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id, 'company' => 'Example Co.',
        ]);
        System::clearCache();
        System::clearRequestSession();

        $login = $this->loginUser($login->id);
        $login->password = static::PASSWORD;
        $login->password_reset_flg = 0;
        $login->save();
        return $this->loginUser($login->id);
    }

    /**
     * @param int|string $id
     */
    protected function loginUser($id): LoginUser
    {
        $user = LoginUser::query()->findOrFail($id);
        $this->assertInstanceOf(LoginUser::class, $user);
        return $user;
    }

    protected function userCode(LoginUser $login): string
    {
        $user = getModelName(SystemTableName::USER)::withoutGlobalScopes()->findOrFail($login->base_user_id);
        return strval($user->getValue('user_code'));
    }
}
