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
 * The fixed limits of some users or API clients, and the limit of the writes (ISS00441): a fixed
 * limit replaces the limit of the site for its user (lower or higher, never over the ceiling of a
 * SaaS), a raise still goes above it; the writes of a user are limited besides all its calls; the
 * page sets and takes them away, for the system administrators, while the feature is on.
 */
class ApiRateFixedWriteTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    public const ROUTE = 'exment-api-rate-fixed-test';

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
        System::api_rate_fixed([]);
        System::api_write_rate_limit(null);
        System::api_site_rate_limit(null);
        System::clearCache();
        ApiRateRaise::query()->delete();
        $this->useFeature(true);
        $this->clearCounts();
        Route::middleware('api')->get(static::ROUTE, fn () => 'ok');
        Route::middleware('api')->post(static::ROUTE, fn () => 'ok');
    }

    protected function tearDown(): void
    {
        $this->clearCounts();
        System::api_rate_fixed([]);
        System::api_write_rate_limit(null);
        System::clearCache();
        ApiRateRaises::forget();
        Features::reset();
        parent::tearDown();
    }

    protected function useFeature(bool $enabled): void
    {
        $settings = Features::settings();
        $settings[ApiRateRaises::FEATURE] = ['enabled' => $enabled, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        Features::reset();
        ApiRateRaises::forget();
    }

    protected function clearCounts(): void
    {
        $hash = UserApiKeys::siteHash();
        foreach ([TestDefine::TESTDATA_USER_LOGINID_USER1, TestDefine::TESTDATA_USER_LOGINID_USER2] as $loginId) {
            $id = LoginUser::findOrFail($loginId)->base_user_id;
            RateLimiter::clear(md5('api' . $hash . ':' . $id));
            RateLimiter::clear(md5('api' . 'write:' . $hash . ':' . $id));
        }
        foreach (['user', 'site', 'write'] as $kind) {
            Cache::forget('exment_api_refused_' . $hash . '_' . $kind . '_' . date('Ymd'));
        }
    }

    protected function login(string $loginId): void
    {
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail($loginId));
    }

    protected function userId(string $loginId): string
    {
        return strval(LoginUser::findOrFail($loginId)->base_user_id);
    }

    /** Calls the API route until it is refused: how many passed (at most $max). */
    protected function passed(int $max, string $method = 'get'): int
    {
        for ($i = 0; $i < $max; $i++) {
            $status = $this->{$method}(static::ROUTE)->getStatusCode();
            if ($status === 429) {
                return $i;
            }
            $this->assertSame(200, $status);
        }
        return $max;
    }

    public function testAFixedLimitOfAUser(): void
    {
        $this->assertNull(ApiRateRaises::setFixed(['target_type' => 'user', 'target_id' => $this->userId(TestDefine::TESTDATA_USER_LOGINID_USER1), 'per_minute' => 2], null));
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertSame(2, $this->passed(5), 'lower than the site for this user');
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertSame(5, $this->passed(5), 'the others keep the limit of the site');

        // a raise still goes above it
        $this->clearCounts();
        ApiRateRaises::add(['target_type' => ApiRateRaise::TARGET_USER, 'target_id' => $this->userId(TestDefine::TESTDATA_USER_LOGINID_USER1), 'per_minute' => 6, 'hours' => 1, 'reason' => 'test'], null);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertSame(6, $this->passed(10));

        // taken away: the limit of the site again
        ApiRateRaise::query()->delete();
        ApiRateRaises::removeFixed('user', $this->userId(TestDefine::TESTDATA_USER_LOGINID_USER1), null);
        $this->assertSame([], ApiRateRaises::fixedLimits()['user']);
    }

    public function testNeverOverTheCeiling(): void
    {
        config(['exment.api_max_rate_limit_ceiling' => 4]);
        $user = $this->userId(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertNotNull(ApiRateRaises::setFixed(['target_type' => 'user', 'target_id' => $user, 'per_minute' => 10], null));
        $this->assertNull(ApiRateRaises::setFixed(['target_type' => 'user', 'target_id' => $user, 'per_minute' => 3], null));
        // one set before the ceiling was lowered is read under it
        config(['exment.api_max_rate_limit_ceiling' => 2]);
        $this->assertSame(2, ApiRateRaises::fixedLimits()['user'][$user]);
        // not a user that is not there
        $this->assertNotNull(ApiRateRaises::setFixed(['target_type' => 'user', 'target_id' => '999999', 'per_minute' => 1], null));
    }

    public function testTheLimitOfTheWrites(): void
    {
        System::api_write_rate_limit(2);
        System::clearCache();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertSame(2, $this->passed(5, 'post'));
        $this->assertSame(1, ApiRateRaises::refusedToday('write'));
        // the reads are not counted by it (only the limit of all the calls: 10, of which 2 used)
        $this->assertSame(8, $this->passed(10));
    }

    public function testThePage(): void
    {
        $user = $this->userId(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->get(admin_url('api_rate_raises'))->assertOk()->assertSee('id="api-rate-fixed"', false)->assertSee('data-api-rate-fixed-none', false);
        $this->post(admin_url('api_rate_raises/fixed'), ['target_type' => 'user', 'user_id' => $user, 'per_minute' => 3])->assertRedirect();
        $this->assertSame(3, ApiRateRaises::fixedLimits()['user'][$user]);
        $this->get(admin_url('api_rate_raises'))->assertOk()->assertSee('data-api-rate-fixed="user:' . $user . '"', false);
        $this->post(admin_url('api_rate_raises/fixed/user/' . $user . '/delete'))->assertRedirect();
        $this->assertSame([], ApiRateRaises::fixedLimits()['user']);

        // the system administrators only
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        // (the page of a permission error stops the request: asked as a script)
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post(admin_url('api_rate_raises/fixed'), ['target_type' => 'user', 'user_id' => $user, 'per_minute' => 3])->assertForbidden();
        // off: not there
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->useFeature(false);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post(admin_url('api_rate_raises/fixed'), ['target_type' => 'user', 'user_id' => $user, 'per_minute' => 3])->assertNotFound();
        // and a fixed limit is not used while it is off
        System::api_rate_fixed(['user' => [$user => 1]]);
        System::clearCache();
        $this->assertSame(10, ApiRateRaises::perMinute(10, $user));
    }
}
