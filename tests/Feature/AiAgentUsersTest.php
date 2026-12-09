<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AccountGate;
use Exceedone\Exment\Services\AccountInactivity;
use Exceedone\Exment\Services\AccountSuspensions;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;

/**
 * The users of the AI agents (ISS03067): a user of Exment marked as of an AI agent, which no door
 * lets in (the login page, the pages, the API), whose mail address is never delivered, and which
 * the night of the accounts not used leaves alone.
 */
class AiAgentUsersTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        AccountSuspensions::reset();
        AiAgentUsers::forget();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        AiAgentUsers::forget();
        parent::tearDown();
    }

    protected function admin(): LoginUser
    {
        return LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail();
    }

    public function testAUserOfAnAiAgentIsMade(): void
    {
        $login = AiAgentUsers::create('AI agent (Support replies)');
        $user = $login->base_user;
        $this->assertNotNull($user);
        $this->assertSame('AI agent (Support replies)', $user->getValue('user_name'));
        $this->assertStringEndsWith('@' . AiAgentUsers::MAIL_DOMAIN, strval($user->getValue('email')));
        $this->assertSame(AiAgentUsers::USER_TYPE, $login->user_type);
        // the password is random: not empty, not told
        $this->assertNotEmpty($login->getRawOriginal('password'));

        $this->assertTrue(AiAgentUsers::is($login));
        $this->assertTrue(AiAgentUsers::isUser($user));
        $this->assertTrue(AiAgentUsers::isUser(intval($user->id)));
        $this->assertContains(intval($user->id), AiAgentUsers::userIds());
        $this->assertSame($login->id, AiAgentUsers::loginOf(intval($user->id))?->id);

        // a person is not
        $this->assertFalse(AiAgentUsers::is($this->admin()));
        $this->assertFalse(AiAgentUsers::isUser(intval($this->admin()->base_user_id)));
        $this->assertNull(AiAgentUsers::loginOf(intval($this->admin()->base_user_id)));

        // no name: the default name
        $this->assertSame(strval(exmtrans('ai_agent.default_user_name')), AiAgentUsers::create('  ')->base_user?->getValue('user_name'));
    }

    public function testNoDoorLetsItIn(): void
    {
        $login = AiAgentUsers::create('AI agent');
        $this->assertFalse(AccountGate::mayEnter($login));
        $this->assertTrue(AccountGate::refusesApi($login));
        $this->assertSame(strval(exmtrans('ai_agent.cannot_sign_in')), AccountGate::refusal($login));
        // a person still comes in
        $this->assertTrue(AccountGate::mayEnter($this->admin()));

        // the pages: signed out
        $this->be($login);
        $this->get(admin_url())->assertRedirect(admin_url('auth/login'));

        // the login page, even with the right password
        \Auth::guard('admin')->logout();
        $this->flushSession();
        $login->password = 'a-password-1234';
        $login->save();
        $code = strval($login->base_user?->getValue('user_code'));
        $this->post(admin_url('auth/login'), ['username' => $code, 'password' => 'a-password-1234'])
            ->assertRedirect(admin_url('auth/login'))
            ->assertSessionHasErrors(['username' => strval(exmtrans('ai_agent.cannot_sign_in'))]);
        $this->assertGuest('admin');

        // another login of the same user (as made later by SSO) is of the AI agent too
        $other = $login->replicate();
        $other->user_type = 'user';
        $other->login_provider = 'sso_test';
        $other->save();
        AiAgentUsers::forget();
        $this->assertTrue(AiAgentUsers::is($other));
        $this->assertFalse(AccountGate::mayEnter($other));
    }

    public function testTheNightOfTheAccountsNotUsedLeavesIt(): void
    {
        $login = AiAgentUsers::create('AI agent');
        Features::save([AccountInactivity::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::account_inactivity(['warn_days' => 30, 'stop_days' => 10, 'exclude_admins' => true, 'exclude_api' => true]);
        System::account_inactivity_since(Carbon::now()->subYears(5)->format('Y-m-d H:i:s'));
        System::clearCache();
        Features::reset();
        try {
            $later = Carbon::now()->addDays(400);
            AccountInactivity::run($later);
            AccountInactivity::run($later->copy()->addDays(11));
            $this->assertNull($login->refresh()->inactivity_warned_at);
            $this->assertFalse(AccountSuspensions::isSuspended($login));
            // in no organization: not listed to look at
            $this->assertNotContains(intval($login->base_user_id), AccountInactivity::withoutOrganization());
        } finally {
            System::account_inactivity([]);
            System::account_inactivity_since(null);
            System::account_inactivity_ran(null);
            Features::save([AccountInactivity::FEATURE => ['enabled' => false, 'role_groups' => null]]);
            System::clearCache();
            Features::reset();
        }
    }
}
