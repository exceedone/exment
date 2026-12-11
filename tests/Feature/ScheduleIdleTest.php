<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\ScheduledJobRun;
use Exceedone\Exment\Model\SyncConnection;
use Exceedone\Exment\Model\SyncMapping;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\CoreExtensions;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\LogManagement\LogChain;
use Exceedone\Exment\Services\MaintenanceMode;
use Exceedone\Exment\Services\ScheduledJobs\IdleChecks;
use Exceedone\Exment\Services\ScheduledJobs\Recorder;
use Exceedone\Exment\Services\ScheduledJobs\ScheduledJobs;
use Exceedone\Exment\Services\Sync\SyncEngine;
use Exceedone\Exment\Services\SystemRequire\Tuning\ScheduleStatus;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\KeepsRegistrations;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;

/**
 * schedule:run does not start a job with nothing to do now (IdleChecks): the tick of the
 * maintenance without a plan, the seal of the logs without its key, the data sync before the time
 * of a mapping. The page "Scheduled jobs" is not changed by it.
 */
class ScheduleIdleTest extends FeatureTestBase
{
    use DatabaseTransactions;
    use KeepsRegistrations;

    protected string $statusFile;

    /** @var array<string, mixed> */
    protected array $features = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '', 'exment.schedule_skip_idle' => true]);
        $this->features = Features::settings();
        $this->statusFile = storage_path('framework/exment-schedule-idle-test-' . getmypid() . '.json');
        @unlink($this->statusFile);
        ScheduleStatus::$path = $this->statusFile;
        Cache::forget(SyncEngine::FORGOT_KEY);
        IdleChecks::reset();
        Recorder::reset();
        MaintenanceMode::reset();
    }

    protected function tearDown(): void
    {
        // the settings of the features are put back (a log connection may not be rolled back)
        System::features($this->features);
        System::clearRequestSession();
        Features::reset();
        Cache::forget(SyncEngine::FORGOT_KEY);
        MaintenanceMode::reset();
        @unlink($this->statusFile);
        ScheduleStatus::$path = null;
        IdleChecks::reset();
        parent::tearDown();
    }

    protected function useFeature(string $feature, bool $enabled): void
    {
        $settings = Features::settings();
        $settings[$feature] = ['enabled' => $enabled, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        Features::reset();
    }

    public function testTheTickIsIdleWithoutAPlan(): void
    {
        MaintenanceMode::save(['active' => false, 'start_at' => null, 'end_at' => null]);
        MaintenanceMode::reset();
        $this->assertFalse(MaintenanceMode::tickDue());
        $this->assertTrue(IdleChecks::check('exment:maintenance tick'));

        // a planned start that has come
        MaintenanceMode::save(['start_at' => Carbon::now()->subMinute()->format('Y-m-d H:i:s'), 'end_at' => Carbon::now()->addHour()->format('Y-m-d H:i:s')]);
        MaintenanceMode::reset();
        $this->assertTrue(MaintenanceMode::tickDue());
        $this->assertFalse(IdleChecks::check('exment:maintenance tick'));

        // a planned start still to come
        MaintenanceMode::save(['start_at' => Carbon::now()->addHour()->format('Y-m-d H:i:s'), 'end_at' => Carbon::now()->addHours(2)->format('Y-m-d H:i:s')]);
        MaintenanceMode::reset();
        $this->assertFalse(MaintenanceMode::tickDue());

        // an exment:schedule skipped in a maintenance, to run after it
        MaintenanceMode::save(['start_at' => null, 'end_at' => null]);
        System::maintenance_missed_schedule(json_encode([Carbon::now()->format('Y-m-d H:00')]));
        System::clearRequestSession();
        MaintenanceMode::reset();
        $this->assertTrue(MaintenanceMode::tickDue());
        System::maintenance_missed_schedule(json_encode([]));
        System::clearRequestSession();
    }

    public function testTheIdleTickStillTellsThatCronRuns(): void
    {
        MaintenanceMode::save(['active' => false, 'start_at' => null, 'end_at' => null]);
        MaintenanceMode::reset();
        $event = (new Schedule())->command('exment:maintenance tick');
        $this->assertTrue(IdleChecks::idle($event));
        $this->assertNotNull(ScheduleStatus::read()['last_finished']);
        $this->assertSame(0.0, floatval(ScheduleStatus::read()['tasks']['exment:maintenance tick']['last']));
    }

    public function testTheSealOfTheLogsIsIdleWithoutItsKey(): void
    {
        config(['exment.log_integrity_keys' => '']);
        $this->assertTrue(IdleChecks::check('exment:log-seal'));

        $this->useFeature(LogChain::FEATURE, true);
        config(['exment.log_integrity_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        if (LogChain::enabled()) {
            $this->assertFalse(IdleChecks::check('exment:log-seal'));
        }
    }

    public function testTheSyncIsIdleBeforeTheTimeOfAMapping(): void
    {
        $this->useFeature(SyncEngine::FEATURE, false);
        $this->assertFalse(SyncEngine::hasWork());
        $this->assertTrue(IdleChecks::check('exment:sync'));

        $this->useFeature(SyncEngine::FEATURE, true);
        SyncMapping::query()->delete();
        // the values sent are forgotten once an hour
        $this->assertTrue(SyncEngine::forgetDue());
        $this->assertTrue(SyncEngine::hasWork());
        SyncEngine::forgot();
        $this->assertFalse(SyncEngine::forgetDue());
        $this->assertFalse(SyncEngine::hasWork());
        $this->assertTrue(IdleChecks::check('exment:sync'));

        $mapping = $this->mapping();
        // a new mapping (no time yet) runs
        $this->assertTrue(SyncEngine::anyDue());
        $this->assertFalse(IdleChecks::check('exment:sync'));
        $mapping->next_run_at = Carbon::now()->addMinutes(30);
        $mapping->save();
        $this->assertTrue(IdleChecks::check('exment:sync'));
        $mapping->next_run_at = Carbon::now()->subMinute();
        $mapping->save();
        $this->assertFalse(IdleChecks::check('exment:sync'));
        // a mapping turned off does not run
        $mapping->enabled = false;
        $mapping->save();
        $this->assertTrue(IdleChecks::check('exment:sync'));
    }

    public function testOffEveryJobRuns(): void
    {
        config(['exment.log_integrity_keys' => '']);
        $event = (new Schedule())->command('exment:log-seal');
        $this->assertTrue(IdleChecks::idle($event));
        config(['exment.schedule_skip_idle' => false]);
        $this->assertFalse(IdleChecks::idle($event));
        // the other jobs, and a batch plugin that is not there, are never idle
        $this->assertFalse(IdleChecks::check('exment:schedule'));
        $this->assertFalse(IdleChecks::check('exment:batch 999999'));
    }

    public function testTheConsoleSkipsAnIdleJobAndDoesNotKeepItAsARun(): void
    {
        config(['exment.log_integrity_keys' => '']);
        $this->useFeature(ScheduledJobs::FEATURE, true);
        ScheduledJobRun::query()->delete();
        $events = collect(app(Schedule::class)->events());
        $seal = $events->first(function ($e) {
            return ScheduledJobs::key($e) === 'exment:log-seal';
        });
        $this->assertNotNull($seal);
        $this->assertFalse($seal->filtersPass(app()));
        Recorder::skipped($seal);
        $this->assertSame(0, ScheduledJobRun::query()->where('job_key', 'exment:log-seal')->count());

        // the page builds its own list: the job is not shown as disabled for it
        $page = ScheduledJobs::event('exment:log-seal');
        $this->assertNotNull($page);
        $this->assertTrue($page->filtersPass(app()));
    }

    public function testAnApplicationTellsWhetherItsJobIsIdle(): void
    {
        $registrations = $this->rememberRegistrations([CoreExtensions::class => null]);
        try {
            $this->assertFalse(IdleChecks::check('app:idle-test'));

            CoreExtensions::addScheduleIdleCheck('app:idle-test', function () {
                return true;
            });
            $this->assertTrue(IdleChecks::check('app:idle-test'));
            $event = (new Schedule())->command('app:idle-test');
            $this->assertTrue(IdleChecks::idle($event));
            $this->assertTrue(IdleChecks::wasIdle($event));
            config(['exment.schedule_skip_idle' => false]);
            $this->assertFalse(IdleChecks::idle($event));
            config(['exment.schedule_skip_idle' => true]);

            // something to do
            CoreExtensions::addScheduleIdleCheck('app:idle-test', function () {
                return false;
            });
            $this->assertFalse(IdleChecks::idle($event));
            $this->assertFalse(IdleChecks::wasIdle($event));

            // a check that fails: the job runs
            CoreExtensions::addScheduleIdleCheck('app:idle-test', function () {
                throw new \RuntimeException('broken');
            });
            $this->assertFalse(IdleChecks::check('app:idle-test'));
        } finally {
            $this->putBackRegistrations($registrations);
        }
        $this->assertNull(CoreExtensions::scheduleIdleCheck('app:idle-test'));
    }

    protected function mapping(): SyncMapping
    {
        $connection = new SyncConnection(['name' => 'idle test', 'connector' => 'fakeexport', 'settings' => [], 'enabled' => true]);
        $connection->save();
        /** @var SyncMapping $mapping */
        $mapping = SyncMapping::query()->create([
            'sync_connection_id' => $connection->id,
            'name' => 'notes',
            'remote_object' => 'notes',
            'custom_table_id' => \Exceedone\Exment\Model\CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT)->id,
            'interval_minutes' => 30,
            'conflict_rule' => SyncMapping::CONFLICT_REMOTE,
            'delete_rule' => SyncMapping::DELETE_MARK,
            'field_map' => [['remote' => 'title', 'column' => 'text']],
            'options' => ['check_deletes' => false],
            'enabled' => true,
        ]);
        return $mapping;
    }
}
