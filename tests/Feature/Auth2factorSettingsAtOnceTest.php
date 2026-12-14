<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\UserSetting;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Auth2factor\Auth2factorService;
use Exceedone\Exment\Services\Auth2factor\Auth2factorSettings;
use Exceedone\Exment\Services\Auth2factor\RememberedDevices;
use Exceedone\Exment\Services\LogManagement\LogWriter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * The settings of the 2-step verification take effect at once: the very next page of a user
 * who is logged in is checked with the settings as they are in the database, not with the
 * values read at the start of the request or kept in the cache (by this server or another).
 */
class Auth2factorSettingsAtOnceTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var LoginUser */
    private $user;

    /** @var array<string, mixed> */
    private $configBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Notification::fake();
        Mail::fake();
        $this->configBefore = [
            'cache.default' => config('cache.default'),
            'exment.use_cache' => config('exment.use_cache'),
        ];
        config([
            'exment.login_use_2factor' => true,
            'exment.login_2factor_required' => false,
            'exment.login_2factor_grace_days' => 0,
            'exment.login_2factor_valid_period' => 10,
            'exment.log_write_mode' => LogWriter::MODE_SYNC,
        ]);
        System::login_use_2factor(false);
        System::login_2factor_provider('email');
        System::login_2factor_valid_period(null);
        System::login_2factor_grace_days(null);
        System::login_2factor_remember_days(0);
        System::login_2factor_started_at(null);
        System::clearCache();
        System::clearRequestSession();
        RememberedDevices::resetTableCache();

        $user = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertInstanceOf(LoginUser::class, $user);
        $this->user = $user;
        $this->user->setSettingValue(implode('.', [UserSetting::USER_SETTING, Auth2factorSettings::SETTING_EMAIL_ENROLLED]), null);
        $this->user->setSettingValue(implode('.', [UserSetting::USER_SETTING, 'login_2factor_provider']), null);
        $this->be($user);
        \DB::table(SystemTableName::EMAIL_CODE_VERIFY)->where('login_user_id', $user->id)->delete();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        System::clearCache();
        System::clearRequestSession();
        config($this->configBefore);
        parent::tearDown();
    }

    /**
     * The administrator turns it on, in another request (another worker or server): the rows
     * are written, and what this process read or kept before is not touched.
     */
    private function turnedOnElsewhere(Carbon $startedAt): void
    {
        \DB::table('systems')->updateOrInsert(['system_name' => 'login_use_2factor'], ['system_value' => '1']);
        \DB::table('systems')->updateOrInsert(['system_name' => 'login_2factor_started_at'], ['system_value' => $startedAt->toDateTimeString()]);
    }

    public function testTheNextPageIsAskedWhenTheSettingsWereReadBefore(): void
    {
        // logged in, 2-step off: the page opens, and the settings are read
        $this->get(admin_url('auth/setting'))->assertOk();
        $this->assertFalse(System::login_use_2factor());

        // turned on; the values read before are still there (as for a request begun before the save)
        $this->turnedOnElsewhere(Carbon::now());
        $this->assertFalse(System::login_use_2factor());

        // the very next page asks
        $this->get(admin_url('auth/setting'))->assertRedirect(admin_url('auth-2factor'));
    }

    /**
     * A value of a setting as the cache of this server keeps it (System::cache()).
     */
    private function keepInTheCacheOfThisServer(string $name, mixed $value): void
    {
        $call = function (string $method, ...$args) {
            $ref = new \ReflectionMethod(System::class, $method);
            $ref->setAccessible(true);
            return $ref->invoke(null, ...$args);
        };
        $storeKey = $call('storeKey', $call('getConfigKey', $name));
        $call('store')->put($storeKey, System::toCacheValue($value), Define::CACHE_CLEAR_MINUTE);
    }

    public function testTheNextPageIsAskedWhenTheCacheHasTheValuesOfBefore(): void
    {
        config(['cache.default' => 'array', 'exment.use_cache' => true]);
        System::clearCache();
        System::clearRequestSession();

        // logged in, 2-step off: the values kept in the cache
        $this->get(admin_url('auth/setting'))->assertOk();

        // turned on; the cache of this server still has the values of before (a new request). They were kept
        // by a request outside a transaction: this test runs in one, where what is read is not kept in the
        // cache (System::writeStore), so the value of before is put there as that request kept it
        $this->turnedOnElsewhere(Carbon::now());
        $this->keepInTheCacheOfThisServer('login_use_2factor', false);
        System::clearRequestSession();
        $this->assertFalse(System::login_use_2factor());

        $this->get(admin_url('auth/setting'))->assertRedirect(admin_url('auth-2factor'));
    }

    public function testOnOffOnAsksAtOnceWhenTheStartOfBeforeIsRead(): void
    {
        // on (without a start, as before this version): the user passed yesterday
        System::login_use_2factor(true);
        System::clearCache();
        Carbon::setTestNow(Carbon::now()->subDay());
        Auth2factorService::markSession();
        Carbon::setTestNow();
        $this->get(admin_url('auth/setting'))->assertOk();
        $this->assertNull(System::login_2factor_started_at());

        // turned on again now: the start of before (none) is still read in this process
        $this->turnedOnElsewhere(Carbon::now());
        $this->assertNull(System::login_2factor_started_at());

        $this->get(admin_url('auth/setting'))->assertRedirect(admin_url('auth-2factor'));
    }

    public function testTheNextPageOfAUserIsAskedAfterTheAdministratorSaves(): void
    {
        // the user is logged in, 2-step off
        $this->get(admin_url('auth/setting'))->assertOk();

        // the administrator turns it on, with the code of the system
        $admin = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertInstanceOf(LoginUser::class, $admin);
        $this->be($admin);
        // the permissions of the user read in this process are not those of the administrator
        System::clearRequestSession();
        \DB::table(SystemTableName::EMAIL_CODE_VERIFY)->insert([
            'login_user_id' => $admin->id,
            'email' => $admin->email,
            'verify_code' => '654321',
            'verify_type' => '2factor_system',
            'valid_period_datetime' => Carbon::now()->addMinutes(10)->format('Y/m/d H:i'),
        ]);
        $this->post(admin_url('login_setting/2factor'), [
            'login_use_2factor' => '1',
            'login_2factor_provider' => 'email',
            'login_2factor_valid_period' => '',
            'login_2factor_grace_days' => '',
            'login_2factor_remember_days' => '0',
            'login_2factor_verify_code' => '654321',
        ])->assertSessionHasNoErrors()->assertRedirect(admin_url('login_setting'));
        $this->assertNotNull(\DB::table('systems')->where('system_name', 'login_2factor_started_at')->value('system_value'));

        // the user's session (the test shares one session: the mark of the administrator taken away)
        Auth2factorService::forgetSession();
        $this->be($this->user);
        System::clearRequestSession();

        // the very next page of the user asks
        $this->get(admin_url('auth/setting'))->assertRedirect(admin_url('auth-2factor'));
        $this->assertFalse(boolval(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR)));
    }

    public function testOffStaysOffWithOneQuery(): void
    {
        $current = Auth2factorSettings::current();
        $this->assertFalse($current['use']);
        $this->assertNull($current['started_at']);
        $this->assertFalse(Auth2factorSettings::enabled($current));
        $this->get(admin_url('auth/setting'))->assertOk();
    }
}
