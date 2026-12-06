<?php

namespace Exceedone\Exment\Tests\Unit;

use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;

/**
 * The login throttle (Auth\ThrottlesLogins): an attempt is counted for decayMinutes minutes (1 by
 * default), so the lock lasts as many minutes, not seconds.
 */
class LoginThrottleDecayTest extends UnitTestBase
{
    public function testTheLockLastsItsMinutes(): void
    {
        $throttle = new LoginThrottleDecayTestThrottle();
        $request = Request::create('/admin/auth/login', 'POST', ['username' => 'login-throttle-decay-test']);
        $limiter = app(RateLimiter::class);
        $limiter->clear($throttle->key($request));
        try {
            $throttle->count($request);
            $this->assertSame(1, $limiter->attempts($throttle->key($request)));
            $seconds = $limiter->availableIn($throttle->key($request));
            $this->assertGreaterThan(30, $seconds, 'counted for about a minute');
            $this->assertLessThanOrEqual(60, $seconds);
        } finally {
            $limiter->clear($throttle->key($request));
        }
    }
}

/**
 * A login form with the throttle, as it is by default (five attempts, one minute).
 */
class LoginThrottleDecayTestThrottle
{
    use \Exceedone\Exment\Auth\ThrottlesLogins;

    public function username(): string
    {
        return 'username';
    }

    public function count(Request $request): void
    {
        $this->incrementLoginAttempts($request);
    }

    public function key(Request $request): string
    {
        return $this->throttleKey($request);
    }
}
