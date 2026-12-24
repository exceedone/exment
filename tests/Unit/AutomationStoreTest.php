<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\AutomationFlow;
use Exceedone\Exment\Model\AutomationRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Automation\Automations;
use Exceedone\Exment\Services\Automation\RunContext;
use Exceedone\Exment\Services\Automation\RunLimits;
use Exceedone\Exment\Services\Automation\WebhookSender;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Schema;

/**
 * The automations kept in the database (ISS00165, PR 2): the two tables, a flow kept only when
 * valid, the record of a run without the values of the records, a flow turned off, the records
 * removed after the days of the system setting.
 */
class AutomationStoreTest extends UnitTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        RunLimits::reset();
        WebhookSender::$transport = fn () => ['ok' => true, 'status' => 200, 'error' => ''];
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    protected function tearDown(): void
    {
        WebhookSender::$transport = null;
        RunLimits::reset();
        System::clearRequestSession();
        parent::tearDown();
    }

    public function testTheTablesAreThere(): void
    {
        $this->assertTrue(Schema::hasTable('automation_flows'));
        $this->assertTrue(Schema::hasTable('automation_runs'));
        foreach (['name', 'enabled', 'definition', 'created_user_id'] as $column) {
            $this->assertTrue(Schema::hasColumn('automation_flows', $column), $column);
        }
        foreach (['flow_id', 'status', 'reason', 'dry_run', 'trigger_table', 'trigger_id', 'actions', 'duration_ms', 'created_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('automation_runs', $column), $column);
        }
    }

    public function testOnlyAValidFlowIsKept(): void
    {
        $flow = new AutomationFlow(['created_user_id' => 1]);
        $this->assertNotSame([], $flow->setFlow(['name' => '', 'actions' => []]));
        // nothing kept: the attribute is not set
        $this->assertNull($flow->getAttributes()['definition'] ?? null);

        $this->assertSame([], $flow->setFlow($this->definition('Mark the record')));
        $flow->save();
        $fresh = AutomationFlow::findOrFail($flow->id);
        $this->assertSame('Mark the record', $fresh->name);
        $this->assertSame($this->definition('Mark the record'), $fresh->flow());
        $this->assertFalse($fresh->enabled, 'off at first');
    }

    public function testARunIsRecordedWithoutTheValuesOfTheRecords(): void
    {
        $flow = $this->flow(true);
        $record = $this->record('Secret-Customer-Name');

        $result = Automations::run($flow, new RunContext($record));
        $this->assertSame('success', $result['status'], strval(json_encode($result)));
        $run = AutomationRun::findOrFail($result['run_id']);
        $this->assertSame([$flow->id, 'success', false, CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->table_name, intval($record->id)],
            [$run->flow_id, $run->status, $run->dry_run, $run->trigger_table, $run->trigger_id]);
        $this->assertSame([['index' => 1, 'type' => 'update_value', 'status' => 'done', 'error' => '']], $run->actionResults());
        $this->assertNotNull($run->duration_ms);

        // a test run is recorded as one; the values it shows are not kept
        $result = Automations::run($flow, new RunContext($this->record('Another-Secret')), [], true);
        $run = AutomationRun::findOrFail($result['run_id']);
        $this->assertTrue($run->dry_run);
        $this->assertSame('planned', $run->actionResults()[0]['status']);
        $row = json_encode(\DB::table('automation_runs')->where('id', $run->id)->first());
        $this->assertStringNotContainsString('Another-Secret', strval($row));
        $this->assertStringNotContainsString('Marked by', strval($row), 'the values of a test run are not kept');
    }

    public function testAFlowTurnedOffDoesNotRunAndIsRecorded(): void
    {
        $flow = $this->flow(false);
        $record = $this->record('Before');
        $result = Automations::run($flow, new RunContext($record));
        $this->assertSame(['skipped', 'disabled'], [$result['status'], $result['reason']]);
        $this->assertSame('Before', CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->getValueModel()->query()->whereKey($record->id)->first()?->getValue('index_text'));
        $this->assertSame('disabled', AutomationRun::findOrFail($result['run_id'])->reason);
        // a test run of a flow turned off still runs (to try it before turning it on)
        $this->assertSame('success', Automations::run($flow, new RunContext($record), [], true)['status']);
    }

    public function testTheRecordsAreRemovedAfterTheDaysOfTheSetting(): void
    {
        $flow = $this->flow(true);
        $old = AutomationRun::create(['flow_id' => $flow->id, 'status' => 'success', 'actions' => '[]']);
        \DB::table('automation_runs')->where('id', $old->id)->update(['created_at' => now()->subDays(91)]);
        $recent = AutomationRun::create(['flow_id' => $flow->id, 'status' => 'success', 'actions' => '[]']);
        \DB::table('automation_runs')->where('id', $recent->id)->update(['created_at' => now()->subDays(89)]);

        $this->assertSame(AutomationRun::DEFAULT_DAYS, AutomationRun::days());
        $this->assertSame(1, AutomationRun::purge());
        $this->assertNull(AutomationRun::find($old->id));
        $this->assertNotNull(AutomationRun::find($recent->id));

        System::automation_run_days(30);
        System::clearCache();
        $this->assertSame(30, AutomationRun::days());
        $this->assertSame(1, AutomationRun::purge());
        $this->assertNull(AutomationRun::find($recent->id));
    }

    /** @return array<int, int> the ids of records made so many days ago */
    protected function oldRuns(int ...$days): array
    {
        $flow = $this->flow(true);
        return array_map(function ($day) use ($flow) {
            $run = AutomationRun::create(['flow_id' => $flow->id, 'status' => 'success', 'actions' => '[]']);
            \DB::table('automation_runs')->where('id', $run->id)->update(['created_at' => now()->subDays($day)]);
            return intval($run->id);
        }, array_values($days));
    }

    public function testTheNightlyJobRemovesTheOldRecords(): void
    {
        [$old, $recent] = $this->oldRuns(91, 89);
        $this->assertSame(0, \Artisan::call('exment:log-maintenance'));
        $this->assertNull(AutomationRun::find($old));
        $this->assertNotNull(AutomationRun::find($recent));
    }

    public function testNoMoreThanTheLimitAreRemovedInOneRunTheOldestFirst(): void
    {
        // only the records of this test (in its transaction)
        AutomationRun::query()->delete();
        [$last, , , $recent] = $this->oldRuns(95, 200, 150, 10);
        $this->assertSame(2, AutomationRun::purge(2));
        $this->assertSame([$last, $recent], AutomationRun::query()->orderBy('id')->pluck('id')->all());
        $this->assertSame(1, AutomationRun::purge(2), 'the rest in the next run');
        $this->assertSame([$recent], AutomationRun::query()->pluck('id')->all());
        $this->assertSame(0, AutomationRun::purge(2));
    }

    /** @return array<string, mixed> */
    protected function definition(string $name): array
    {
        return [
            'name' => $name,
            'trigger' => ['type' => 'record_saved', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'events' => ['updated']],
            'actions' => [['type' => 'update_value', 'target' => 'trigger', 'values' => ['index_text' => 'Marked by ${id}']]],
        ];
    }

    protected function flow(bool $enabled): AutomationFlow
    {
        $flow = new AutomationFlow(['created_user_id' => intval(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'enabled' => $enabled]);
        $flow->setFlow($this->definition('Flow of the test'));
        $flow->save();
        return $flow;
    }

    protected function record(string $text): \Exceedone\Exment\Model\CustomValue
    {
        $record = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->getValueModel();
        $record->setValue(['text' => $text, 'index_text' => 'Before']);
        $record->saveOrFail();
        return $record;
    }
}
