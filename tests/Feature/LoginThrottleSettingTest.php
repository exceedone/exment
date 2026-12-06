<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Login\LoginThrottle;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Str;

/**
 * The limit of the failed sign-ins on the page of the login settings (ISS00441): empty, .env as
 * before; set, within its bounds; not used where a SaaS keeps it on the server; the login page
 * stops after the failures set, for the minutes set.
 */
class LoginThrottleSettingTest extends FeatureTestBase
{
    use DatabaseTransactions;

    public const USERNAME = 'login-throttle-setting-test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.throttle' => true, 'exment.max_attempts' => 10, 'exment.decay_minutes' => 60, 'exment.login_throttle_setting' => true]);
        $this->set(null, null);
        app(RateLimiter::class)->clear($this->throttleKey());
    }

    protected function tearDown(): void
    {
        $this->set(null, null);
        app(RateLimiter::class)->clear($this->throttleKey());
        parent::tearDown();
    }

    protected function set(?int $attempts, ?int $minutes): void
    {
        System::login_max_attempts($attempts);
        System::login_decay_minutes($minutes);
        System::clearCache();
    }

    protected function throttleKey(): string
    {
        return Str::lower(static::USERNAME) . '|127.0.0.1';
    }

    public function testTheValues(): void
    {
        $this->assertSame([10, 60], [LoginThrottle::maxAttempts(), LoginThrottle::decayMinutes()], '.env when empty');
        $this->set(4, 15);
        $this->assertSame([4, 15], [LoginThrottle::maxAttempts(), LoginThrottle::decayMinutes()]);
        // within the bounds
        $this->set(1, 2);
        $this->assertSame([LoginThrottle::MIN_ATTEMPTS, LoginThrottle::MIN_MINUTES], [LoginThrottle::maxAttempts(), LoginThrottle::decayMinutes()]);
        $this->set(999, 99999);
        $this->assertSame([LoginThrottle::MAX_ATTEMPTS, LoginThrottle::MAX_MINUTES], [LoginThrottle::maxAttempts(), LoginThrottle::decayMinutes()]);
        // a SaaS that keeps it on the server: .env only
        config(['exment.login_throttle_setting' => false]);
        $this->assertSame([10, 60], [LoginThrottle::maxAttempts(), LoginThrottle::decayMinutes()]);
    }

    public function testTheLoginPageStopsAsSet(): void
    {
        $this->set(3, 15);
        $this->withoutMiddleware(\Exceedone\Exment\Middleware\VerifyCsrfToken::class);
        for ($i = 0; $i < 3; $i++) {
            $this->post(admin_url('auth/login'), ['username' => static::USERNAME, 'password' => 'wrong-' . Str::random(8)])->assertStatus(302);
        }
        $limiter = app(RateLimiter::class);
        $this->assertSame(3, $limiter->attempts($this->throttleKey()));
        $this->assertTrue($limiter->tooManyAttempts($this->throttleKey(), 3), 'stopped after 3, not after the 10 of .env');
        $this->assertLessThanOrEqual(15 * 60, $limiter->availableIn($this->throttleKey()));
        $this->assertGreaterThan(14 * 60, $limiter->availableIn($this->throttleKey()));
    }

    public function testThePageOfTheLoginSettings(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->get(admin_url('login_setting'))->assertOk()
            ->assertSee('name="login_max_attempts"', false)
            ->assertSee('name="login_decay_minutes"', false);
        // a SaaS that keeps it on the server: not on the page
        config(['exment.login_throttle_setting' => false]);
        $this->get(admin_url('login_setting'))->assertOk()->assertDontSee('name="login_max_attempts"', false);
    }
}
