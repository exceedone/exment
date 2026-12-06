<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\ApiRateRaises;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

/**
 * The calls of the API of the site, by the hour and by the day, on the page of the raises
 * (ISS00441): counted only while the feature is used; nothing of a call is kept.
 */
class ApiUsageChartTest extends FeatureTestBase
{
    use DatabaseTransactions;

    public const ROUTE = 'exment-api-usage-chart-test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '', 'exment.api_max_rate_limit' => 100]);
        $this->useFeature(true);
        Cache::flush();
        Route::middleware('api')->get(static::ROUTE, fn () => 'ok');
    }

    protected function tearDown(): void
    {
        Cache::flush();
        Carbon::setTestNow();
        $this->useFeature(false);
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

    public function testTheCallsAreCountedByTheHour(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-02-10 09:30'));
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        for ($i = 0; $i < 3; $i++) {
            $this->get(static::ROUTE)->assertOk();
        }
        ApiRateRaises::countCall(Carbon::parse('2027-02-09 23:10'));
        $hours = ApiRateRaises::callsByHour(24);
        $this->assertCount(24, $hours);
        $this->assertSame(3, $hours['2027-02-10 09:00']);
        $this->assertSame(1, $hours['2027-02-09 23:00']);
        $this->assertSame('2027-02-09 10:00', array_key_first($hours), 'the oldest first');
        $days = ApiRateRaises::callsByDay(14);
        $this->assertSame([1, 3], [$days['2027-02-09'], $days['2027-02-10']]);

        // not counted while the feature is off
        $this->useFeature(false);
        $this->get(static::ROUTE)->assertOk();
        $this->assertSame(3, ApiRateRaises::callsByHour(1)['2027-02-10 09:00']);
        RateLimiter::clear(md5('api' . \Exceedone\Exment\Services\UserApiKeys::siteHash() . ':' . LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id));
    }

    public function testThePage(): void
    {
        ApiRateRaises::countCall();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->get(admin_url('api_rate_raises'))->assertOk()
            ->assertSee('id="api-rate-usage"', false)
            ->assertSee('data-api-rate-usage="hours"', false)
            ->assertSee('data-api-rate-usage="days"', false)
            ->assertSee('data-api-rate-refused', false);
    }
}
