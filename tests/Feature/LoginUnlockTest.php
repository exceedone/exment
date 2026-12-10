<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Auth\LoginThrottle;
use Exceedone\Exment\Controllers\AuthController;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Middleware\VerifyCsrfToken;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * The failed logins are cleared by a right code of the 2-step verification, by a new password
 * (the change of the first login or of an old password, and "forgot password"), and by
 * exment:login-unlock (a user from any IP address, or all the users).
 */
class LoginUnlockTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var string[] the names the generations were kept for */
    private $names = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Notification::fake();
        Mail::fake();
        config(['exment.throttle' => true, 'exment.max_attempts' => 3, 'exment.decay_minutes' => 60]);
    }

    protected function tearDown(): void
    {
        // the keys of the other tests stay as they were
        $cache = app('cache')->store(config('cache.limiter'));
        $cache->forget(LoginThrottle::GENERATION_KEY . '*');
        foreach ($this->names as $name) {
            $cache->forget(LoginThrottle::GENERATION_KEY . strtolower($name));
        }
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    public function testARightCodeOfThe2StepVerificationClearsTheWrongTries(): void
    {
        config(['exment.login_use_2factor' => true]);
        System::login_use_2factor(true);
        System::clearCache();
        $user = $this->user(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->be($user);
        $key = LoginThrottle::twoFactorKey($user->id);
        $this->limiter()->clear($key);

        $this->tryCode('000000');
        $this->tryCode('000000');
        $this->assertSame(2, $this->limiter()->attempts($key));

        \DB::table(SystemTableName::EMAIL_CODE_VERIFY)->insert([
            'login_user_id' => $user->id,
            'email' => $user->email,
            'verify_code' => '123456',
            'verify_type' => '2factor_email',
            'valid_period_datetime' => Carbon::now()->addMinutes(10)->format('Y/m/d H:i'),
        ]);
        $this->tryCode('123456')->assertRedirect(admin_url(''));
        $this->assertTrue(boolval(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR)));
        $this->assertSame(0, $this->limiter()->attempts($key), 'the wrong tries before the right code are not counted any more');
    }

    public function testAChangedPasswordClearsTheFailedLogins(): void
    {
        $user = $this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->lockOut($user, ['192.0.2.7', '2001:db8:1:2::a']);

        $this->be($user);
        $this->withSession([Define::SYSTEM_KEY_SESSION_FIRST_CHANGE_PASSWORD => true])
            ->post(admin_url('auth/change'), [
                'current_password' => 'adminadmin',
                'password' => 'NewPassw0rd1',
                'password_confirmation' => 'NewPassw0rd1',
            ])->assertRedirect(admin_url('auth/login'));

        $this->assertUnlocked($user, ['192.0.2.7', '2001:db8:1:2::a']);
    }

    public function testAPasswordResetClearsTheFailedLogins(): void
    {
        $user = $this->user(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertNotEmpty($user->email);
        $this->lockOut($user, ['192.0.2.8']);

        $token = \Password::broker('exment_admins')->createToken($user);
        $new = 'Reset-Unlock-2026!';
        $this->withoutMiddleware(VerifyCsrfToken::class)
            ->from(admin_url('auth/reset/' . $token))
            ->post(admin_url('auth/reset/' . $token), [
                'token' => $token,
                'password' => $new,
                'password_confirmation' => $new,
            ])->assertRedirect();
        $this->assertTrue(\Hash::check($new, \DB::table('login_users')->where('id', $user->id)->value('password')));

        $this->assertUnlocked($user, ['192.0.2.8']);
    }

    public function testTheCommandUnlocksAUserFromEveryAddress(): void
    {
        $user = $this->user(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $other = $this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->lockOut($user, ['192.0.2.9', '2001:db8:9::1']);
        $this->lockOut($other, ['192.0.2.9']);

        $code = $this->artisan('exment:login-unlock', ['username' => strval($user->base_user->getValue('user_code'))]);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $code);
        $code->assertExitCode(0)->run();

        $this->assertUnlocked($user, ['192.0.2.9', '2001:db8:9::1']);
        $this->assertTrue($this->limiter()->tooManyAttempts($this->formKey($other, '192.0.2.9'), 3), 'another user stays locked');
    }

    public function testTheCommandUnlocksAllTheUsers(): void
    {
        $user = $this->user(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $other = $this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->lockOut($user, ['192.0.2.10']);
        $this->lockOut($other, ['192.0.2.11']);

        $code = $this->artisan('exment:login-unlock', ['--all' => true]);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $code);
        $code->assertExitCode(0)->run();

        $this->assertUnlocked($user, ['192.0.2.10']);
        $this->assertUnlocked($other, ['192.0.2.11']);
    }

    public function testTheCommandWantsAName(): void
    {
        $code = $this->artisan('exment:login-unlock');
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $code);
        $code->assertExitCode(1)->run();
    }

    // ------------------------------------------------------------------ //

    private function user(string $id): LoginUser
    {
        $user = LoginUser::find($id);
        $this->assertInstanceOf(LoginUser::class, $user);
        foreach (LoginThrottle::names($user) as $name) {
            $this->names[] = $name;
        }
        return $user;
    }

    private function limiter(): RateLimiter
    {
        return app(RateLimiter::class);
    }

    /**
     * The failed logins of the login form (by the user code) and of the 2-step verification, up to the limit.
     *
     * @param string[] $ips
     */
    private function lockOut(LoginUser $user, array $ips): void
    {
        foreach ($ips as $ip) {
            $key = $this->formKey($user, $ip);
            for ($i = 0; $i < 3; $i++) {
                $this->limiter()->hit($key, 3600);
            }
            $this->assertTrue($this->limiter()->tooManyAttempts($key, 3));
        }
        $key = LoginThrottle::twoFactorKey($user->id);
        for ($i = 0; $i < 3; $i++) {
            $this->limiter()->hit($key, 3600);
        }
        $this->assertTrue($this->limiter()->tooManyAttempts($key, 3));
    }

    /**
     * @param string[] $ips
     */
    private function assertUnlocked(LoginUser $user, array $ips): void
    {
        foreach ($ips as $ip) {
            $this->assertFalse($this->limiter()->tooManyAttempts($this->formKey($user, $ip), 3), "the login form from $ip");
        }
        $this->assertFalse($this->limiter()->tooManyAttempts(LoginThrottle::twoFactorKey($user->id), 3), 'the 2-step verification');
    }

    /**
     * The key of the login form (AuthController) for the user code of the user and an address.
     */
    private function formKey(LoginUser $user, string $ip): string
    {
        $controller = (new \ReflectionClass(AuthController::class))->newInstanceWithoutConstructor();
        $username = new \ReflectionMethod(AuthController::class, 'username');
        $username->setAccessible(true);
        $field = strval($username->invoke($controller));
        $method = new \ReflectionMethod(AuthController::class, 'throttleKey');
        $method->setAccessible(true);

        $request = Request::create('/admin/auth/login', 'POST', [$field => strval($user->base_user->getValue('user_code'))], [], [], ['REMOTE_ADDR' => $ip]);
        return strval($method->invoke($controller, $request));
    }

    /**
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function tryCode(string $code)
    {
        System::clearRequestSession();
        return $this->post(admin_url('auth-2factor/verify'), ['verify_code' => $code]);
    }
}
