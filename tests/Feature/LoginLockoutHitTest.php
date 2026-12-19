<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Auth\LoginLockout;
use Illuminate\Cache\RateLimiter;

/**
 * The stop after too many failures lasts the minutes of the setting from the failure that reaches
 * the limit (what the message tells then), not from the first failure of the series.
 */
class LoginLockoutHitTest extends FeatureTestBase
{
    protected string $key = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = 'login_lockout_hit_test|' . uniqid();
    }

    protected function tearDown(): void
    {
        app(RateLimiter::class)->clear($this->key);
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function testTheLockCountsFromTheFailureThatReachesTheLimit(): void
    {
        $limiter = app(RateLimiter::class);
        Carbon::setTestNow(Carbon::create(2026, 11, 27, 10, 0, 0));
        $this->assertSame(1, LoginLockout::hit($limiter, $this->key, 3, 7 * 60));
        Carbon::setTestNow(Carbon::create(2026, 11, 27, 10, 5, 0));
        $this->assertSame(2, LoginLockout::hit($limiter, $this->key, 3, 7 * 60));
        $this->assertFalse($limiter->tooManyAttempts($this->key, 3));
        $this->assertSame(3, LoginLockout::hit($limiter, $this->key, 3, 7 * 60));
        $this->assertTrue($limiter->tooManyAttempts($this->key, 3));
        $this->assertSame(7 * 60, $limiter->availableIn($this->key));

        // still locked one second before the minutes from the last failure (it ended at 10:07 before)
        Carbon::setTestNow(Carbon::create(2026, 11, 27, 10, 11, 59));
        $this->assertTrue($limiter->tooManyAttempts($this->key, 3));
        Carbon::setTestNow(Carbon::create(2026, 11, 27, 10, 12, 1));
        $this->assertFalse($limiter->tooManyAttempts($this->key, 3));
    }
}
