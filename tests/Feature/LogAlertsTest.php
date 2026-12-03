<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\DataAccessLog;
use Exceedone\Exment\Model\LogAlert;
use Exceedone\Exment\Model\LoginLog;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\PermissionChangeLog;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\LogManagement\LogAlerts;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;

/**
 * The alerts of the logs (ISS00150, stage 1): the hour before is read; many exports, a sign-in at
 * night, a change of the permissions of the system, failed sign-ins of one person and from one
 * address, a lock; the administrators get the bell; the same alert is quiet for the hours
 * chosen; a condition 0 is off; nothing while the feature is off.
 */
class LogAlertsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** 10:00 on a Wednesday: the hour before is 09:00-10:00, not at night */
    protected Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        Features::save([LogAlerts::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::log_alerts([]);
        System::log_alerts_until(null);
        System::clearCache();
        Features::reset();
        Notification::fake();
        $this->now = Carbon::parse('2031-01-08 10:00:00');
        LogAlert::query()->delete();
    }

    protected function tearDown(): void
    {
        Features::save([LogAlerts::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::log_alerts([]);
        System::log_alerts_until(null);
        parent::tearDown();
    }

    protected function user1(): LoginUser
    {
        return LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
    }

    protected function access(string $kind, int $times, string $at): void
    {
        $table = \Exceedone\Exment\Model\CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        for ($i = 0; $i < $times; $i++) {
            (new DataAccessLog())->forceFill(['base_user_id' => $this->user1()->base_user_id, 'custom_table_id' => $table->id,
                'kind' => $kind, 'via' => DataAccessLog::VIA_PAGE, 'ip' => '192.0.2.1', 'created_at' => $at])->save();
        }
    }

    protected function login(string $result, int $times, string $at, ?LoginUser $user = null, string $ip = '192.0.2.9'): void
    {
        for ($i = 0; $i < $times; $i++) {
            (new LoginLog())->forceFill(['login_user_id' => optional($user)->id, 'base_user_id' => optional($user)->base_user_id, 'login_name' => 'x',
                'provider' => 'pure', 'result' => $result, 'ip' => $ip, 'created_at' => $at])->save();
        }
    }

    public function testManyExportsFailuresAndALockAreTold(): void
    {
        $this->access(DataAccessLog::KIND_EXPORT, 10, '2031-01-08 09:30:00');
        // outside the hour: not counted
        $this->access(DataAccessLog::KIND_EXPORT, 30, '2031-01-08 08:30:00');
        $this->login(LoginLog::RESULT_FAILURE, 5, '2031-01-08 09:10:00', $this->user1());
        $this->login(LoginLog::RESULT_FAILURE, 20, '2031-01-08 09:20:00', null, '198.51.100.7');
        $this->login(LoginLog::RESULT_LOCKOUT, 1, '2031-01-08 09:21:00', $this->user1());

        $made = LogAlerts::run($this->now);
        $kinds = array_map(fn ($a) => $a->kind, $made);
        sort($kinds);
        $this->assertSame([LogAlert::EXPORT, LogAlert::IP_FAILURE, LogAlert::LOCKOUT, LogAlert::LOGIN_FAILURE], $kinds);
        $export = collect($made)->firstWhere('kind', LogAlert::EXPORT);
        $this->assertSame(10, $export->count);
        $this->assertSame('198.51.100.7', collect($made)->firstWhere('kind', LogAlert::IP_FAILURE)->ip);

        // the administrators get the bell
        $admins = array_map('intval', (array)(System::system_admin_users() ?? []));
        $this->assertNotEmpty($admins);
        $bells = NotifyNavbar::withoutGlobalScopes()->whereIn('target_user_id', $admins)->get()
            ->filter(fn ($bell) => strval($bell->notify_subject) === strval(exmtrans('log_alerts.bell_subject')));
        $this->assertGreaterThan(0, $bells->count());

        // the next hour: the same alerts are quiet, but kept for the page; a lock is told again
        $this->access(DataAccessLog::KIND_EXPORT, 10, '2031-01-08 10:30:00');
        $this->login(LoginLog::RESULT_LOCKOUT, 1, '2031-01-08 10:31:00', $this->user1());
        $kinds = array_map(fn ($a) => $a->kind, LogAlerts::run($this->now->copy()->addHour()));
        $this->assertSame([LogAlert::LOCKOUT], $kinds);
        $quiet = LogAlert::query()->where('kind', LogAlert::EXPORT)->where('notified', false)->get();
        $this->assertCount(1, $quiet);
        // many more (5 times the one told) within the quiet hours: told
        $this->access(DataAccessLog::KIND_EXPORT, 50, '2031-01-08 11:30:00');
        $made = array_filter(LogAlerts::run($this->now->copy()->addHours(2)), fn ($a) => $a->kind === LogAlert::EXPORT);
        $this->assertCount(1, $made);
        $this->assertSame(50, array_values($made)[0]->count);

        // the job stopped for some hours: the hours missed are read
        $this->access(DataAccessLog::KIND_EXPORT, 300, '2031-01-08 14:30:00');
        $made = array_filter(LogAlerts::run(Carbon::parse('2031-01-08 17:00:00')), fn ($a) => $a->kind === LogAlert::EXPORT);
        $this->assertCount(1, $made);
        $this->assertSame('2031-01-08 14:00', array_values($made)[0]->from_at->format('Y-m-d H:i'));

        // a condition 0 is off
        LogAlerts::save(['export_times' => 0]);
        System::clearCache();
        $this->access(DataAccessLog::KIND_EXPORT, 50, '2031-01-08 20:30:00');
        $this->assertSame([], array_filter(LogAlerts::run(Carbon::parse('2031-01-08 21:00:00')), fn ($a) => $a->kind === LogAlert::EXPORT));
    }

    public function testManyAddressesAreToldInOneLineAtMost(): void
    {
        for ($i = 1; $i <= 15; $i++) {
            $this->login(LoginLog::RESULT_FAILURE, 20, '2031-01-08 09:20:00', null, '198.51.100.' . $i);
        }
        $this->assertCount(15, LogAlerts::run($this->now));
        $admin = intval(((array)System::system_admin_users())[0]);
        $bells = NotifyNavbar::withoutGlobalScopes()->where('target_user_id', $admin)->get()
            ->filter(fn ($bell) => strval($bell->notify_subject) === strval(exmtrans('log_alerts.bell_subject')));
        $this->assertCount(LogAlerts::TELL_MAX + 1, $bells);
        $this->assertTrue($bells->contains(fn ($bell) => strval($bell->notify_body) === strval(exmtrans('log_alerts.more', ['count' => 5]))));
    }

    public function testNightAndPermissions(): void
    {
        // 23:00-24:00 is night (22-6 by default)
        $this->login(LoginLog::RESULT_SUCCESS, 1, '2031-01-08 23:15:00', $this->user1());
        (new PermissionChangeLog())->forceFill(['role_group_id' => 1, 'role_group_name' => 'Admins', 'change' => PermissionChangeLog::CHANGE_ADDED,
            'kind' => PermissionChangeLog::KIND_PERMISSION, 'role_type' => strval(RoleType::SYSTEM), 'permission' => 'system',
            'changed_user_id' => $this->user1()->base_user_id, 'source' => 'test', 'created_at' => '2031-01-08 23:40:00'])->save();
        $kinds = array_map(fn ($a) => $a->kind, LogAlerts::run(Carbon::parse('2031-01-09 00:00:00')));
        sort($kinds);
        $this->assertSame([LogAlert::NIGHT, LogAlert::PERMISSION], $kinds);
        // the same sign-in in the day: not at night
        $this->assertFalse(LogAlerts::isNight(Carbon::parse('2031-01-08 14:00:00'), LogAlerts::settings()));
        $this->assertTrue(LogAlerts::isNight(Carbon::parse('2031-01-09 05:00:00'), LogAlerts::settings()));
        LogAlerts::save(['weekend' => true]);
        System::clearCache();
        $this->assertTrue(LogAlerts::isNight(Carbon::parse('2031-01-11 14:00:00'), LogAlerts::settings()));
    }

    public function testTheAlertsAreKeptAYearAtFirst(): void
    {
        $this->assertSame(LogAlerts::DEFAULT_DAYS, \Exceedone\Exment\Services\LogManagement\LogCatalog::types()['log_alerts']['retention_days']);
        $make = function (Carbon $at) {
            return LogAlert::query()->create(['kind' => 'night_login', 'detail' => [], 'from_at' => $at, 'until_at' => $at, 'created_at' => $at, 'notified' => true]);
        };
        $old = $make(Carbon::now()->subDays(LogAlerts::DEFAULT_DAYS + 2));
        $new = $make(Carbon::now()->subDays(10));
        $deleted = \Exceedone\Exment\Services\LogManagement\LogCatalog::prune();
        $this->assertGreaterThanOrEqual(1, $deleted['log_alerts'] ?? 0);
        $this->assertNull(LogAlert::query()->find($old->id));
        $this->assertNotNull(LogAlert::query()->find($new->id));
        // kept as long as set
        System::log_retention_log_alerts(5);
        System::clearCache();
        \Exceedone\Exment\Services\LogManagement\LogCatalog::prune();
        $this->assertNull(LogAlert::query()->find($new->id));
        System::log_retention_log_alerts(null);
    }

    public function testThePageAndOff(): void
    {
        $this->login(LoginLog::RESULT_FAILURE, 5, '2031-01-08 09:10:00', $this->user1());
        LogAlerts::run($this->now);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('log_alerts'))->assertOk()->assertSee('data-kind="login_failure"', false);
        // a user who is not an administrator
        $this->be($this->user1());
        $this->assertNotSame(200, $this->get(admin_url('log_alerts'))->getStatusCode());

        Features::save([LogAlerts::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        $this->assertSame([], LogAlerts::run($this->now->copy()->addDay()));
    }
}
