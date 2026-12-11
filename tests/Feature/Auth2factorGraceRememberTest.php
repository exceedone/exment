<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\UserSetting;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\OperationLog;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Auth2factor\Auth2factorService;
use Exceedone\Exment\Services\Auth2factor\Auth2factorSettings;
use Exceedone\Exment\Services\Auth2factor\Providers\Email;
use Exceedone\Exment\Services\Auth2factor\RememberedDevices;
use Exceedone\Exment\Services\LogManagement\LogWriter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * The settings of the 2-step verification added in 8.0: the grace period of the registration,
 * the remembered browsers, and the minutes of the codes set on the screen. Every default keeps
 * the behaviour of before.
 */
class Auth2factorGraceRememberTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var LoginUser */
    private $user;

    /** @var LoginUser */
    private $user2;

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
        $user2 = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertInstanceOf(LoginUser::class, $user2);
        $this->user2 = $user2;
        $this->user->setSettingValue(implode('.', [UserSetting::USER_SETTING, Auth2factorSettings::SETTING_EMAIL_ENROLLED]), null);
        $this->user->setSettingValue(implode('.', [UserSetting::USER_SETTING, 'login_2factor_provider']), null);
        $this->be($user);
        app(RateLimiter::class)->clear('2factor|' . $user->id);
        app(RateLimiter::class)->clear(Email::sendKey($user->id));
    }

    protected function tearDown(): void
    {
        app(RateLimiter::class)->clear('2factor|' . $this->user->id);
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function setGrace(int $days, Carbon $startedAt): void
    {
        System::login_2factor_grace_days($days);
        System::login_2factor_started_at($startedAt);
        System::clearCache();
        System::clearRequestSession();
    }

    protected function lastLog(string $event): ?OperationLog
    {
        LogWriter::flush();
        /** @var OperationLog|null */
        return OperationLog::query()->where('path', 'auth-2factor/' . $event)->orderByDesc('id')->first();
    }

    // the defaults ---------------------------------------------------------

    public function testTheDefaultsKeepTheBehaviourOfBefore(): void
    {
        $this->assertSame(10, Auth2factorSettings::validPeriod());
        $this->assertSame(0, Auth2factorSettings::graceDays());
        $this->assertSame(0, Auth2factorSettings::rememberDays());
        $this->assertFalse(Auth2factorSettings::inGrace($this->user));
        $this->assertFalse(RememberedDevices::available($this->user));

        // the page asks for the code, as before
        $this->get(admin_url('auth-2factor'))->assertOk()->assertSee('verify_code', false)->assertDontSee('remember_device', false);
    }

    // 3. the minutes of the codes -----------------------------------------

    public function testTheValueOfTheScreenWinsOverEnv(): void
    {
        config(['exment.login_2factor_valid_period' => 15]);
        $this->assertSame(15, Auth2factorSettings::validPeriod());

        System::login_2factor_valid_period(25);
        System::clearCache();
        $this->assertSame(25, Auth2factorSettings::validPeriod());

        Carbon::setTestNow(Carbon::create(2027, 4, 1, 9, 0, 0));
        try {
            (new Email())->insertVerify();
            $row = \DB::table(SystemTableName::EMAIL_CODE_VERIFY)
                ->where('login_user_id', $this->user->id)->where('verify_type', '2factor_email')->first();
            $this->assertNotNull($row);
            $this->assertSame('2027-04-01 09:25', Carbon::parse($row->valid_period_datetime)->format('Y-m-d H:i'));
        } finally {
            Carbon::setTestNow();
        }

        // empty on the screen: .env again
        System::login_2factor_valid_period(null);
        System::clearCache();
        $this->assertSame(15, Auth2factorSettings::validPeriod());
    }

    // 1. the grace period -------------------------------------------------

    public function testTheGraceDaysOfEnvAreUsedWhenTheScreenIsEmpty(): void
    {
        config(['exment.login_2factor_grace_days' => 30]);
        $this->assertSame(30, Auth2factorSettings::graceDays());
        System::login_2factor_grace_days(0);
        System::clearCache();
        $this->assertSame(0, Auth2factorSettings::graceDays());
    }

    public function testLaterPassesBeforeTheDeadline(): void
    {
        $this->setGrace(7, Carbon::now()->subDay());
        $this->assertTrue(Auth2factorSettings::inGrace($this->user));

        $deadline = Auth2factorSettings::graceDeadline($this->user);
        $this->assertNotNull($deadline);
        $this->get(admin_url('auth-2factor'))
            ->assertOk()
            ->assertSee(exmtrans('2factor.message.grace', ['date' => $deadline->format('Y/m/d')]), false)
            ->assertSee(exmtrans('2factor.grace_later'), false)
            ->assertSee(exmtrans('2factor.grace_enroll'), false);

        $this->post(admin_url('auth-2factor/later'))->assertRedirect(admin_url(''));
        $this->assertTrue(boolval(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR)));
        $this->assertNotNull($this->lastLog('later'));
    }

    public function testTheCodeIsRequiredAfterTheDeadline(): void
    {
        $this->setGrace(7, Carbon::now()->subDays(8));
        // a user made before the start: counted from the start
        $this->user->created_at = Carbon::now()->subDays(30);
        $this->user->save();
        System::clearRequestSession();

        $this->assertFalse(Auth2factorSettings::inGrace($this->user));
        $this->get(admin_url('auth-2factor'))->assertOk()->assertSee('verify_code', false)->assertDontSee(exmtrans('2factor.grace_later'), false);

        $this->post(admin_url('auth-2factor/later'))->assertRedirect(admin_url('auth-2factor'));
        $this->assertFalse(boolval(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR)));
    }

    public function testAUserMadeLaterHasTheWholeGracePeriod(): void
    {
        $this->setGrace(7, Carbon::now()->subDays(8));
        $this->user->created_at = Carbon::now()->subDays(2);
        $this->user->save();
        System::clearRequestSession();

        $this->assertTrue(Auth2factorSettings::inGrace($this->user));
        $this->assertSame(
            $this->user->created_at->copy()->addDays(7)->format('Y-m-d H:i'),
            Auth2factorSettings::graceDeadline($this->user)->format('Y-m-d H:i')
        );
    }

    public function testARegisteredUserHasNoGracePeriod(): void
    {
        $this->setGrace(7, Carbon::now()->subDay());
        Auth2factorSettings::markEmailEnrolled($this->user);
        System::clearRequestSession();
        $this->assertFalse(Auth2factorSettings::inGrace($this->user));
    }

    public function testASiteThatHadItOnBeforeHasNoGracePeriod(): void
    {
        // the start not kept (2-step verification on before this version): no grace period
        System::login_2factor_grace_days(7);
        System::clearCache();
        $this->assertNull(Auth2factorSettings::graceDeadline($this->user));
        $this->assertFalse(Auth2factorSettings::inGrace($this->user));
    }

    public function testRegisterNowSendsTheCodeAndEndsTheGrace(): void
    {
        $this->setGrace(7, Carbon::now()->subDay());
        $this->post(admin_url('auth-2factor/enroll'))->assertRedirect(admin_url('auth-2factor'));
        $this->get(admin_url('auth-2factor'))->assertOk()->assertSee('verify_code', false);

        $row = \DB::table(SystemTableName::EMAIL_CODE_VERIFY)
            ->where('login_user_id', $this->user->id)->where('verify_type', '2factor_email')->first();
        $this->assertNotNull($row);

        System::clearRequestSession();
        $this->post(admin_url('auth-2factor/verify'), ['verify_code' => $row->verify_code])->assertRedirect(admin_url(''));
        System::clearRequestSession();
        $this->assertTrue(Auth2factorSettings::enrolled($this->user));
        $this->assertFalse(Auth2factorSettings::inGrace($this->user));
    }

    public function testRequiredByEnvIsOnAndStartsTheGraceWhenFirstSeen(): void
    {
        config(['exment.login_use_2factor' => false, 'exment.login_2factor_required' => true, 'exment.login_2factor_grace_days' => 30]);
        System::login_use_2factor(false);
        System::clearCache();

        $this->assertTrue(Auth2factorSettings::enabled());
        $this->assertNull(System::login_2factor_started_at());
        Carbon::setTestNow(Carbon::create(2027, 4, 1, 9, 0, 0));
        try {
            $this->user->created_at = Carbon::create(2026, 1, 1);
            $this->user->save();
            $deadline = Auth2factorSettings::graceDeadline($this->user);
            $this->assertSame('2027-05-01', $deadline->format('Y-m-d'));
            System::clearCache();
            $this->assertNotNull(System::login_2factor_started_at());
        } finally {
            Carbon::setTestNow();
        }

        // the screen cannot turn it off (the start kept in 2027 above is put back to now: a
        // verification before the start is asked again)
        System::login_2factor_started_at(Carbon::now()->subMinute());
        System::clearCache();
        $this->asAdmin();
        $this->get(admin_url('login_setting'))->assertOk()->assertSee(exmtrans('2factor.required_fixed'), false);
    }

    // 2. the remembered browsers ------------------------------------------

    protected function rememberOn(int $days = 30): void
    {
        System::login_2factor_remember_days($days);
        System::clearCache();
    }

    /**
     * @return array{0: string, 1: string, 2: \Symfony\Component\HttpFoundation\Cookie}
     */
    protected function rememberFor(LoginUser $user, string $url = 'http://localhost/admin'): array
    {
        $cookie = RememberedDevices::remember($user, Request::create($url, 'POST', [], [], [], ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0']));
        $this->assertNotNull($cookie);
        return [$cookie->getName(), strval($cookie->getValue()), $cookie];
    }

    protected function passesWith(LoginUser $user, string $name, string $value): bool
    {
        return RememberedDevices::passes($user, Request::create('http://localhost/admin', 'GET', [], [$name => $value]));
    }

    public function testTheCookieFlags(): void
    {
        $this->rememberOn(30);
        [$name, $value, $cookie] = $this->rememberFor($this->user);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertFalse($cookie->isSecure());
        $this->assertSame('lax', strtolower(strval($cookie->getSameSite())));
        $this->assertSame(RememberedDevices::cookiePath(), $cookie->getPath());
        $this->assertStringStartsWith(RememberedDevices::COOKIE_PREFIX, $name);
        // the id of the user is not in the name; the value is random hex only
        $this->assertNotSame(RememberedDevices::COOKIE_PREFIX . $this->user->id, $name);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{24}\.[0-9a-f]{64}\z/', $value);
        $this->assertEqualsWithDelta(Carbon::now()->addDays(30)->getTimestamp(), $cookie->getExpiresTime(), 120);

        // on HTTPS: Secure
        [, , $secure] = $this->rememberFor($this->user, 'https://localhost/admin');
        $this->assertTrue($secure->isSecure());

        // SESSION_SECURE_COOKIE (a proxy that does not tell the request was HTTPS): Secure too
        config(['session.secure' => true]);
        [, , $configured] = $this->rememberFor($this->user);
        $this->assertTrue($configured->isSecure());
        config(['session.secure' => null]);

        // the table keeps the hash, not the verifier
        $verifier = explode('.', $value)[1];
        $this->assertSame(0, \DB::table(RememberedDevices::TABLE)->where('token_hash', $verifier)->count());
        $this->assertSame(1, \DB::table(RememberedDevices::TABLE)->where('token_hash', hash('sha256', $verifier))->count());
    }

    public function testARememberedTokenSkipsTheCode(): void
    {
        $this->rememberOn(30);
        [$name, $value] = $this->rememberFor($this->user);
        $this->assertTrue($this->passesWith($this->user, $name, $value));

        // through the pages: the code is not asked
        $this->withCookie($name, $value)->get(admin_url('auth/setting'))->assertOk();
        $this->assertTrue(boolval(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR)));
    }

    public function testWithoutATokenTheCodeIsAsked(): void
    {
        $this->rememberOn(30);
        $this->get(admin_url('auth/setting'))->assertRedirect(admin_url('auth-2factor'));
    }

    public function testATokenOfAnotherUserDoesNotSkip(): void
    {
        $this->rememberOn(30);
        [$name, $value] = $this->rememberFor($this->user2);
        // the value of user2 under its own name and under the name of user1
        $this->assertFalse($this->passesWith($this->user, $name, $value));
        $this->assertFalse($this->passesWith($this->user, RememberedDevices::cookieName($this->user), $value));
        $this->assertNotSame(RememberedDevices::cookieName($this->user), RememberedDevices::cookieName($this->user2));
    }

    public function testAnExpiredTokenDoesNotSkip(): void
    {
        $this->rememberOn(30);
        [$name, $value] = $this->rememberFor($this->user);
        \DB::table(RememberedDevices::TABLE)->where('login_user_id', $this->user->id)->update(['expires_at' => Carbon::now()->subMinute()]);
        $this->assertFalse($this->passesWith($this->user, $name, $value));
    }

    public function testAWrongVerifierDoesNotSkip(): void
    {
        $this->rememberOn(30);
        [$name, $value] = $this->rememberFor($this->user);
        [$selector] = explode('.', $value);
        $this->assertFalse($this->passesWith($this->user, $name, $selector . '.' . str_repeat('0', 64)));
        $this->assertFalse($this->passesWith($this->user, $name, 'not-a-token'));
    }

    public function testATokenAfterThePasswordChangeDoesNotSkip(): void
    {
        $this->rememberOn(30);
        [$name, $value] = $this->rememberFor($this->user);
        $this->user->password = 'Another-password-123!';
        $this->user->save();
        $this->assertFalse($this->passesWith($this->user, $name, $value));
    }

    public function testATokenAfterTheProviderChangeDoesNotSkip(): void
    {
        $this->rememberOn(30);
        [$name, $value] = $this->rememberFor($this->user);
        $this->user->setSettingValue(implode('.', [UserSetting::USER_SETTING, 'login_2factor_provider']), 'google');
        System::clearRequestSession();
        $this->assertFalse($this->passesWith($this->user, $name, $value));
    }

    public function testRememberedOffMeansNoSkip(): void
    {
        $this->rememberOn(30);
        [$name, $value] = $this->rememberFor($this->user);
        $this->rememberOn(0);
        $this->assertFalse($this->passesWith($this->user, $name, $value));
    }

    public function testTheCheckboxRemembersTheDeviceAndIsLogged(): void
    {
        $this->rememberOn(14);
        $this->get(admin_url('auth-2factor'))->assertOk()
            ->assertSee(exmtrans('2factor.remember_device', ['days' => 14]), false);

        \DB::table(SystemTableName::EMAIL_CODE_VERIFY)->insert([
            'login_user_id' => $this->user->id,
            'email' => $this->user->email,
            'verify_code' => '123456',
            'verify_type' => '2factor_email',
            'valid_period_datetime' => Carbon::now()->addMinutes(10)->format('Y/m/d H:i'),
        ]);
        System::clearRequestSession();
        $response = $this->post(admin_url('auth-2factor/verify'), ['verify_code' => '123456', 'remember_device' => '1']);
        $response->assertRedirect(admin_url(''));
        $response->assertCookie(RememberedDevices::cookieName($this->user));
        $this->assertSame(1, \DB::table(RememberedDevices::TABLE)->where('login_user_id', $this->user->id)->count());
        $this->assertNotNull($this->lastLog('device_remembered'));
    }

    public function testTheUserClearsTheDevices(): void
    {
        $this->rememberOn(30);
        [$name, $value] = $this->rememberFor($this->user);
        Auth2factorService::markSession();

        $this->get(admin_url('auth/setting'))->assertOk()->assertSee(exmtrans('2factor.devices_clear'), false);
        $this->post(admin_url('auth/setting/2factor-devices/clear'))->assertRedirect(admin_url('auth/setting'));
        $this->assertFalse($this->passesWith($this->user, $name, $value));
        $this->assertNotNull($this->lastLog('devices_cleared'));
    }

    public function testAnAdministratorClearsTheDevicesOfAUser(): void
    {
        $this->rememberOn(30);
        [$name, $value] = $this->rememberFor($this->user);
        $this->asAdmin();

        $this->post(admin_urls('loginuser', $this->user->base_user_id, '2factor-devices', 'clear'))
            ->assertRedirect(admin_urls('loginuser', $this->user->base_user_id, 'edit'));
        $this->assertFalse($this->passesWith($this->user, $name, $value));
    }

    public function testAUserCannotClearTheDevicesOfAnother(): void
    {
        $this->rememberOn(30);
        [$name, $value] = $this->rememberFor($this->user2);
        Auth2factorService::markSession();

        // user1 has no permission of the login users: refused, nothing cleared
        // (as ajax: the page of the error of the permission ends the process)
        $response = $this->post(admin_urls('loginuser', $this->user2->base_user_id, '2factor-devices', 'clear'), [], ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertNotSame(302, $response->getStatusCode());
        $this->assertTrue($this->passesWith($this->user2, $name, $value));
    }

    public function testSuspendingForgetsTheDevices(): void
    {
        $this->rememberOn(30);
        [$name, $value] = $this->rememberFor($this->user);
        if (!\Exceedone\Exment\Services\AccountSuspensions::columnsExist()) {
            $this->markTestSkipped('the columns of the suspension are not there');
        }
        \Exceedone\Exment\Services\AccountSuspensions::suspend($this->user, 'test', intval(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->assertSame(0, \DB::table(RememberedDevices::TABLE)->where('login_user_id', $this->user->id)->count());
    }

    public function testTurningOffForgetsEveryDevice(): void
    {
        $this->rememberOn(30);
        $this->rememberFor($this->user);
        $this->rememberFor($this->user2);
        $this->asAdmin();
        $this->post(admin_url('login_setting/2factor'), [
            'login_use_2factor' => '0',
            'login_2factor_provider' => 'email',
            'login_2factor_remember_days' => '30',
            'login_2factor_verify_code' => 'not-checked-when-off',
        ]);
        $this->assertSame(0, \DB::table(RememberedDevices::TABLE)->count());
        System::clearCache();
        $this->assertNull(System::login_2factor_started_at());
    }

    // the login settings page: nothing stored --------------------------------

    /**
     * Nothing stored: the minutes of the codes and the days of the grace period are shown empty
     * (the value of .env), not 0. A 0 in the minutes was refused (min:1) when the page was saved.
     */
    public function testTheNumbersAreEmptyWhenNothingIsStored(): void
    {
        $this->forgetStoredNumbers();
        System::login_use_2factor(false);
        System::clearCache();
        $this->asAdmin();

        $html = $this->get(admin_url('login_setting'))->assertOk()->getContent();
        $this->assertSame('', $this->inputValue(strval($html), 'login_2factor_valid_period'));
        $this->assertSame('', $this->inputValue(strval($html), 'login_2factor_grace_days'));
        $this->assertSame('0', $this->inputValue(strval($html), 'login_2factor_remember_days'));
    }

    /**
     * Turned on with the page as it is shown: saved, and the empty numbers stay empty (.env).
     */
    public function testTurningOnWithThePageAsItIsSaves(): void
    {
        $this->forgetStoredNumbers();
        System::login_use_2factor(false);
        System::clearCache();
        $this->asAdmin();
        $admin = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertInstanceOf(LoginUser::class, $admin);
        \DB::table(SystemTableName::EMAIL_CODE_VERIFY)->insert([
            'login_user_id' => $admin->id,
            'email' => $admin->email,
            'verify_code' => '654321',
            'verify_type' => '2factor_system',
            'valid_period_datetime' => Carbon::now()->addMinutes(10)->format('Y/m/d H:i'),
        ]);

        $response = $this->post(admin_url('login_setting/2factor'), [
            'login_use_2factor' => '1',
            'login_2factor_provider' => 'email',
            'login_2factor_valid_period' => '',
            'login_2factor_grace_days' => '',
            'login_2factor_remember_days' => '0',
            'login_2factor_verify_code' => '654321',
        ]);
        $response->assertSessionHasNoErrors();
        $response->assertRedirect(admin_url('login_setting'));

        System::clearCache();
        $this->assertTrue(boolval(System::login_use_2factor()));
        $this->assertNull(System::login_2factor_valid_period());
        $this->assertNull(System::login_2factor_grace_days());
        $this->assertSame(10, Auth2factorSettings::validPeriod());
        $this->assertSame(0, Auth2factorSettings::graceDays());
    }

    protected function forgetStoredNumbers(): void
    {
        System::query()->whereIn('system_name', ['login_2factor_valid_period', 'login_2factor_grace_days', 'login_2factor_remember_days'])->delete();
        System::clearCache();
    }

    /**
     * The value of the input of the name in the page (null: no such input).
     */
    protected function inputValue(string $html, string $name): ?string
    {
        if (!preg_match('/<input\b[^>]*\bname="' . preg_quote($name, '/') . '"[^>]*>/u', $html, $input)) {
            return null;
        }
        if (!preg_match('/\svalue="([^"]*)"/u', $input[0], $value)) {
            return '';
        }
        return html_entity_decode($value[1]);
    }

    protected function asAdmin(): void
    {
        $admin = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->be($admin);
        Auth2factorService::markSession();
        System::clearRequestSession();
    }
}
