<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\UserSetting;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Auth2factor\Auth2factorService;
use Exceedone\Exment\Services\Auth2factor\Auth2factorSettings;
use Exceedone\Exment\Services\Auth2factor\Providers\Email;
use Exceedone\Exment\Services\Auth2factor\RememberedDevices;
use Exceedone\Exment\Services\LogManagement\LogWriter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * The 2-step verification asked again in a session (ISS03091):
 * - a user logged in before it was turned on is asked, and gets a code on the page (no new login);
 * - on, off and on again: the verification of before is not good any more;
 * - "later" in the grace period is good only until the end of the grace period;
 * - "send the code again" is limited;
 * - off: nothing changes; SAML and OAuth: as before.
 */
class Auth2factorReverifyTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var LoginUser */
    private $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Notification::fake();
        Mail::fake();
        config([
            'exment.login_use_2factor' => true,
            'exment.login_2factor_required' => false,
            'exment.login_2factor_grace_days' => 0,
            'exment.login_2factor_valid_period' => 10,
            'exment.log_write_mode' => LogWriter::MODE_SYNC,
        ]);
        System::login_use_2factor(true);
        System::login_2factor_provider('email');
        System::login_2factor_valid_period(null);
        System::login_2factor_grace_days(null);
        System::login_2factor_remember_days(0);
        System::login_2factor_started_at(null);
        System::clearCache();
        RememberedDevices::resetTableCache();

        $user = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertInstanceOf(LoginUser::class, $user);
        $this->user = $user;
        $this->user->setSettingValue(implode('.', [UserSetting::USER_SETTING, Auth2factorSettings::SETTING_EMAIL_ENROLLED]), null);
        $this->user->setSettingValue(implode('.', [UserSetting::USER_SETTING, 'login_2factor_provider']), null);
        $this->be($user);
        app(RateLimiter::class)->clear('2factor|' . $user->id);
        app(RateLimiter::class)->clear(Email::sendKey($user->id));
        \DB::table(SystemTableName::EMAIL_CODE_VERIFY)->where('login_user_id', $user->id)->delete();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(RateLimiter::class)->clear('2factor|' . $this->user->id);
        app(RateLimiter::class)->clear(Email::sendKey($this->user->id));
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function startedAt(Carbon $at): void
    {
        System::login_2factor_started_at($at);
        System::clearCache();
        System::clearRequestSession();
    }

    /**
     * The code of the user now (read from the database every time).
     *
     * @phpstan-impure
     */
    protected function codeRow(): ?\stdClass
    {
        /** @var \stdClass|null */
        return \DB::table(SystemTableName::EMAIL_CODE_VERIFY)
            ->where('login_user_id', $this->user->id)->where('verify_type', '2factor_email')->first();
    }

    // a session from before it was turned on ---------------------------------

    public function testASessionFromBeforeIsAskedAndGetsACodeWithoutANewLogin(): void
    {
        // logged in while it was off: no flag in the session
        $this->get(admin_url('auth/setting'))->assertRedirect(admin_url('auth-2factor'));
        $this->assertNull($this->codeRow());

        // the page sends a code
        $this->get(admin_url('auth-2factor'))->assertOk()->assertSee('verify_code', false)
            ->assertSee(exmtrans('2factor.resend_code'), false);
        $row = $this->codeRow();
        $this->assertNotNull($row);

        // shown again: no second code while the first is good
        $this->get(admin_url('auth-2factor'))->assertOk();
        $this->assertSame($row->verify_code, $this->codeRow()->verify_code);

        // the code passes, in the same login
        System::clearRequestSession();
        $this->post(admin_url('auth-2factor/verify'), ['verify_code' => $row->verify_code])->assertRedirect(admin_url(''));
        $this->assertTrue(Auth2factorService::sessionPasses());
        $this->get(admin_url('auth/setting'))->assertOk();
    }

    public function testAVerificationBeforeTheStartIsAskedAgain(): void
    {
        Carbon::setTestNow(Carbon::now()->subHour());
        Auth2factorService::markSession();
        Carbon::setTestNow();
        $this->startedAt(Carbon::now());

        $this->assertFalse(Auth2factorService::sessionPasses());
        $this->get(admin_url('auth/setting'))->assertRedirect(admin_url('auth-2factor'));
        // the old flag taken away
        $this->assertFalse(boolval(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR)));
    }

    public function testTheFlagWithoutTheTimeIsAskedAgain(): void
    {
        session([Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR => true]);
        $this->assertFalse(Auth2factorService::sessionPasses());
        $this->get(admin_url('auth/setting'))->assertRedirect(admin_url('auth-2factor'));
    }

    public function testOnOffOnMakesTheVerificationOfBeforeNoGood(): void
    {
        // on: passed
        $this->startedAt(Carbon::now()->subDays(2));
        Carbon::setTestNow(Carbon::now()->subDay());
        Auth2factorService::markSession();
        Carbon::setTestNow();
        $this->assertTrue(Auth2factorService::sessionPasses());
        $this->get(admin_url('auth/setting'))->assertOk();

        // off: nothing asked
        System::login_use_2factor(false);
        System::login_2factor_started_at(null);
        System::clearCache();
        $this->get(admin_url('auth/setting'))->assertOk();

        // on again (now): the verification of yesterday is not good
        System::login_use_2factor(true);
        $this->startedAt(Carbon::now());
        $this->get(admin_url('auth/setting'))->assertRedirect(admin_url('auth-2factor'));
    }

    public function testTheAdministratorWhoTurnsItOnIsNotAskedAgain(): void
    {
        System::login_use_2factor(false);
        System::clearCache();
        $admin = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertInstanceOf(LoginUser::class, $admin);
        $this->be($admin);
        Carbon::setTestNow(Carbon::now()->subHour());
        Auth2factorService::markSession();
        Carbon::setTestNow();
        System::clearRequestSession();

        \DB::table(SystemTableName::EMAIL_CODE_VERIFY)->insert([
            'login_user_id' => $admin->id,
            'email' => $admin->email,
            'verify_code' => '654321',
            'verify_type' => '2factor_system',
            'valid_period_datetime' => Carbon::now()->addMinutes(10)->format('Y/m/d H:i'),
        ]);
        $this->post(admin_url('login_setting/2factor'), [
            'login_use_2factor' => '1',
            'login_2factor_provider' => 'email',
            'login_2factor_valid_period' => '',
            'login_2factor_grace_days' => '',
            'login_2factor_remember_days' => '0',
            'login_2factor_verify_code' => '654321',
        ])->assertSessionHasNoErrors()->assertRedirect(admin_url('login_setting'));

        System::clearCache();
        System::clearRequestSession();
        $this->assertNotNull(System::login_2factor_started_at());
        $this->assertTrue(Auth2factorService::sessionPasses());
        $this->get(admin_url('login_setting'))->assertOk();
    }

    // "later" in the grace period ------------------------------------------

    public function testLaterEndsWithTheGracePeriod(): void
    {
        System::login_2factor_grace_days(7);
        $this->startedAt(Carbon::now()->subDay());
        $this->user->created_at = Carbon::now()->subDays(30);
        $this->user->save();
        System::clearRequestSession();

        $this->post(admin_url('auth-2factor/later'))->assertRedirect(admin_url(''));
        $this->get(admin_url('auth/setting'))->assertOk();
        $this->assertNotNull(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR_LATER_UNTIL));

        // the grace period is over: the same session is asked for the code
        Carbon::setTestNow(Carbon::now()->addDays(7));
        System::clearRequestSession();
        $this->assertFalse(Auth2factorService::sessionPasses());
        $this->get(admin_url('auth/setting'))->assertRedirect(admin_url('auth-2factor'));
        $this->get(admin_url('auth-2factor'))->assertOk()->assertSee('verify_code', false)
            ->assertDontSee(exmtrans('2factor.grace_later'), false);
        $this->assertNotNull($this->codeRow());
    }

    // "send the code again" ------------------------------------------------

    public function testSendTheCodeAgainIsLimited(): void
    {
        // the page sends the first code
        $this->get(admin_url('auth-2factor'))->assertOk();
        $this->assertNotNull($this->codeRow());
        \DB::table(SystemTableName::EMAIL_CODE_VERIFY)->where('login_user_id', $this->user->id)->update(['verify_code' => '000000']);

        // at once: refused, the code of before kept
        $this->post(admin_url('auth-2factor/resend'))->assertRedirect(admin_url('auth-2factor'))
            ->assertSessionHas(Email::SESSION_RESEND_WAIT);
        $this->assertSame('000000', strval($this->codeRow()->verify_code));

        // after the interval: a new code, and the one of before is no good
        Carbon::setTestNow(Carbon::now()->addSeconds(Email::SEND_INTERVAL_SECONDS + 1));
        $this->post(admin_url('auth-2factor/resend'))->assertRedirect(admin_url('auth-2factor'))
            ->assertSessionHas(Email::SESSION_RESENT);
        $this->assertNotSame('000000', strval($this->codeRow()->verify_code));
        $this->assertSame(1, \DB::table(SystemTableName::EMAIL_CODE_VERIFY)->where('login_user_id', $this->user->id)->where('verify_type', '2factor_email')->count());

        // the page shows that it was sent
        $this->get(admin_url('auth-2factor'))->assertOk();
    }

    public function testTheMessageOfSendingIsShown(): void
    {
        $this->withSession([Email::SESSION_RESENT => exmtrans('2factor.message.code_resent')])
            ->get(admin_url('auth-2factor'))->assertOk()->assertSee(exmtrans('2factor.message.code_resent'), false);
    }

    // off, SSO, remembered browsers ----------------------------------------

    public function testOffAsksNothing(): void
    {
        System::login_use_2factor(false);
        System::clearCache();
        $this->get(admin_url('auth/setting'))->assertOk();
        $this->assertNull($this->codeRow());
    }

    public function testALoginBySsoPassesAsBefore(): void
    {
        Carbon::setTestNow(Carbon::now()->subDay());
        Auth2factorService::markSession(null, true);
        Carbon::setTestNow();
        $this->startedAt(Carbon::now());

        $this->assertTrue(boolval(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR)));
        $this->assertTrue(Auth2factorService::sessionPasses());
        $this->get(admin_url('auth/setting'))->assertOk();
    }

    public function testARememberedBrowserKeepsTheTime(): void
    {
        Auth2factorService::passByRememberedDevice($this->user);
        $this->assertIsNumeric(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR_AT));
        $this->assertTrue(Auth2factorService::sessionPasses());
    }
}
