<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Exment;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Cache;

/**
 * A new version told only some days after its release (ISS02936): the system setting
 * update_notice_days holds back the versions released less than that many days ago, by their
 * "time" in packagist (a fake here: Exment::packagistJsonUsing(), no network).
 */
class UpdateNoticeDaysTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->forgetVersionCache();
    }

    protected function tearDown(): void
    {
        Exment::packagistJsonUsing(null);
        $this->forgetVersionCache();
        System::clearCache();
        parent::tearDown();
    }

    private function forgetVersionCache(): void
    {
        Cache::forget(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION);
        Cache::forget(Define::SYSTEM_KEY_SESSION_SYSTEM_VERSION_EXECUTE);
    }

    /** @return array<string, mixed> v99.2.0 two days old, v99.1.0 thirty days old, v99.0.0 without its time */
    private function packages(): array
    {
        return [
            'dev-master' => ['version' => 'dev-master', 'version_normalized' => '9999999-dev', 'time' => now()->toIso8601String()],
            'v99.3.0-RC1' => ['version' => 'v99.3.0-RC1', 'version_normalized' => '99.3.0.0-RC1', 'time' => now()->toIso8601String()],
            'v99.2.0' => ['version' => 'v99.2.0', 'version_normalized' => '99.2.0.0', 'time' => now()->subDays(2)->toIso8601String()],
            'v99.1.0' => ['version' => 'v99.1.0', 'version_normalized' => '99.1.0.0', 'time' => now()->subDays(30)->toIso8601String()],
            'v99.0.0' => ['version' => 'v99.0.0', 'version_normalized' => '99.0.0.0'],
        ];
    }

    public function testTheDaysHoldBackANewVersion(): void
    {
        $exment = new Exment();
        $this->assertSame('v99.2.0', $exment->pickLatestStableVersion($this->packages()));
        $this->assertSame('v99.2.0', $exment->pickLatestStableVersion($this->packages(), 0));
        $this->assertSame('v99.2.0', $exment->pickLatestStableVersion($this->packages(), 1));
        $this->assertSame('v99.1.0', $exment->pickLatestStableVersion($this->packages(), 7));
        // a version without its time is not held back
        $this->assertSame('v99.0.0', $exment->pickLatestStableVersion($this->packages(), 60));

        $this->assertTrue(Exment::releasedWithinDays(['time' => now()->subHours(3)->toIso8601String()], 1));
        $this->assertFalse(Exment::releasedWithinDays(['time' => now()->subDays(8)->toIso8601String()], 7));
        $this->assertFalse(Exment::releasedWithinDays(['time' => 'not a time'], 7));
        $this->assertFalse(Exment::releasedWithinDays([], 7));
    }

    public function testTheSettingIsReadAndKeptInItsBounds(): void
    {
        $exment = new Exment();
        $this->assertSame(0, $exment->updateNoticeDays(), 'at once by default (as before)');
        System::update_notice_days(7);
        $this->assertSame(7, $exment->updateNoticeDays());
        System::update_notice_days(500);
        $this->assertSame(Exment::UPDATE_NOTICE_DAYS_MAX, $exment->updateNoticeDays());
        System::update_notice_days(-3);
        $this->assertSame(0, $exment->updateNoticeDays());
    }

    public function testTheLatestVersionFollowsTheSettingAndItsChange(): void
    {
        if (!\File::exists(base_path('composer.lock'))) {
            $this->markTestSkipped('the site has no composer.lock');
        }
        System::outside_api(true);
        $asked = 0;
        Exment::packagistJsonUsing(function () use (&$asked) {
            $asked++;
            return ['package' => ['versions' => $this->packages()]];
        });

        System::update_notice_days(7);
        $first = (new Exment())->getExmentVersion()[0];
        // the cache is used while the setting stays
        $again = (new Exment())->getExmentVersion()[0];
        $this->assertSame(['v99.1.0', 'v99.1.0'], [$first, $again]);
        $this->assertSame(1, $asked);

        // the setting changed: packagist is asked again, at once
        System::update_notice_days(0);
        $this->assertSame('v99.2.0', (new Exment())->getExmentVersion()[0]);
        $this->assertSame(2, $asked);
    }

    public function testTheSystemPageSaysTheDays(): void
    {
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::outside_api(true);
        Exment::packagistJsonUsing(fn () => ['package' => ['versions' => $this->packages()]]);
        System::update_notice_days(5);
        $html = strval($this->get(admin_url('system'))->assertStatus(200)->getContent());
        $this->assertStringContainsString(exmtrans('system.update_notice_days_now', ['days' => 5]), $html);
        $this->assertStringContainsString('name="update_notice_days"', $html);
    }
}
