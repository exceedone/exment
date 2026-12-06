<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\ApiRateRaise;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\ApiRateRaises;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

/**
 * The API rate limit of the whole site (ISS00441): all its users and keys together; the system
 * setting, never over the ceiling a SaaS sets (the ceiling itself when the setting is empty); no
 * limit of the whole site without either (as before); a raise does not go over it; the requests
 * refused are counted for the day.
 */
class ApiSiteRateLimitTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    public const ROUTE = 'exment-api-site-rate-limit-test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config([
            'exment.features_locked' => '',
            'exment.api_max_rate_limit' => 10,
            'exment.api_max_rate_limit_ceiling' => null,
            'exment.api_site_rate_limit_ceiling' => null,
            'exment.api_max_rate_limit_setting' => true,
        ]);
        System::api_site_rate_limit(null);
        System::clearCache();
        ApiRateRaise::query()->delete();
        ApiRateRaises::forget();
        $this->clearCounts();
        Route::middleware('api')->get(static::ROUTE, function () {
            return 'ok';
        });
    }

    protected function tearDown(): void
    {
        $this->clearCounts();
        System::api_site_rate_limit(null);
        System::clearCache();
        ApiRateRaises::forget();
        Features::reset();
        parent::tearDown();
    }

    protected function clearCounts(): void
    {
        $hash = UserApiKeys::siteHash();
        RateLimiter::clear(md5('api' . 'site:' . $hash));
        foreach ([TestDefine::TESTDATA_USER_LOGINID_USER1, TestDefine::TESTDATA_USER_LOGINID_USER2] as $loginId) {
            $id = LoginUser::findOrFail($loginId)->base_user_id;
            RateLimiter::clear(md5('api' . $hash . ':' . $id));
        }
        foreach (['user', 'site'] as $kind) {
            Cache::forget('exment_api_refused_' . $hash . '_' . $kind . '_' . date('Ymd'));
        }
    }

    protected function login(string $loginId): void
    {
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail($loginId));
    }

    /** Calls the API route until it is refused: how many passed (at most $max). */
    protected function passed(int $max): int
    {
        for ($i = 0; $i < $max; $i++) {
            $status = $this->get(static::ROUTE)->getStatusCode();
            if ($status === 429) {
                return $i;
            }
            $this->assertSame(200, $status);
        }
        return $max;
    }

    public function testTheLimitOfTheWholeSite(): void
    {
        $this->assertNull(ApiRateRaises::siteLimit(), 'none at first: as before');
        System::api_site_rate_limit(5);
        System::clearCache();
        $this->assertSame(5, ApiRateRaises::siteLimit());
        // a SaaS: never over its ceiling, and the ceiling when the setting is empty
        config(['exment.api_site_rate_limit_ceiling' => 3]);
        $this->assertSame(3, ApiRateRaises::siteLimit());
        System::api_site_rate_limit(null);
        System::clearCache();
        $this->assertSame(3, ApiRateRaises::siteLimit());
        // a SaaS that does not let the page change the limits: only its ceiling
        config(['exment.api_max_rate_limit_setting' => false]);
        System::api_site_rate_limit(2);
        System::clearCache();
        $this->assertSame(3, ApiRateRaises::siteLimit());
    }

    public function testAllTheUsersTogether(): void
    {
        System::api_site_rate_limit(3);
        System::clearCache();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertSame(2, $this->passed(2));
        // another user: only what is left of the site's minute (each may make 10)
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertSame(1, $this->passed(5));
        $this->assertSame(1, ApiRateRaises::refusedToday('site'));
        $this->assertSame(0, ApiRateRaises::refusedToday('user'));
    }

    public function testARaiseDoesNotGoOverTheSite(): void
    {
        $settings = Features::settings();
        $settings[ApiRateRaises::FEATURE] = ['enabled' => true, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        Features::reset();
        ApiRateRaises::forget();
        ApiRateRaises::add(['target_type' => ApiRateRaise::TARGET_USER, 'target_id' => LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id,
            'per_minute' => 100, 'hours' => 1, 'reason' => 'test'], null);
        System::api_site_rate_limit(4);
        System::clearCache();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertSame(4, $this->passed(20));
    }

    public function testTheLimitOfEachUserStillCounts(): void
    {
        config(['exment.api_max_rate_limit' => 2]);
        System::api_site_rate_limit(50);
        System::clearCache();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertSame(2, $this->passed(5));
        $this->assertSame(1, ApiRateRaises::refusedToday('user'));
    }

    public function testThePageOfTheSystemSettings(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        config(['exment.api_site_rate_limit_ceiling' => 300]);
        $this->get(admin_url('system'))->assertOk()
            ->assertSee('name="api_site_rate_limit"', false)
            ->assertSee(strval(exmtrans('system.help.api_site_rate_limit_ceiling', ['ceiling' => 300])), false);
    }
}
