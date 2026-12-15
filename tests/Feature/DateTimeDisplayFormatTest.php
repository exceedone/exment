<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Exceedone\Exment\Model\LoginLog;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AccountInactivity;
use Exceedone\Exment\Services\AccountSuspensions;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\LogManagement\LogAlerts;
use Exceedone\Exment\Services\PluginDistribution\AdminNotices;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;

/**
 * The date-time format of the system setting (Initialize: Carbon::setToStringFormat) changes the
 * text of every Carbon. A format as "Y年m月d日 H時i分s秒" cannot be read back, so nothing may take
 * a date of the database through its text (#3146): the nightly care of the accounts not used, and
 * the features of a plugin counted from the day the plugin was installed, the hourly log alerts.
 */
class DateTimeDisplayFormatTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const LOCAL_FORMAT = 'Y年m月d日 H時i分s秒';

    /**
     * @var mixed
     */
    protected $featuresBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->featuresBefore = System::features();
        AccountSuspensions::reset();
        Features::reset();
        Notification::fake();
        $this->be($this->admin());
    }

    protected function tearDown(): void
    {
        // the text of a Carbon is a setting of the process: as the site has it again
        Carbon::setToStringFormat(config('admin.datetime_format') ?: 'Y-m-d H:i:s');
        System::account_inactivity([]);
        System::account_inactivity_since(null);
        System::account_inactivity_ran(null);
        System::log_alerts_until(null);
        System::features($this->featuresBefore);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function admin(): LoginUser
    {
        return LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail();
    }

    protected function user1(): LoginUser
    {
        return LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER1)->firstOrFail();
    }

    /** As Initialize does for the setting "Y年m月d日" of the date format. */
    protected function useLocalFormat(): void
    {
        Carbon::setToStringFormat(static::LOCAL_FORMAT);
    }

    protected function turnInactivityOn(): void
    {
        Features::save([AccountInactivity::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        // the care ran long ago (the night below looks 400 days ahead)
        System::account_inactivity_since(Carbon::now()->subYears(5)->format('Y-m-d H:i:s'));
    }

    /**
     * @return array<string, int>
     */
    protected function night(Carbon $at): array
    {
        System::account_inactivity_ran($at->copy()->subDay()->format('Y-m-d H:i:s'));
        return AccountInactivity::run($at);
    }

    public function testTheTextOfADateOfTheDatabaseFollowsTheFormatAndIsNotReadBack(): void
    {
        $user = getModelName(\Exceedone\Exment\Enums\SystemTableName::USER)::query()->withoutGlobalScopes()->find($this->user1()->base_user_id);
        $this->assertNotNull($user);
        $this->assertInstanceOf(\DateTimeInterface::class, $user->created_at);
        $this->useLocalFormat();
        $this->assertStringContainsString('年', strval($user->created_at));
        // the date itself is read whatever the format
        $this->assertSame($user->created_at->getTimestamp(), Features::dateOf($user->created_at)->getTimestamp());
        $this->assertSame('2026-12-02 10:46:31', Features::dateOf('2026-12-02 10:46:31')->format('Y-m-d H:i:s'));
        // its text is not (what stopped the nightly care)
        $this->expectException(InvalidFormatException::class);
        Carbon::parse(strval($user->created_at));
    }

    public function testTheLastUseOfAPersonIsTheSameWithALocalFormat(): void
    {
        $userId = intval($this->user1()->base_user_id);
        $default = AccountInactivity::lastUsed($userId, true);
        $this->assertNotNull($default);

        $this->useLocalFormat();
        $local = AccountInactivity::lastUsed($userId, true);
        $this->assertNotNull($local);
        $this->assertSame($default->getTimestamp(), $local->getTimestamp());
    }

    public function testTheNightTellsFirstThenStopsWithALocalFormat(): void
    {
        $this->turnInactivityOn();
        System::account_inactivity(['warn_days' => 30, 'stop_days' => 10, 'exclude_admins' => true, 'exclude_api' => true]);
        System::clearCache();
        $this->useLocalFormat();

        $admin = $this->admin();
        $user1 = $this->user1();
        $user2 = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER2)->firstOrFail();
        $later = Carbon::now()->addDays(400);
        // user2 signs in a day before: used
        (new LoginLog())->forceFill(['login_user_id' => $user2->id, 'base_user_id' => $user2->base_user_id, 'login_name' => 'u2', 'provider' => 'pure',
            'result' => LoginLog::RESULT_SUCCESS, 'ip' => '192.0.2.1', 'created_at' => $later->copy()->subDay()])->save();

        // the same as with the default format (AccountInactivityTest)
        $first = $this->night($later);
        $this->assertGreaterThanOrEqual(1, $first['warned']);
        $this->assertSame(0, $first['suspended']);
        $this->assertNotNull($user1->refresh()->inactivity_warned_at);
        $this->assertNull($user2->refresh()->inactivity_warned_at);
        $this->assertNull($admin->refresh()->inactivity_warned_at);

        $this->assertSame(0, $this->night($later->copy()->addDays(5))['suspended']);
        $this->assertFalse(AccountSuspensions::isSuspended($user1->refresh()));
        $this->night($later->copy()->addDays(11));
        $this->assertTrue(AccountSuspensions::isSuspended($user1->refresh()));
        $this->assertFalse(AccountSuspensions::isSuspended($admin->refresh()));
    }

    public function testTheCommandOfTheNightEndsWellWithALocalFormat(): void
    {
        $this->turnInactivityOn();
        System::account_inactivity(['warn_days' => 30, 'stop_days' => 10]);
        System::clearCache();
        $this->useLocalFormat();

        $this->assertSame(0, \Artisan::call('exment:account-inactivity'));
        $this->assertStringContainsString('warned:', \Artisan::output());
    }

    public function testTheLogAlertsGoOnFromTheHourKeptWithALocalFormat(): void
    {
        Features::save([LogAlerts::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        // the hour the alerts were made up to: System gives it back as a Carbon
        System::log_alerts_until('2031-01-08 09:00:00');
        $this->assertInstanceOf(\DateTimeInterface::class, System::log_alerts_until());
        $this->useLocalFormat();

        LogAlerts::run(Carbon::parse('2031-01-08 10:00:00'));
        $until = System::log_alerts_until();
        $this->assertInstanceOf(\DateTimeInterface::class, $until);
        $this->assertSame('2031-01-08 10:00:00', $until->format('Y-m-d H:i:s'));
    }

    public function testTheFeaturesOfAPluginCountFromItsInstallDayWithALocalFormat(): void
    {
        $plugin = Plugin::query()->orderBy('id')->first();
        $this->assertNotNull($plugin, 'the test data has a plugin');
        $uri = strval($plugin->getOption('uri') ?: $plugin->plugin_name);
        $old = $uri . '.format_old';
        $new = $uri . '.format_new';
        $register = function () use ($old, $new) {
            System::clearRequestSession();
            Features::reset();
            Features::register($old, ['label' => 'Old', 'existing' => true]);
            Features::register($new, ['label' => 'New']);
        };
        // the site has the page of the features since yesterday
        $settings = Features::settings();
        unset($settings[$old], $settings[$new], $settings[Features::KNOWN]);
        $settings[Features::SINCE] = Carbon::now()->subDay()->toIso8601String();
        System::features($settings);
        $this->useLocalFormat();

        // a plugin installed before: what it had stays on, its new feature is told
        Plugin::query()->whereKey($plugin->id)->update(['created_at' => Carbon::now()->subDays(10)]);
        $register();
        $this->assertTrue(Features::enabled($old));
        $this->assertFalse(Features::enabled($new));
        $keys = AdminNotices::newFeatureKeys();
        $this->assertContains($new, $keys);
        $this->assertNotContains($old, $keys);

        // a plugin installed after: off, and nothing to tell (it starts off as every new plugin)
        Plugin::query()->whereKey($plugin->id)->update(['created_at' => Carbon::now()->addDay()]);
        $register();
        $this->assertFalse(Features::enabled($old));
        $this->assertFalse(Features::enabled($new));
        $keys = AdminNotices::newFeatureKeys();
        $this->assertNotContains($new, $keys);
        $this->assertNotContains($old, $keys);
    }
}
