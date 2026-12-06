<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DataAccessLog;
use Exceedone\Exment\Model\LogAlert;
use Exceedone\Exment\Model\LoginLog;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\OperationLog;
use Exceedone\Exment\Model\PermissionChangeLog;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\LogManagement\LogAlerts;
use Exceedone\Exment\Services\LogManagement\LogChain;
use Exceedone\Exment\Services\LogManagement\RecentEvents;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The operation log, stage 4 (ISS00150): the important operations of the last days on the log
 * management page (while the alerts of the logs are used); the operation log not deleted from the
 * page while the chain of the logs is used.
 */
class LogRecentAndKeptTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->turn(LogAlerts::FEATURE, true);
        $this->be(LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail());
    }

    protected function tearDown(): void
    {
        $this->turn(LogAlerts::FEATURE, false);
        $this->turn(LogChain::FEATURE, false);
        parent::tearDown();
    }

    protected function turn(string $feature, bool $on): void
    {
        Features::save([$feature => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function data(string $kind, Carbon $at): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        (new DataAccessLog())->forceFill(['base_user_id' => 1, 'custom_table_id' => $table->id, 'record_id' => 7,
            'kind' => $kind, 'via' => DataAccessLog::VIA_PAGE, 'ip' => '192.0.2.1', 'created_at' => $at])->save();
    }

    public function testTheImportantOperationsOfTheLastDays(): void
    {
        $now = Carbon::now();
        // the logs are not rolled back after the other tests (another connection may keep them):
        // only the rows of this test
        $since = $now->copy()->subDays(RecentEvents::DAYS + 2);
        DataAccessLog::query()->where('created_at', '>=', $since)->delete();
        PermissionChangeLog::query()->where('created_at', '>=', $since)->delete();
        LoginLog::query()->where('created_at', '>=', $since)->delete();
        LogAlert::query()->where('created_at', '>=', $since)->delete();
        $this->data(DataAccessLog::KIND_DELETE, $now->copy()->subHours(1));
        $this->data(DataAccessLog::KIND_EXPORT, $now->copy()->subHours(2));
        // not important, or too old
        $this->data(DataAccessLog::KIND_READ, $now->copy()->subHours(3));
        $this->data(DataAccessLog::KIND_DELETE, $now->copy()->subDays(RecentEvents::DAYS + 1));
        (new PermissionChangeLog())->forceFill(['role_group_id' => 1, 'role_group_name' => 'Admins', 'change' => PermissionChangeLog::CHANGE_ADDED,
            'kind' => PermissionChangeLog::KIND_PERMISSION, 'role_type' => strval(RoleType::SYSTEM), 'permission' => 'system',
            'changed_user_id' => 1, 'source' => 'test', 'created_at' => $now->copy()->subHours(4)])->save();
        LoginLog::create(['result' => LoginLog::RESULT_FAILURE, 'login_name' => 'recent-test', 'ip' => '192.0.2.9', 'created_at' => $now->copy()->subHours(5)]);
        LoginLog::create(['result' => LoginLog::RESULT_SUCCESS, 'login_name' => 'recent-test', 'ip' => '192.0.2.9', 'created_at' => $now->copy()->subHours(5)]);
        LogAlert::query()->create(['kind' => LogAlert::NIGHT, 'detail' => [], 'from_at' => $now->copy()->subHours(6), 'until_at' => $now->copy()->subHours(5), 'created_at' => $now->copy()->subHours(6), 'notified' => true]);

        $kinds = array_map(fn ($e) => $e['kind'], RecentEvents::events($now));
        $this->assertSame(['data_delete', 'data_export', 'permission', 'login_failure', 'alert'], array_slice($kinds, 0, 5), 'the newest first');
        $this->assertNotContains('data_read', $kinds);
        $this->assertNotContains('login_success', $kinds);
        $this->assertSame(1, count(array_filter($kinds, fn ($k) => $k === 'data_delete')), 'not the one of 8 days ago');

        $this->get(admin_url('log_management'))->assertOk()
            ->assertSee('id="log-management-recent"', false)
            ->assertSee('data-recent-kind="data_delete"', false)
            ->assertSee('data-recent-kind="login_failure"', false);

        // the alerts not used: no box
        $this->turn(LogAlerts::FEATURE, false);
        $this->get(admin_url('log_management'))->assertOk()->assertDontSee('id="log-management-recent"', false);
    }

    public function testTheOperationLogIsNotDeletedWhileTheChainIsUsed(): void
    {
        $row = OperationLog::query()->create(['user_id' => 1, 'path' => 'admin/test-kept', 'method' => 'GET', 'ip' => '127.0.0.1', 'input' => '{}']);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);

        $this->turn(LogChain::FEATURE, true);
        $this->assertTrue(LogChain::enabled());
        $this->delete(admin_url('auth/logs/' . $row->id))->assertForbidden()->assertJson(['status' => false]);
        $this->assertNotNull(OperationLog::query()->find($row->id));

        // without the chain: as before
        $this->turn(LogChain::FEATURE, false);
        $this->delete(admin_url('auth/logs/' . $row->id))->assertOk()->assertJson(['status' => true]);
        $this->assertNull(OperationLog::query()->find($row->id));
    }
}
