<?php

namespace Exceedone\Exment\Tests\Unit;

use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;

/**
 * The login throttle (Auth\ThrottlesLogins): an attempt is counted for decayMinutes minutes, so
 * the lock lasts as many minutes, not seconds.
 */
class LoginThrottleDecayTest extends UnitTestBase
{
    public function testTheLockLastsItsMinutes(): void
    {
        $throttle = new class () {
            use \Exceedone\Exment\Auth\ThrottlesLogins;

            public $maxAttempts = 1;
            public $decayMinutes = 5;

            public function username()
            {
                return 'username';
            }

            public function count(Request $request): void
            {
                $this->incrementLoginAttempts($request);
            }

            public function locked(Request $request): bool
            {
                return (bool) $this->hasTooManyLoginAttempts($request);
            }

            public function key(Request $request): string
            {
                return $this->throttleKey($request);
            }
        };
        $request = Request::create('/admin/auth/login', 'POST', ['username' => 'login-throttle-decay-test']);
        $limiter = app(RateLimiter::class);
        $limiter->clear($throttle->key($request));
        try {
            $throttle->count($request);
            $this->assertTrue($throttle->locked($request));
            $seconds = $limiter->availableIn($throttle->key($request));
            $this->assertGreaterThan(4 * 60, $seconds, 'locked for about 5 minutes');
            $this->assertLessThanOrEqual(5 * 60, $seconds);
        } finally {
            $limiter->clear($throttle->key($request));
        }
    }
}
