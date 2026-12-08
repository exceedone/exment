<?php

namespace Exceedone\Exment\Tests\Unit;

use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;

/**
 * The login throttle (Auth\ThrottlesLogins): an attempt is counted for decayMinutes minutes (1
 * here), so the lock lasts as many minutes, not seconds.
 */
class LoginThrottleDecayTest extends UnitTestBase
{
    public function testTheLockLastsItsMinutes(): void
    {
        // counted for one minute
        config(['exment.decay_minutes' => 1]);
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
 * A class with the throttle (the e-mail second factor), opened for the test.
 */
class LoginThrottleDecayTestThrottle extends \Exceedone\Exment\Services\Auth2factor\Providers\Email
{
    public function count(Request $request): void
    {
        $this->incrementLoginAttempts($request);
    }

    public function key(Request $request): string
    {
        return $this->throttleKey($request);
    }
}
