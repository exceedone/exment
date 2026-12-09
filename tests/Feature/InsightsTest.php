<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\BrowserLog;
use Exceedone\Exment\Model\InsightDaily;
use Exceedone\Exment\Model\LoginLog;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\McpLog;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\ScheduledJobRun;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Insights\InsightReport;
use Exceedone\Exment\Services\Insights\Insights;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Auth\Database\OperationLog;

/**
 * The page "Insights" (ISS02964): the nightly count from the logs, the counters, the report of a
 * period (the people only for Audit), the page, the CSV, and who sees it. Rolled back after each test.
 */
class InsightsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** A day no other test writes logs on. */
    protected const DAY = '2021-06-15';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        InsightDaily::forgetTableExists();
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        Insights::$now = null;
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function useFeature(bool $on = true): void
    {
        System::features([Insights::FEATURE => ['enabled' => $on]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function loginAs(string $id): LoginUser
    {
        /** @var LoginUser $user */
        $user = LoginUser::findOrFail($id);
        $this->be($user);
        System::clearRequestSession();
        return $user;
    }

    /**
     * The logs of a day: two sign-ins and a failure, a view shown, AI calls, browser errors and a
     * slow page, a job that failed, a change of a role group and the page of a plugin.
     */
    protected function logsOf(Carbon $day): void
    {
        $admin = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $user1 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $at = $day->copy()->setTime(10, 0);
        foreach ([[$admin, LoginLog::RESULT_SUCCESS], [$user1, LoginLog::RESULT_SUCCESS], [null, LoginLog::RESULT_FAILURE]] as [$user, $result]) {
            (new LoginLog())->forceFill([
                'login_user_id' => optional($user)->id, 'base_user_id' => optional($user)->base_user_id, 'login_name' => isset($user) ? $user->login_name : 'nobody',
                'provider' => 'pure', 'result' => $result, 'ip' => '192.0.2.1', 'created_at' => $at,
            ])->save();
        }
        foreach (['ok', 'ok', 'error'] as $status) {
            (new McpLog())->forceFill(['base_user_id' => $admin->base_user_id, 'method' => 'tools/call', 'tool' => 'search_data', 'status' => $status, 'created_at' => $at])->save();
        }
        BrowserLog::query()->insert([
            ['base_user_id' => $admin->base_user_id, 'kind' => BrowserLog::KIND_ERROR, 'path' => '/admin/data/x', 'duration_ms' => null, 'count' => 3, 'created_at' => $at],
            ['base_user_id' => $admin->base_user_id, 'kind' => BrowserLog::KIND_PAGE, 'path' => '/admin/slow', 'duration_ms' => Insights::SLOW_PAGE_MS + 1, 'count' => 2, 'created_at' => $at],
            ['base_user_id' => $admin->base_user_id, 'kind' => BrowserLog::KIND_PAGE, 'path' => '/admin/fast', 'duration_ms' => 100, 'count' => 5, 'created_at' => $at],
        ]);
        ScheduledJobRun::query()->insert([
            ['job_key' => 'exment:schedule', 'command' => 'exment:schedule', 'started_at' => $at, 'finished_at' => $at, 'result' => ScheduledJobRun::RESULT_SUCCESS, 'triggered_by' => 'system'],
            ['job_key' => 'exment:sync', 'command' => 'exment:sync', 'started_at' => $at, 'finished_at' => $at, 'result' => ScheduledJobRun::RESULT_FAILED, 'triggered_by' => 'system'],
        ]);
        $prefix = trim(strval(config('admin.route.prefix')), '/');
        OperationLog::query()->insert([
            ['user_id' => $admin->id, 'path' => $prefix . '/role_group/1', 'method' => 'PUT', 'ip' => '192.0.2.1', 'input' => '{}', 'created_at' => $at, 'updated_at' => $at],
            ['user_id' => $admin->id, 'path' => $prefix . '/role_group/1', 'method' => 'GET', 'ip' => '192.0.2.1', 'input' => '{}', 'created_at' => $at, 'updated_at' => $at],
            ['user_id' => $admin->id, 'path' => $prefix . '/plugins/my_page/list', 'method' => 'GET', 'ip' => '192.0.2.1', 'input' => '{}', 'created_at' => $at, 'updated_at' => $at],
        ]);
    }

    /** @return array<string, int> */
    protected function kept(string $metric, string $date = self::DAY): array
    {
        return InsightDaily::query()->where('date', $date)->where('metric', $metric)->pluck('value', 'key')->map(function ($v) { return intval($v); })->all();
    }

    public function testOffByDefault(): void
    {
        // a site that never set it
        System::features([]);
        System::clearCache();
        Features::reset();
        $this->assertFalse(Features::enabled(Insights::FEATURE));
        $this->assertFalse(Insights::enabled());
        // not counted when the feature is off
        Insights::hit('webhook_failed', 'hooks.example.com');
        $this->assertSame(0, InsightDaily::query()->where('metric', 'webhook_failed')->count());
    }

    public function testTheNightlyCount(): void
    {
        $this->useFeature();
        $day = Carbon::parse(static::DAY);
        $this->logsOf($day);
        Insights::$now = $day->copy()->addDay()->setTime(4, 50);

        $days = Insights::collectUntilYesterday($day, $day);
        $this->assertSame([static::DAY], $days);

        $this->assertEquals(['success' => 2, 'failure' => 1], array_intersect_key($this->kept('login'), ['success' => 0, 'failure' => 0]));
        $this->assertGreaterThanOrEqual(2, $this->kept('active_day')[''] ?? 0, 'the two who signed in');
        $this->assertEquals(['ok' => 2, 'error' => 1], $this->kept('mcp'));
        $this->assertEquals(['search_data' => 3], $this->kept('mcp_tool'));
        $this->assertSame(3, $this->kept('browser')[BrowserLog::KIND_ERROR] ?? 0);
        $this->assertEquals(['/admin/slow' => 2], $this->kept('slow_page'), 'only the page above the time');
        $this->assertEquals(['success' => 1, 'failed' => 1], array_intersect_key($this->kept('job'), ['success' => 0, 'failed' => 0]));
        $this->assertEquals(['exment:sync' => 1], $this->kept('job_failed'));
        $this->assertEquals(['role_group' => 1], $this->kept('admin_change'), 'the change, not the read');
        $this->assertEquals(['my_page' => 1], $this->kept('plugin_use'));

        // counted again: the same numbers, not twice; a counter of the day stays
        Insights::hit('webhook_failed', 'hooks.example.com');
        Insights::$now = $day->copy()->setTime(12, 0);
        Insights::hit('webhook_failed', 'hooks.example.com');
        Insights::$now = $day->copy()->addDay()->setTime(4, 50);
        Insights::collect($day);
        $this->assertEquals(['ok' => 2, 'error' => 1], $this->kept('mcp'));
        $this->assertEquals(['hooks.example.com' => 1], $this->kept('webhook_failed'));
        $this->assertEquals(['hooks.example.com' => 1], $this->kept('webhook_failed', $day->copy()->addDay()->format('Y-m-d')));
    }

    /**
     * The keys the same once kept (two long paths the same in the first 191 characters, two keys
     * different only in the case) are one row, their counts added up: the nightly count does not
     * break the unique index.
     */
    public function testTheKeysTheSameOnceKept(): void
    {
        $long = '/admin/data/' . str_repeat('a', 200);
        $this->assertEquals([Insights::key($long . '/one') => 5, 'My_Page' => 3, 'x' => 1], Insights::keptKeys([
            $long . '/one' => 2, $long . '/two' => 3, 'My_Page' => 1, 'my_page' => 2, 'x' => 1,
        ]));

        $this->useFeature();
        $day = Carbon::parse(static::DAY);
        $admin = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $at = $day->copy()->setTime(10, 0);
        BrowserLog::query()->insert([
            ['base_user_id' => $admin->base_user_id, 'kind' => BrowserLog::KIND_ERROR, 'path' => $long . '/one', 'duration_ms' => null, 'count' => 2, 'created_at' => $at],
            ['base_user_id' => $admin->base_user_id, 'kind' => BrowserLog::KIND_ERROR, 'path' => $long . '/two', 'duration_ms' => null, 'count' => 3, 'created_at' => $at],
        ]);
        $prefix = trim(strval(config('admin.route.prefix')), '/');
        $start = ($prefix === '' ? '' : $prefix . '/') . 'plugins/';
        OperationLog::query()->insert([
            ['user_id' => $admin->id, 'path' => $start . 'My_Page/list', 'method' => 'GET', 'ip' => '192.0.2.1', 'input' => '{}', 'created_at' => $at, 'updated_at' => $at],
            ['user_id' => $admin->id, 'path' => $start . 'my_page/edit', 'method' => 'GET', 'ip' => '192.0.2.1', 'input' => '{}', 'created_at' => $at, 'updated_at' => $at],
        ]);
        Insights::$now = $day->copy()->addDay()->setTime(4, 50);

        $this->assertSame([static::DAY], Insights::collectUntilYesterday($day, $day));
        $this->assertEquals([Insights::key($long . '/one') => 5], $this->kept('browser_error'));
        $plugins = $this->kept('plugin_use');
        $this->assertCount(1, $plugins);
        $this->assertSame(2, array_sum($plugins));
        $this->assertSame('my_page', mb_strtolower(strval(array_key_first($plugins))));
    }

    public function testTheReportAndThePeople(): void
    {
        $this->useFeature();
        $day = Carbon::parse(static::DAY);
        $this->logsOf($day);
        Insights::$now = $day->copy()->addDay()->setTime(4, 50);
        Insights::collect($day);

        $totals = new InsightReport($day->copy()->subDays(6), $day, false);
        $this->assertSame(1, $totals->series('login', [LoginLog::RESULT_FAILURE])[static::DAY]);
        $this->assertSame(7, count($totals->dates()));
        $this->assertSame(['search_data' => 3], $totals->api()['tools']);
        $this->assertSame(1, array_sum($totals->health()['failed']));
        // the totals only: no names
        $this->assertSame([], $totals->security()['failures']);
        $this->assertSame([], $totals->users()['inactive']);
        $this->assertSame([], $totals->tables()['people']);

        // Audit: who failed to sign in
        $people = new InsightReport($day->copy()->subDays(6), $day, true);
        $this->assertSame(['nobody' => 1], $people->security()['failures']);

        // the CSV: one row a number, not the count kept for the API keys
        $rows = $people->csvRows();
        $this->assertContains([static::DAY, 'mcp', 'error', 1], $rows);
        $this->assertEmpty(array_filter($rows, function ($row) {
            return $row[1] === 'api_key_total';
        }));
    }

    /**
     * The last day of the users not active: one grouped query for each log (not three for each
     * user), the latest of the logs for each user, nothing for a user never in them.
     */
    public function testTheLastDayOfManyUsersInFewQueries(): void
    {
        $day = Carbon::parse(static::DAY);
        $this->logsOf($day);
        $admin = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $user1 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $user2 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        // a later sign-in of user1
        (new LoginLog())->forceFill(['login_user_id' => $user1->id, 'base_user_id' => $user1->base_user_id, 'login_name' => $user1->login_name,
            'provider' => 'pure', 'result' => LoginLog::RESULT_SUCCESS, 'ip' => '192.0.2.1', 'created_at' => $day->copy()->addDays(2)->setTime(9, 0)])->save();
        $ids = [intval($admin->base_user_id), intval($user1->base_user_id), intval($user2->base_user_id)];
        $many = array_merge($ids, range(900001, 900200));

        $count = 0;
        \DB::listen(function () use (&$count) {
            $count++;
        });
        $method = new \ReflectionMethod(InsightReport::class, 'lastActiveOf');
        $method->setAccessible(true);
        $last = $method->invoke(null, $many);
        $this->assertLessThanOrEqual(5, $count, 'a few queries for 203 users');
        // the same as reading the logs for each user
        foreach ($ids as $id) {
            $dates = array_filter([
                \Exceedone\Exment\Model\DataAccessDaily::query()->where('base_user_id', $id)->max('date'),
                \Exceedone\Exment\Model\DataAccessLog::query()->where('base_user_id', $id)->max('created_at'),
                LoginLog::query()->where('base_user_id', $id)->where('result', LoginLog::RESULT_SUCCESS)->max('created_at'),
            ]);
            $expected = count($dates) > 0 ? max(array_map(function ($d) {
                return substr(strval($d), 0, 10);
            }, $dates)) : null;
            $this->assertSame($expected, $last[$id] ?? null, "user $id");
        }
        $this->assertGreaterThanOrEqual($day->copy()->addDays(2)->format('Y-m-d'), $last[intval($user1->base_user_id)] ?? '', 'the latest of the logs');
        $this->assertArrayNotHasKey(900001, $last, 'never in the logs');
    }

    public function testThePageTheCsvAndWhoSeesIt(): void
    {
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->useFeature();
        $day = Carbon::parse(static::DAY);
        $this->logsOf($day);
        Insights::$now = $day->copy()->addDay()->setTime(4, 50);
        Insights::collect($day);
        Insights::$now = null;
        $query = '?from=2021-06-09&to=' . static::DAY;

        // a user without the permission
        $this->loginAs(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get(admin_url('insights') . $query, $ajax)->assertStatus(403);
        $this->get(admin_urls('insights', 'export.csv') . $query, $ajax)->assertStatus(403);

        // the system administrator: the totals, the charts and the links to the logs
        $this->loginAs(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $page = $this->get(admin_url('insights') . $query, $ajax);
        $page->assertOk()
            ->assertSee(exmtrans('insights.cards.active_users'))
            ->assertSee('data-insight=', false)
            ->assertSee(exmtrans('insights.sections.security'))->assertSee(exmtrans('insights.sec.backup'))
            ->assertSee(admin_urls('log_management', 'mcp') . '?from=2021-06-09&amp;to=' . static::DAY . '&amp;status=error', false)
            ->assertSee('search_data');
        $csv = $this->get(admin_urls('insights', 'export.csv') . $query);
        $csv->assertOk();
        $text = $csv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFdate,metric,key,value", $text);
        $this->assertStringContainsString(static::DAY . ',mcp,error,1', $text);

        // a user with Audit sees the people
        $user2 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $group = RoleGroup::create(['role_group_name' => 'insights_test', 'role_group_view_name' => 'insights test']);
        RoleGroupPermission::create(['role_group_id' => $group->id, 'role_group_permission_type' => RoleType::SYSTEM, 'role_group_target_id' => null, 'permissions' => [Permission::AUDIT]]);
        $member = new RoleGroupUserOrganization();
        $member->role_group_id = $group->id;
        $member->role_group_user_org_type = 'user';
        $member->role_group_target_id = $user2->base_user_id;
        $member->save();
        System::clearCache();
        $this->loginAs(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->get(admin_url('insights') . $query, $ajax)->assertOk()
            ->assertSee(exmtrans('insights.cards.people'))
            ->assertSee('nobody');
    }

    /**
     * The cards of the security come one after another: the page has their places, each card is
     * made when the page asks for it and kept (?refresh=1 makes it again); not for others.
     */
    public function testTheCardsOfTheSecurityComeOneByOne(): void
    {
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->useFeature();
        $query = '?from=2021-06-09&to=' . static::DAY;
        $this->loginAs(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $page = $this->get(admin_url('insights') . $query, $ajax)->assertOk();
        foreach (\Exceedone\Exment\Services\Insights\InsightSecurity::CARDS as $card) {
            $page->assertSee('data-sec-card="' . $card . '"', false);
        }
        $first = [];
        foreach (\Exceedone\Exment\Services\Insights\InsightSecurity::CARDS as $card) {
            $json = $this->get(admin_urls('insights', 'security', $card) . $query . '&refresh=1', $ajax)->assertOk()->json();
            $this->assertStringContainsString('exm-in-card', $json['html'], $card);
            $this->assertIsInt($json['checked_at']);
            $first[$card] = $json;
        }
        // kept
        $this->assertSame($first['logins'], $this->get(admin_urls('insights', 'security', 'logins') . $query, $ajax)->json());
        $this->get(admin_urls('insights', 'security', 'nothing') . $query, $ajax)->assertNotFound();

        $this->loginAs(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get(admin_urls('insights', 'security', 'checks') . $query, $ajax)->assertStatus(403);
    }

    /**
     * What to do about it (ISS02970): a big table links to its archive (a system administrator,
     * the feature of the archive on), the slow pages to the suggestions of the tuning.
     */
    public function testTheBigTablesAndTheSlowPagesSuggestAFix(): void
    {
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $day = Carbon::parse(static::DAY);
        $this->useFeature();
        $this->logsOf($day);
        Insights::$now = $day->copy()->addDay()->setTime(4, 50);
        Insights::collect($day);
        Insights::$now = null;
        $query = '?from=2021-06-09&to=' . static::DAY;
        $grown = (new InsightReport(Carbon::parse('2021-06-09'), $day, true))->growth()['tables'];
        $big = null;
        foreach ($grown as $t) {
            if (!in_array($t['name'], ['user', 'organization'], true)) {
                $big = $t;
                break;
            }
        }
        $this->assertNotNull($big);

        // the archive is off: no link to it; the slow page links to the tuning
        $this->loginAs(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->get(admin_url('insights') . $query, $ajax)->assertOk()
            ->assertDontSee('data-archive-rows=', false)
            ->assertSee('id="insights-slow-suggest"', false)
            ->assertSee(admin_url('tuning') . '#tuning-auto', false);

        // on: the big table links to the settings of its archive
        System::features([Insights::FEATURE => ['enabled' => true], \Exceedone\Exment\Services\DataArchive\DataArchiver::FEATURE => ['enabled' => true]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        $this->loginAs(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->get(admin_url('insights') . $query, $ajax)->assertOk()
            ->assertSee('data-archive-rows="' . $big['name'] . '"', false)
            ->assertSee(admin_url('data_archive') . '?tab=sources&amp;table=' . urlencode($big['name']), false)
            ->assertSee(exmtrans('insights.suggest_archive'))
            ->assertDontSee('data-archive-rows="user"', false);
    }

    /**
     * The security: the checks of Exment as lights, the failed logins (the names only for Audit),
     * and whether the last backup has the database.
     */
    public function testTheSecurity(): void
    {
        $this->useFeature();
        $day = Carbon::parse(static::DAY);
        $this->logsOf($day);
        \Cache::flush();

        $totals = (new \Exceedone\Exment\Services\Insights\InsightSecurity($day->copy()->subDays(6), $day, false))->cards();
        $this->assertNotEmpty($totals['checks'], 'the items of the security check');
        foreach ($totals['checks'] as $check) {
            $this->assertContains($check['result'], ['ok', 'warning', 'ng']);
        }
        $this->assertSame(1, $totals['logins']['failures']);
        $this->assertSame(1, $totals['logins']['ips']);
        $this->assertSame([], $totals['logins']['names'], 'no names in the totals');
        $this->assertGreaterThanOrEqual(1, $totals['admins']['count']);
        $this->assertArrayHasKey('marks', $totals['api']);
        // nothing secret: no key of the encrypted columns, no APP_KEY
        $text = json_encode($totals) ?: '';
        $this->assertStringNotContainsString(strval(config('app.key')), $text);

        \Cache::flush();
        $audit = (new \Exceedone\Exment\Services\Insights\InsightSecurity($day->copy()->subDays(6), $day, true))->cards();
        $this->assertSame(['nobody' => 1], $audit['logins']['names']);
    }

    public function testABackupWithoutTheDatabase(): void
    {
        $disk = \Storage::disk(\Exceedone\Exment\Model\Define::DISKNAME_BACKUP_SYNC);
        $make = function (string $name, string $definition) use ($disk) {
            $path = $disk->path('list/' . $name . '.zip');
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            $zip = new \ZipArchive();
            $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            $zip->addFromString('table_definition.sql', $definition);
            $zip->addFromString('config.json', '{}');
            $zip->close();
            $run = new \Exceedone\Exment\Model\BackupRun();
            $run->file_name = $name;
            return $run;
        };
        try {
            $this->assertTrue(\Exceedone\Exment\Services\Insights\InsightSecurity::hasDatabase($make('insights_test_ok', 'CREATE TABLE x (id int);')));
            $this->assertFalse(\Exceedone\Exment\Services\Insights\InsightSecurity::hasDatabase($make('insights_test_empty', '')));
            $missing = new \Exceedone\Exment\Model\BackupRun();
            $missing->file_name = 'insights_test_missing';
            $this->assertNull(\Exceedone\Exment\Services\Insights\InsightSecurity::hasDatabase($missing), 'not known without the file');
        } finally {
            $disk->delete(['list/insights_test_ok.zip', 'list/insights_test_empty.zip']);
        }
    }

    /** The indexes of the operation log that start with created_at. */
    protected function createdAtIndexes(): int
    {
        $table = strval(config('admin.database.operation_log_table') ?: 'admin_operation_log');
        return count(array_filter(\Schema::getIndexes($table), function ($index) {
            return strtolower(strval(((array)($index['columns'] ?? []))[0] ?? '')) === 'created_at';
        }));
    }

    /**
     * The operation log has an index on created_at (the nightly count reads it by the time), and the
     * update run again adds none (no change of the table: the test stays in its transaction).
     */
    public function testTheIndexOfTheOperationLog(): void
    {
        $this->assertSame(1, $this->createdAtIndexes());
        $migration = require __DIR__ . '/../../database/migrations/2026_12_13_000002_add_created_at_index_to_admin_operation_log.php';
        $migration->up();
        $migration->up();
        $this->assertSame(1, $this->createdAtIndexes());
    }

    /**
     * Several days of the operation log are read by one query, with the same numbers as day by day.
     */
    public function testTheOperationLogOfSeveralDays(): void
    {
        $this->useFeature();
        $admin = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $prefix = trim(strval(config('admin.route.prefix')), '/');
        $first = Carbon::parse(static::DAY);
        $log = function (Carbon $at, string $path, string $method) use ($admin, $prefix) {
            OperationLog::query()->insert(['user_id' => $admin->id, 'path' => $prefix . '/' . $path, 'method' => $method, 'ip' => '192.0.2.1', 'input' => '{}', 'created_at' => $at, 'updated_at' => $at]);
        };
        // day 1: two changes of a role group (one at 00:00), a read; day 2: nothing; day 3: a plugin page (read, and a post), a change of the system at 23:59
        $log($first->copy(), 'role_group/1', 'PUT');
        $log($first->copy()->setTime(15, 0), 'role_group/2', 'POST');
        $log($first->copy()->setTime(15, 0), 'role_group/2', 'GET');
        $third = $first->copy()->addDays(2);
        $log($third->copy()->setTime(9, 0), 'plugins/my_page/list', 'GET');
        $log($third->copy()->setTime(9, 5), 'plugins/my_page/save', 'POST');
        $log($third->copy()->setTime(23, 59, 59), 'system', 'POST');
        // the day after: not in the days asked
        $log($third->copy()->addDay(), 'system', 'POST');
        Insights::$now = $third->copy()->addDay()->setTime(4, 50);

        $table = strval(config('admin.database.operation_log_table') ?: 'admin_operation_log');
        \DB::flushQueryLog();
        \DB::enableQueryLog();
        Insights::collectUntilYesterday($first, $third);
        $queries = array_filter(\DB::getQueryLog(), function ($query) use ($table) {
            return str_contains(strval($query['query']), $table);
        });
        \DB::disableQueryLog();
        $this->assertCount(1, $queries, 'one query for the three days');

        $expected = [
            [static::DAY, ['role_group' => 2], []],
            [$first->copy()->addDay()->format('Y-m-d'), [], []],
            [$third->format('Y-m-d'), ['system' => 1], ['my_page' => 2]],
        ];
        foreach ($expected as [$date, $changes, $plugins]) {
            $this->assertEquals($changes, $this->kept('admin_change', $date), $date);
            $this->assertEquals($plugins, $this->kept('plugin_use', $date), $date);
        }
        // day by day: the same numbers
        foreach ($expected as [$date, $changes, $plugins]) {
            Insights::collect(Carbon::parse($date));
            $this->assertEquals($changes, $this->kept('admin_change', $date), $date);
            $this->assertEquals($plugins, $this->kept('plugin_use', $date), $date);
        }
    }

    public function testTheCommand(): void
    {
        // off: nothing counted
        $this->assertSame(0, \Artisan::call('exment:insights'));
        $this->assertSame(0, InsightDaily::query()->where('date', static::DAY)->count());
        // the days asked are counted even when it is off
        $this->logsOf(Carbon::parse(static::DAY));
        $this->assertSame(0, \Artisan::call('exment:insights', ['--from' => static::DAY, '--to' => static::DAY]));
        $this->assertEquals(['ok' => 2, 'error' => 1], $this->kept('mcp'));
        $this->assertSame(1, \Artisan::call('exment:insights', ['--from' => 'yesterday']));
    }
}
