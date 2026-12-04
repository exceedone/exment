<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\AuthController;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\LoginThrottle;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * ISS00441: the limit of the wrong logins on the login settings page; .env decides instead when
 * it sets one of EXMENT_THROTTLE, EXMENT_MAX_ATTEMPTS, EXMENT_DECAY_MINUTES (as before).
 */
class LoginThrottleSettingTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        foreach (LoginThrottle::ENV_KEYS as $key) {
            $value = env($key); // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig (the test is skipped where .env sets it)
            if (!is_null($value) && $value !== '') {
                $this->markTestSkipped($key . ' is set in this environment');
            }
        }
        config(['exment.throttle' => true, 'exment.max_attempts' => 5, 'exment.decay_minutes' => 60]);
        // not set yet, as on a site before this version
        System::query()->whereIn('system_name', ['login_throttle', 'login_max_attempts', 'login_decay_minutes'])->delete();
        System::clearCache();
    }

    public function testThePageThenTheDefaults(): void
    {
        $this->assertFalse(LoginThrottle::envDecides());
        $this->assertTrue(LoginThrottle::enabled());
        $this->assertSame(5, LoginThrottle::maxAttempts());
        $this->assertSame(60, LoginThrottle::decayMinutes());

        System::login_throttle(false);
        System::login_max_attempts(3);
        System::login_decay_minutes(15);
        System::clearCache();
        $this->assertFalse(LoginThrottle::enabled());
        $this->assertSame(3, LoginThrottle::maxAttempts());
        $this->assertSame(15, LoginThrottle::decayMinutes());

        // the login page reads them
        $controller = new AuthController();
        $read = function (string $name) use ($controller) {
            $property = new \ReflectionProperty($controller, $name);
            $property->setAccessible(true);
            return $property->getValue($controller);
        };
        $this->assertSame(3, $read('maxAttempts'));
        $this->assertSame(15, $read('decayMinutes'));
        $this->assertFalse($read('throttle'));

        // a value out of the range (written some other way): the default
        System::login_max_attempts(0);
        System::login_decay_minutes(99999);
        System::clearCache();
        $this->assertSame(5, LoginThrottle::maxAttempts());
        $this->assertSame(60, LoginThrottle::decayMinutes());
    }

    public function testAConfigNotTheDefaultDecides(): void
    {
        System::login_max_attempts(3);
        System::clearCache();
        // a cached config of a site with .env: its values, not the page's
        config(['exment.max_attempts' => 10]);
        $this->assertTrue(LoginThrottle::envDecides());
        $this->assertSame(10, LoginThrottle::maxAttempts());
        $this->assertSame(60, LoginThrottle::decayMinutes());
    }

    public function testThePageShowsAndSavesThem(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->get(admin_url('login_setting'), static::AJAX)->assertOk()
            ->assertSee('name="login_max_attempts"', false)
            ->assertSee('name="login_decay_minutes"', false);

        $input = ['login_throttle' => '1', 'login_max_attempts' => '7', 'login_decay_minutes' => '30'];
        $this->post(admin_url('login_setting/postglobal'), $input, static::AJAX)->assertRedirect();
        System::clearCache();
        $this->assertSame(7, LoginThrottle::maxAttempts());
        $this->assertSame(30, LoginThrottle::decayMinutes());

        // out of the range: refused, the values stay
        $this->post(admin_url('login_setting/postglobal'), ['login_throttle' => '1', 'login_max_attempts' => '0', 'login_decay_minutes' => '30'], static::AJAX)
            ->assertSessionHasErrors('login_max_attempts');
        System::clearCache();
        $this->assertSame(7, LoginThrottle::maxAttempts());

        // .env decides: shown as text, not saved
        config(['exment.decay_minutes' => 5]);
        $this->get(admin_url('login_setting'), static::AJAX)->assertOk()
            ->assertDontSee('name="login_max_attempts"', false);
        $this->post(admin_url('login_setting/postglobal'), ['login_max_attempts' => '9'], static::AJAX);
        config(['exment.decay_minutes' => 60]);
        System::clearCache();
        $this->assertSame(7, LoginThrottle::maxAttempts()); // @phpstan-ignore method.alreadyNarrowedType (read again after the post)
    }
}
