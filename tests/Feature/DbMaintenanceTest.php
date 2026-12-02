<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DbMaintenance\DbMaintenance;
use Exceedone\Exment\Services\DbMaintenance\DbMaintenanceException;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The upkeep of the database (ISS02989): the box of the tuning page, refreshing the statistics,
 * compacting a table (only when pressed or at the hour of the plan; it asks for a backup and stops
 * when the disk is too small), and the record.
 *
 * ANALYZE and OPTIMIZE commit in MySQL: no DatabaseTransactions. The settings it changes are kept
 * and put back, and its table is dropped, in tearDown.
 */
class DbMaintenanceTest extends FeatureTestBase
{
    protected const TABLE = 'zz_iss2989_upkeep';

    /** @var array<string, mixed> */
    protected $settings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        System::clearCache();
        $this->settings = ['features' => System::features(), 'plan' => System::db_maintenance_plan(), 'log' => System::db_maintenance_log()];
        Schema::dropIfExists(static::TABLE);
        Schema::create(static::TABLE, function ($table) {
            $table->increments('id');
            $table->string('value');
        });
        for ($i = 0; $i < 20; $i++) {
            DB::table(static::TABLE)->insert(['value' => str_repeat('x', 200)]);
        }
        DbMaintenance::$diskFree = null;
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists(static::TABLE);
        DbMaintenance::$diskFree = null;
        DbMaintenance::$driver = null;
        if (count($this->settings) > 0) {
            System::features($this->settings['features']);
            System::db_maintenance_plan($this->settings['plan']);
            System::db_maintenance_log($this->settings['log']);
        }
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function login(string $id): void
    {
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail($id));
    }

    protected function turnOn(): void
    {
        System::features([DbMaintenance::FEATURE => ['enabled' => true]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /**
     * @return array<string, string>
     */
    protected function ajax(): array
    {
        return ['X-Requested-With' => 'XMLHttpRequest'];
    }

    public function testOffByDefaultThenTheBoxOfTheTuningPage(): void
    {
        System::features([]);
        System::clearCache();
        Features::reset();
        $this->assertFalse(Features::allowed(DbMaintenance::FEATURE));
        $this->get(admin_url('tuning'), $this->ajax())->assertOk()->assertDontSee('id="tuning-db"', false);
        $this->post(admin_urls('tuning', 'action'), ['action' => 'db_analyze'], $this->ajax())->assertStatus(403);

        $this->turnOn();
        $this->get(admin_url('tuning'), $this->ajax())->assertOk()
            ->assertSee('id="tuning-db"', false)
            ->assertSee('id="tuning-db-analyze"', false)
            ->assertSee('data-db-table="', false)
            ->assertSee(exmtrans('tuning.db.analyze'));
        // no backup of the last days: told, and the button of compacting is off
        if (DbMaintenance::recentBackup() === null) {
            $this->get(admin_url('tuning'), $this->ajax())->assertSee('id="tuning-db-no-backup"', false);
        }
    }

    public function testRefreshTheStatistics(): void
    {
        $this->turnOn();
        $this->post(admin_urls('tuning', 'action'), ['action' => 'db_analyze', 'tables' => [static::TABLE]], $this->ajax())
            ->assertRedirect(admin_url('tuning') . '#tuning-db');
        System::clearCache();
        $last = DbMaintenance::log()[0];
        $this->assertSame(DbMaintenance::ANALYZE, $last['action']);
        $this->assertSame([static::TABLE], $last['tables']);
        $this->assertSame('screen', $last['by']);
        $this->assertNotNull($last['user_id']);

        // a name that is not a table of the database: refused, nothing run
        try {
            DbMaintenance::analyze([static::TABLE . '`; drop table users; --']);
            $this->fail('a name not of the schema was run');
        } catch (DbMaintenanceException $e) {
            $this->assertSame('table', $e->reason);
        }
    }

    public function testCompactingAsksForABackupAndTheSpace(): void
    {
        $this->turnOn();
        // the page asks to confirm that the table is copied
        $this->post(admin_urls('tuning', 'action'), ['action' => 'db_optimize', 'table' => static::TABLE], $this->ajax())->assertRedirect();
        System::clearCache();
        $this->assertNotSame(DbMaintenance::OPTIMIZE, DbMaintenance::log()[0]['action'] ?? null);

        // the disk is too small (known): stops
        DbMaintenance::$diskFree = 1;
        try {
            DbMaintenance::optimize(static::TABLE, 1, true);
            $this->fail('compacted without the space');
        } catch (DbMaintenanceException $e) {
            $this->assertSame('disk', $e->reason);
        }

        // the space is not known (a database on another server): it goes on
        DbMaintenance::$diskFree = false;
        $preview = DbMaintenance::preview(static::TABLE);
        $this->assertNull($preview['disk_free']);
        $this->assertNull($preview['enough']);
        if (!$preview['backup']) {
            try {
                DbMaintenance::optimize(static::TABLE, 1);
                $this->fail('compacted without a backup');
            } catch (DbMaintenanceException $e) {
                $this->assertSame('backup', $e->reason);
            }
        }
        // the rows deleted, then compacted (with --without-backup as the command does)
        DB::table(static::TABLE)->where('id', '>', 5)->delete();
        $result = DbMaintenance::optimize(static::TABLE, 1, true, 'command');
        $this->assertSame(static::TABLE, $result['table']);
        $this->assertSame(5, DB::table(static::TABLE)->count());
        System::clearCache();
        $last = DbMaintenance::log()[0];
        $this->assertSame(DbMaintenance::OPTIMIZE, $last['action']);
        $this->assertSame('command', $last['by']);
        $this->assertSame(!$preview['backup'], $last['without_backup']);
    }

    public function testThePlanRunsOnlyAtItsHour(): void
    {
        $this->turnOn();
        $this->post(admin_urls('tuning', 'action'), ['action' => 'db_plan', 'hour' => '3', 'analyze' => '1', 'optimize' => [static::TABLE]], $this->ajax())->assertRedirect();
        System::clearCache();
        $this->assertSame(['hour' => 3, 'optimize' => [static::TABLE], 'analyze' => true], DbMaintenance::plan());

        $this->assertSame([], DbMaintenance::runPlan(Carbon::parse('2026-12-01 04:15')));
        DbMaintenance::$diskFree = 1;
        $lines = DbMaintenance::runPlan(Carbon::parse('2026-12-01 03:15'));
        $this->assertStringStartsWith('analyze: ', $lines[0]);
        // the disk too small: the compaction is skipped and recorded, not run
        $this->assertStringContainsString('optimize ' . static::TABLE . ': skipped', $lines[1]);
        System::clearCache();
        $this->assertSame('skipped', DbMaintenance::log()[0]['action']);
        $this->assertSame('schedule', DbMaintenance::log()[0]['by']);

        // no hour: nothing
        DbMaintenance::savePlan(null, [], false);
        $this->assertSame([], DbMaintenance::runPlan(Carbon::parse('2026-12-01 03:15')));
        // a table not of the schema cannot be put in the plan
        $this->expectException(DbMaintenanceException::class);
        DbMaintenance::savePlan(3, ['no_such_table_iss2989'], false);
    }

    public function testTheCommandAndWhoMayUseIt(): void
    {
        $this->turnOn();
        $this->assertSame(0, \Artisan::call('exment:db-maintenance', ['action' => 'status', '--table' => static::TABLE]));
        $output = \Artisan::output();
        $this->assertStringContainsString(static::TABLE, $output);
        $this->assertMatchesRegularExpression('/\d+ tables, /', $output);
        $this->assertSame(1, \Artisan::call('exment:db-maintenance', ['action' => 'optimize']));
        $this->assertSame(0, \Artisan::call('exment:db-maintenance', ['action' => 'analyze', '--table' => static::TABLE]));

        // a user who is not a system administrator: not the tuning page
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->post(admin_urls('tuning', 'action'), ['action' => 'db_analyze'], $this->ajax())->assertStatus(403);
    }

    public function testWhatIsWorthCompacting(): void
    {
        $mb = 1024 * 1024;
        $this->assertFalse(DbMaintenance::compactable(500 * $mb, 10 * $mb));
        $this->assertTrue(DbMaintenance::compactable(500 * $mb, 100 * $mb));
        // 64 MB free in a table of 10 GB: not 10%
        $this->assertFalse(DbMaintenance::compactable(10 * 1024 * $mb, 64 * $mb));
        $this->assertSame(1, DbMaintenance::seconds(0));
        $this->assertSame(35, DbMaintenance::seconds(1024 * $mb));
    }
}
