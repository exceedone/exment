<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Auth\LoginLockout;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Jobs\MailSendJob;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Notifications\MailSender;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * A guest whose rules ask for the second factor signs in with a code sent by mail, whether the
 * site uses the 2-step verification or not. Until the code is entered neither the web pages nor
 * the web API (admin/webapi/...) answer. The code comes from the template "verify_2factor" to the
 * guest's own address; wrong codes count toward the same limit as for the users. The users are
 * not changed: no code when the site does not use it, the code as before when it does.
 */
class Guest2factorLoginTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];
    protected const PASSWORD = 'Guest2fa-Pass-1234';

    /** @var array<int, int> the users whose limit of wrong codes is cleared at the end */
    protected $throttled = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Notification::fake();
        config(['exment.throttle' => true, 'exment.max_attempts' => 3, 'exment.decay_minutes' => 60]);
        System::features([GuestPolicy::FEATURE => ['enabled' => true]]);
        System::guest_policy(['require_2factor' => true]);
        $this->site2factor(false);
        Features::reset();
        GuestPolicy::forgetVisibleUsers();
    }

    protected function tearDown(): void
    {
        foreach ($this->throttled as $id) {
            app(RateLimiter::class)->clear(LoginLockout::twoFactorKey($id));
        }
        System::guest_policy([]);
        GuestPolicy::forgetVisibleUsers();
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function site2factor(bool $on): void
    {
        config(['exment.login_use_2factor' => $on]);
        System::login_use_2factor($on);
        System::clearCache();
        System::clearRequestSession();
    }

    /**
     * user2 made a guest (as GuestPolicyTest does), with a password to sign in.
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
        return $this->withPassword($this->loginUser($login->id));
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

    protected function withPassword(LoginUser $login): LoginUser
    {
        $login->password = static::PASSWORD;
        $login->password_reset_flg = 0;
        $login->save();
        $this->throttled[] = intval($login->id);
        app(RateLimiter::class)->clear(LoginLockout::twoFactorKey($login->id));
        return $this->loginUser($login->id);
    }

    protected function userCode(LoginUser $login): string
    {
        $user = getModelName(SystemTableName::USER)::withoutGlobalScopes()->findOrFail($login->base_user_id);
        return strval($user->getValue('user_code'));
    }

    /**
     * Post the login form in a new browser.
     *
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function signIn(LoginUser $login)
    {
        app('auth')->forgetGuards();
        $this->flushSession();
        System::clearRequestSession();
        return $this->post(admin_url('auth/login'), ['username' => $this->userCode($login), 'password' => static::PASSWORD]);
    }

    /**
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function tryCode(string $code)
    {
        System::clearRequestSession();
        return $this->post(admin_url('auth-2factor/verify'), ['verify_code' => $code]);
    }

    protected function passed(): bool
    {
        return boolval(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR));
    }

    protected function codeOf(LoginUser $login): ?string
    {
        $code = DB::table(SystemTableName::EMAIL_CODE_VERIFY)
            ->where('login_user_id', $login->id)
            ->where('verify_type', '2factor_email')
            ->value('verify_code');
        return is_null($code) ? null : strval($code);
    }

    protected function wrongCode(LoginUser $login): string
    {
        return $this->codeOf($login) === '000000' ? '000001' : '000000';
    }

    /**
     * The mails sent (MailSender is the notifiable of each).
     *
     * @return array<int, MailSender>
     */
    protected function mails(): array
    {
        /** @var \Illuminate\Support\Testing\Fakes\NotificationFake $fake */
        $fake = Notification::getFacadeRoot();
        $mails = [];
        foreach ($fake->sentNotifications()[MailSender::class] ?? [] as $byClass) {
            foreach ($byClass[MailSendJob::class] ?? [] as $sent) {
                $mails[] = $sent['notifiable'];
            }
        }
        return $mails;
    }

    protected function assertCodeMailTo(LoginUser $login): void
    {
        $template = getModelName(SystemTableName::MAIL_TEMPLATE)::withoutGlobalScopes()
            ->where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::VERIFY_2FACTOR)->first();
        $this->assertNotNull($template);
        $code = $this->codeOf($login);
        $this->assertNotNull($code, 'a code is made at the login');

        $mails = $this->mails();
        $this->assertCount(1, $mails, 'one mail: the code');
        $mail = $mails[0];
        $this->assertSame(strval($login->email), $mail->getTo(), "to the user's own address");
        $this->assertEquals($template->id, $mail->getMailTemplateId());
        $this->assertStringContainsString($code, strval($mail->getBody()));
    }

    /**
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function webapiGet()
    {
        System::clearRequestSession();
        return $this->get(admin_urls('webapi', 'data', TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL), static::AJAX);
    }

    /**
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function webapiPost()
    {
        System::clearRequestSession();
        return $this->post(admin_urls('webapi', 'data', TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL), ['value' => ['text' => 'guest 2fa']], static::AJAX);
    }

    protected function assertWaitsForTheCode(): void
    {
        System::clearRequestSession();
        $this->get(admin_url('dashboard'))->assertRedirect(admin_url('auth-2factor'));
        $this->webapiGet()->assertStatus(401);
        $this->webapiPost()->assertStatus(401);
    }

    public function testAGuestGetsTheCodeWhenTheSiteDoesNotUseTheSecondFactor(): void
    {
        $guest = $this->guest();
        $this->signIn($guest)->assertRedirect();
        $this->assertAuthenticatedAs($guest, 'admin');
        $this->assertCodeMailTo($guest);

        // the password only: no page, no web API
        $this->assertWaitsForTheCode();

        // a wrong code is refused
        $this->tryCode($this->wrongCode($guest));
        $this->assertFalse($this->passed());
        $this->assertWaitsForTheCode();

        // the code: signed in
        $this->tryCode(strval($this->codeOf($guest)))->assertRedirect(admin_url(''));
        $this->assertTrue($this->passed());
        System::clearRequestSession();
        $this->assertNotSame(401, $this->webapiGet()->getStatusCode());
        System::clearRequestSession();
        // ajax: a page the user may not see answers the error without ending the test process
        $page = $this->get(admin_url('dashboard'), static::AJAX);
        $this->assertNotSame(admin_url('auth-2factor'), $page->headers->get('Location'));

        // the template was read for the mail only: the guest still may not read the templates
        System::clearRequestSession();
        $this->assertFalse(CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->hasPermission(Permission::AVAILABLE_ACCESS_CUSTOM_VALUE));
        $this->assertFalse(getModelName(SystemTableName::MAIL_TEMPLATE)::query()->where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::VERIFY_2FACTOR)->exists());
        $this->assertNotSame(200, $this->get(admin_urls('data', SystemTableName::MAIL_TEMPLATE), static::AJAX)->getStatusCode());
    }

    public function testAGuestGetsTheCodeWhenTheSiteUsesTheSecondFactor(): void
    {
        $this->site2factor(true);
        $guest = $this->guest();
        $this->signIn($guest)->assertRedirect();
        $this->assertCodeMailTo($guest);
        $this->assertWaitsForTheCode();

        $this->tryCode(strval($this->codeOf($guest)))->assertRedirect(admin_url(''));
        $this->assertTrue($this->passed());
        $this->assertNotSame(401, $this->webapiGet()->getStatusCode());
    }

    public function testTheWrongCodesOfAGuestHitTheLimit(): void
    {
        $guest = $this->guest();
        $this->signIn($guest)->assertRedirect();
        $code = strval($this->codeOf($guest));
        $wrong = $this->wrongCode($guest);

        for ($i = 0; $i < 3; $i++) {
            $this->tryCode($wrong);
            $this->assertFalse($this->passed());
        }

        // after the limit even the right code is not taken
        $this->tryCode($code);
        $this->assertFalse($this->passed());
        $this->assertWaitsForTheCode();
    }

    public function testAGuestWithoutAMailAddressIsToldAndNotLeftSignedIn(): void
    {
        $guest = $this->guest();
        $user = getModelName(SystemTableName::USER)::withoutGlobalScopes()->findOrFail($guest->base_user_id);
        $user->setValue('email', null);
        $user->saved_notify(false);
        $user->save();
        System::clearCache();
        System::clearRequestSession();

        $this->signIn($guest)->assertRedirect(admin_url('auth/login'));
        $this->assertGuest('admin');
        $errors = \Exceedone\Exment\Tests\SessionBags::errors();
        $this->assertNotNull($errors);
        $this->assertSame(exmtrans('2factor.message.no_email'), $errors->first('username'));
        $this->assertCount(0, $this->mails());
        $this->assertNull($this->codeOf($guest));
    }

    public function testAUserIsNotAskedWhenTheSiteDoesNotUseTheSecondFactor(): void
    {
        $user = $this->withPassword($this->loginUser(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->signIn($user)->assertRedirect();
        $this->assertAuthenticatedAs($user, 'admin');
        $this->assertCount(0, $this->mails());
        $this->assertNull($this->codeOf($user));

        System::clearRequestSession();
        // ajax: a page the user may not see answers the error without ending the test process
        $page = $this->get(admin_url('dashboard'), static::AJAX);
        $this->assertNotSame(admin_url('auth-2factor'), $page->headers->get('Location'));
        $this->webapiGet()->assertStatus(200);
    }

    public function testAUserIsAskedAsBeforeWhenTheSiteUsesTheSecondFactor(): void
    {
        $this->site2factor(true);
        $user = $this->withPassword($this->loginUser(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->signIn($user)->assertRedirect();
        $this->assertCodeMailTo($user);
        $this->assertWaitsForTheCode();

        $this->tryCode($this->wrongCode($user));
        $this->assertFalse($this->passed());
        $this->tryCode(strval($this->codeOf($user)))->assertRedirect(admin_url(''));
        $this->assertTrue($this->passed());
        $this->webapiGet()->assertStatus(200);
    }

    public function testTheTemplateWebApiWaitsForTheSecondFactor(): void
    {
        $this->site2factor(true);
        $admin = $this->loginUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->be($admin);
        System::clearRequestSession();
        $this->post(admin_urls('webapi', 'template', 'search'), ['q' => 'x'], static::AJAX)->assertStatus(403);
        System::clearRequestSession();
        $this->delete(admin_urls('webapi', 'template', 'delete'), [], static::AJAX)->assertStatus(403);
    }
}
