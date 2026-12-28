<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Jobs\AutomationRunJob;
use Exceedone\Exment\Model\AutomationFlow;
use Exceedone\Exment\Model\AutomationRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Automation\Automations;
use Exceedone\Exment\Services\Automation\Destinations;
use Exceedone\Exment\Services\Automation\FlowRunner;
use Exceedone\Exment\Services\Automation\RunContext;
use Exceedone\Exment\Services\Automation\RunLimits;
use Exceedone\Exment\Services\Automation\Triggers;
use Exceedone\Exment\Services\Automation\WebhookSender;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * The automations started by themselves (ISS00165, PR 4): a record saved runs the flows turned on
 * of its table and event, only while the feature is used; as the person who made the flow,
 * checked at each run; a flow updating its own record does not start itself again; an error of a
 * flow does not stop the save. And the webhook destinations an administrator allows.
 */
class AutomationTriggersTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected const PUBLIC_URL = 'https://93.184.216.34/hook';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->useFeature(true);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        RunLimits::reset();
        Triggers::reset();
        // only the flows of each test run (the others turned off, in the transaction of the test)
        AutomationFlow::query()->update(['enabled' => false]);
    }

    protected function tearDown(): void
    {
        WebhookSender::$transport = null;
        Features::reset();
        RunLimits::reset();
        Triggers::reset();
        parent::tearDown();
    }

    protected function useFeature(bool $enabled): void
    {
        $settings = Features::settings();
        $settings[Automations::FEATURE] = ['enabled' => $enabled, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        Features::reset();
    }

    protected function login(string $loginId): LoginUser
    {
        System::clearRequestSession();
        $user = LoginUser::findOrFail($loginId);
        $this->be($user, 'admin');
        return $user;
    }

    /**
     * A flow kept and turned on: on the table of the tests, its index_text marked.
     *
     * @param array<int, string> $events
     * @param array<int, array<string, mixed>>|null $actions
     */
    protected function flow(array $events, ?array $actions = null, bool $enabled = true, ?string $creator = null): AutomationFlow
    {
        $flow = new AutomationFlow([
            'enabled' => $enabled,
            'created_user_id' => intval($creator ?? TestDefine::TESTDATA_USER_LOGINID_ADMIN),
        ]);
        $errors = $flow->setFlow([
            'name' => 'trigger ' . uniqid(),
            'trigger' => ['type' => 'record_saved', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'events' => $events],
            'actions' => $actions ?? [['type' => 'update_value', 'target' => 'trigger', 'values' => ['index_text' => 'Marked by ${id}']]],
        ]);
        $this->assertSame([], $errors);
        $flow->save();
        return $flow;
    }

    /**
     * @return \Exceedone\Exment\Model\CustomValue
     */
    protected function create(string $text)
    {
        $record = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->getValueModel();
        $record->setValue(['text' => $text, 'index_text' => 'before']);
        $record->saveOrFail();
        return $record;
    }

    /** @param \Exceedone\Exment\Model\CustomValue $record */
    protected function update($record, string $text): void
    {
        $record = $record->fresh();
        $record->setValue('text', $text);
        $record->saveOrFail();
    }

    /** @return \Illuminate\Support\Collection<int, AutomationRun> */
    protected function runs(AutomationFlow $flow)
    {
        return AutomationRun::query()->where('flow_id', $flow->id)->orderBy('id')->get();
    }

    public function testASaveRunsTheFlowsOfItsTableAndEvent(): void
    {
        $onUpdate = $this->flow(['updated']);
        $record = $this->create('created ' . uniqid());

        // created: the flow of "updated" does not run
        $this->assertSame('before', $record->fresh()->getValue('index_text'));
        $this->assertCount(0, $this->runs($onUpdate));

        // updated: it runs, once (its own save does not start it again, nor is it recorded)
        $this->update($record, 'updated');
        $this->assertSame('Marked by ' . $record->id, $record->fresh()->getValue('index_text'));
        $runs = $this->runs($onUpdate);
        $this->assertCount(1, $runs);
        $this->assertSame(['success', false, $record->id], [$runs[0]->status, $runs[0]->dry_run, $runs[0]->trigger_id]);

        // a flow of "created"
        $onCreate = $this->flow(['created']);
        $other = $this->create('created 2 ' . uniqid());
        $this->assertSame('Marked by ' . $other->id, $other->fresh()->getValue('index_text'));
        $this->assertCount(1, $this->runs($onCreate));
    }

    public function testNothingRunsWhileTheFeatureIsOffOrTheFlowIsNotUsed(): void
    {
        $notUsed = $this->flow(['created', 'updated'], null, false);
        $record = $this->create('not used ' . uniqid());
        $this->update($record, 'again');
        $this->assertSame('before', $record->fresh()->getValue('index_text'));
        $this->assertCount(0, $this->runs($notUsed));

        $used = $this->flow(['created', 'updated']);
        $this->useFeature(false);
        $record = $this->create('feature off ' . uniqid());
        $this->update($record, 'again');
        $this->assertSame('before', $record->fresh()->getValue('index_text'));
        $this->assertCount(0, $this->runs($used));
    }

    public function testTheFlowRunsAsItsMakerCheckedAtEachRun(): void
    {
        // made by someone who is no longer a system administrator: not run, and recorded why
        $flow = $this->flow(['updated'], null, true, TestDefine::TESTDATA_USER_LOGINID_USER1);
        $record = $this->create('maker ' . uniqid());
        $this->update($record, 'updated');

        $this->assertSame('before', $record->fresh()->getValue('index_text'));
        $runs = $this->runs($flow);
        $this->assertCount(1, $runs);
        $this->assertSame(['skipped', 'creator_not_admin'], [$runs[0]->status, $runs[0]->reason]);

        // saved by someone who is not an administrator: the flow of an administrator still runs as its maker
        $byAdmin = $this->flow(['updated']);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $record = $this->create('by user ' . uniqid());
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $fresh = $record->fresh();
        $fresh->setValue('text', 'by user1');
        $fresh->saveOrFail();
        $this->assertSame('Marked by ' . $record->id, $record->fresh()->getValue('index_text'));
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_USER1, strval(\Exment::user()->id), 'the person saving is the same after the run');
        $this->assertCount(1, $this->runs($byAdmin));
    }

    public function testAFailedFlowDoesNotStopTheSave(): void
    {
        $flow = $this->flow(['updated'], [['type' => 'update_value', 'target' => 'trigger', 'values' => ['no_such_column' => 'x']]]);
        $record = $this->create('failing ' . uniqid());
        $this->update($record, 'saved anyway');

        $this->assertSame('saved anyway', $record->fresh()->getValue('text'));
        $runs = $this->runs($flow);
        $this->assertCount(1, $runs);
        $this->assertSame('failed', $runs[0]->status);
        $this->assertSame('column', $runs[0]->actionResults()[0]['error']);
    }

    public function testFlowsCallingEachOtherStopAtTheLimits(): void
    {
        // two flows on "updated", each updating the record: each runs once on it, then stops
        $first = $this->flow(['updated'], [['type' => 'update_value', 'target' => 'trigger', 'values' => ['index_text' => 'first']]]);
        $second = $this->flow(['updated'], [['type' => 'update_value', 'target' => 'trigger', 'values' => ['index_text' => 'second']]]);
        $record = $this->create('chain ' . uniqid());
        $this->update($record, 'start');

        $this->assertLessThanOrEqual(RunLimits::MAX_RUNS, AutomationRun::query()->whereIn('flow_id', [$first->id, $second->id])->count());
        $this->assertSame(0, RunLimits::depth(), 'the chain is over');
        $this->assertContains($record->fresh()->getValue('index_text'), ['first', 'second']);
    }

    /**
     * A flow of another trigger, kept and turned on.
     *
     * @param array<string, mixed> $trigger
     * @param array<int, array<string, mixed>>|null $actions
     */
    protected function flowOf(array $trigger, ?array $actions = null, bool $enabled = true): AutomationFlow
    {
        $flow = new AutomationFlow(['enabled' => $enabled, 'created_user_id' => intval(TestDefine::TESTDATA_USER_LOGINID_ADMIN)]);
        $errors = $flow->setFlow([
            'name' => 'trigger ' . uniqid(),
            'trigger' => $trigger,
            'actions' => $actions ?? [['type' => 'update_value', 'target' => 'trigger', 'values' => ['index_text' => 'Marked by ${id}']]],
        ]);
        $this->assertSame([], $errors);
        $flow->save();
        return $flow;
    }

    public function testAStepOfAWorkflowRunsItsFlows(): void
    {
        $any = $this->flowOf(['type' => 'workflow', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL]);
        $onlyStart = $this->flowOf(['type' => 'workflow', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'statuses' => ['start']],
            [['type' => 'update_value', 'target' => 'trigger', 'values' => ['text' => 'back to start']]]);
        $record = $this->create('workflow ' . uniqid());

        Triggers::workflowMoved($record, 12345);
        $this->assertSame('Marked by ' . $record->id, $record->fresh()->getValue('index_text'));
        $this->assertCount(1, $this->runs($any));
        $this->assertCount(0, $this->runs($onlyStart), 'not the status it names');

        RunLimits::reset();
        Triggers::workflowMoved($record, null);
        $this->assertSame('back to start', $record->fresh()->getValue('text'));
        $this->assertCount(1, $this->runs($onlyStart));

        // the statuses are checked when the flow is kept
        $this->assertContains('trigger.statuses', \Exceedone\Exment\Services\Automation\FlowDefinition::errors([
            'name' => 'x', 'trigger' => ['type' => 'workflow', 'table' => 'a_table', 'statuses' => ['done!']],
            'actions' => [['type' => 'update_value', 'values' => ['a' => 'b']]],
        ]));
    }

    public function testASchedule(): void
    {
        config(['cache.default' => 'array']);
        $count = fn () => CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->getValueModel()->query()->where(ValueKey::of(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'text'), 'scheduled')->count();
        $before = $count();
        $flow = $this->flowOf(['type' => 'schedule', 'cron' => '0 9 * * *'],
            [['type' => 'create_record', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'values' => ['text' => 'scheduled']]]);

        // the job at 9:03 runs it, once; the next job (9:08) does not; nor does the one before 9:00
        // (the scheduler asks anyScheduleDue() first, and does not start the job when it says no)
        $this->assertFalse(Triggers::anyScheduleDue(\Carbon\Carbon::parse('2027-03-01 08:58:00')));
        $this->assertCount(0, Triggers::scheduleDue(\Carbon\Carbon::parse('2027-03-01 08:58:00')));
        $this->assertTrue(Triggers::anyScheduleDue(\Carbon\Carbon::parse('2027-03-01 09:03:00')));
        $this->assertCount(1, Triggers::scheduleDue(\Carbon\Carbon::parse('2027-03-01 09:03:00')));
        $this->assertFalse(Triggers::anyScheduleDue(\Carbon\Carbon::parse('2027-03-01 09:03:30')), 'ran for that time');
        $this->assertCount(0, Triggers::scheduleDue(\Carbon\Carbon::parse('2027-03-01 09:03:30')), 'run again for the same time');
        $this->assertFalse(Triggers::anyScheduleDue(\Carbon\Carbon::parse('2027-03-01 09:08:00')));
        $this->assertCount(0, Triggers::scheduleDue(\Carbon\Carbon::parse('2027-03-01 09:08:00')));
        $this->assertSame($before + 1, $count());
        $runs = $this->runs($flow);
        $this->assertCount(1, $runs);
        $this->assertSame(['success', null], [$runs[0]->status, $runs[0]->trigger_table]);

        // the next day
        $this->assertCount(1, Triggers::scheduleDue(\Carbon\Carbon::parse('2027-03-02 09:00:00')));

        // a schedule needs its cron; the command does nothing while the feature is off
        $this->assertContains('trigger.cron', \Exceedone\Exment\Services\Automation\FlowDefinition::errors([
            'name' => 'x', 'trigger' => ['type' => 'schedule', 'cron' => 'every day'],
            'actions' => [['type' => 'create_record', 'table' => 'a_table', 'values' => ['a' => 'b']]],
        ]));
        $this->useFeature(false);
        $this->assertSame(0, \Artisan::call('exment:automation-schedule'));
        $this->assertStringContainsString('The automations are not used.', \Artisan::output());
    }

    public function testAButtonOnTheDataPage(): void
    {
        $flow = $this->flowOf(['type' => 'button', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'label' => 'Mark it']);
        $notUsed = $this->flowOf(['type' => 'button', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'label' => 'Not used'], null, false);
        $otherTable = $this->flowOf(['type' => 'button', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT, 'label' => 'Other table']);
        $record = $this->create('button ' . uniqid());

        $this->get($record->getUrl())->assertOk()
            ->assertSee('data-automation="' . $flow->id . '"', false)
            ->assertSee('Mark it')
            ->assertDontSee('Not used')
            ->assertDontSee('Other table');

        $url = fn ($flowId) => admin_urls('data', TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, $record->id, 'automation', $flowId);
        $this->post($url($notUsed->id))->assertNotFound();
        $this->post($url($otherTable->id))->assertNotFound();
        $this->assertSame('before', $record->fresh()->getValue('index_text'));

        $this->post($url($flow->id))->assertRedirect($record->getUrl());
        $this->assertSame('Marked by ' . $record->id, $record->fresh()->getValue('index_text'));
        $this->assertCount(1, $this->runs($flow));

        // while the feature is off: no button, and pressing it is not found
        $this->useFeature(false);
        $this->get($record->getUrl())->assertOk()->assertDontSee('data-automation="' . $flow->id . '"', false);
        $this->post($url($flow->id))->assertNotFound();
    }

    /** Who cannot edit the row: no button, and pressing it is not found; nothing runs. */
    public function testWhoCannotEditTheRowCannotPressTheButton(): void
    {
        $flow = $this->flowOf(['type' => 'button', 'table' => TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL, 'label' => 'Mark it']);
        $record = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL)->getValueModel();
        $record->setValue(['text' => 'button ' . uniqid(), 'index_text' => 'before']);
        $record->saveOrFail();

        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $record = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL)->getValueModel($record->id);
        $this->assertNotNull($record, 'the person reads the row');
        $this->assertNotSame(true, $record->enableEdit(true), 'the person cannot edit the row');

        $url = admin_urls('data', TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL, $record->id, 'automation', $flow->id);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post($url)->assertNotFound();
        $this->assertCount(0, $this->runs($flow), 'nothing ran');
        $this->assertSame('before', CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL)->getValueModel($record->id)?->getValue('index_text'));
    }

    public function testManyFlowsOfOneSaveStopAtTheRuns(): void
    {
        // 25 flows on "created", each making a record of another table: one save runs 20 of them,
        // the 5 others are skipped with the reason "runs"
        $flows = [];
        for ($i = 0; $i < RunLimits::MAX_RUNS + 5; $i++) {
            $flows[] = $this->flowOf(['type' => 'record_saved', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'events' => ['created']],
                [['type' => 'create_record', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT, 'values' => ['text' => 'made by a flow']]]);
        }
        $made = fn () => CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT)->getValueModel()->query()->where(ValueKey::of(TestDefine::TESTDATA_TABLE_NAME_EDIT, 'text'), 'made by a flow')->count();
        $before = $made();
        $this->create('many flows ' . uniqid());

        $runs = AutomationRun::query()->whereIn('flow_id', collect($flows)->pluck('id'))->get();
        $this->assertSame(RunLimits::MAX_RUNS, $runs->where('status', 'success')->count());
        $this->assertSame(5, $runs->where('status', 'skipped')->where('reason', 'runs')->count());
        $this->assertSame($before + RunLimits::MAX_RUNS, $made());
        $this->assertSame(0, RunLimits::depth());

        // the next save is a trigger of its own: it runs again (20)
        $this->create('many flows again ' . uniqid());
        $this->assertSame($before + 2 * RunLimits::MAX_RUNS, $made());
    }

    public function testTheWebhookDestinations(): void
    {
        $this->assertSame('name', Destinations::put('has space', self::PUBLIC_URL, null));
        $this->assertSame('url', Destinations::put('plain', 'http://93.184.216.34/hook', null));
        $this->assertSame('url', Destinations::put('inside', 'https://127.0.0.1/hook', null));
        $this->assertSame('url', Destinations::put('private', 'https://10.0.0.1/hook', null));
        $this->assertNull(Destinations::put('accounting', self::PUBLIC_URL, 's3cr3t-key'));

        // the secret is kept encrypted, and never listed
        $this->assertStringNotContainsString('s3cr3t-key', json_encode(System::automation_webhooks()) ?: '');
        $this->assertSame(['accounting' => ['url' => self::PUBLIC_URL, 'has_secret' => true]], Destinations::listed());
        $this->assertSame(['accounting' => ['url' => self::PUBLIC_URL, 'secret' => 's3cr3t-key']], Destinations::all());

        // saved again with an empty secret: the one before is kept
        $this->assertNull(Destinations::put('accounting', 'https://93.184.216.35/hook', ''));
        $this->assertSame('s3cr3t-key', Destinations::all()['accounting']['secret']);

        // the screen: the administrators only, and the secret is not on the page
        $this->get(admin_url('automations'))->assertOk()
            ->assertSee('accounting')
            ->assertSee(exmtrans('automation.screen.destination_has_secret'))
            ->assertDontSee('s3cr3t-key');
        $this->post(admin_urls('automations', 'destinations'), ['name' => 'teams', 'url' => 'https://127.0.0.1/x', 'secret' => ''])
            ->assertRedirect(admin_url('automations'))
            ->assertSessionHas('automation_errors', [exmtrans('automation.screen.destination_error.url')]);
        $this->post(admin_urls('automations', 'destinations'), ['name' => 'teams', 'url' => self::PUBLIC_URL, 'secret' => ''])
            ->assertRedirect(admin_url('automations'));
        $this->assertArrayHasKey('teams', Destinations::listed());

        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->post(admin_urls('automations', 'destinations'), ['name' => 'evil', 'url' => self::PUBLIC_URL], $ajax)->assertForbidden();
        $this->post(admin_urls('automations', 'destinations', 'delete'), ['name' => 'teams'], $ajax)->assertForbidden();
        $this->assertArrayNotHasKey('evil', Destinations::listed());

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->post(admin_urls('automations', 'destinations', 'delete'), ['name' => 'teams'])->assertRedirect(admin_url('automations'));
        $this->assertSame(['accounting'], array_keys(Destinations::listed()));
    }

    public function testATestRunSaysWhenTheDestinationIsNotThere(): void
    {
        $flow = $this->flow(['updated'], [['type' => 'webhook', 'target' => 'nowhere', 'body' => ['text' => '${value:text}']]], false);
        $record = $this->create('webhook ' . uniqid());

        $this->post(admin_urls('automations', $flow->id, 'test'), ['record_id' => $record->id])->assertOk()
            ->assertSee(exmtrans('automation.action_error.destination_unknown'));

        Destinations::put('nowhere', self::PUBLIC_URL, null);
        $this->post(admin_urls('automations', $flow->id, 'test'), ['record_id' => $record->id])->assertOk()
            ->assertSee(exmtrans('automation.screen.action_status.planned'));
    }

    public function testThePersonIsBackAfterAnExceptionInAFlow(): void
    {
        $record = $this->create('exception ' . uniqid());
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $flow = [
            'name' => 'exception',
            'trigger' => ['type' => 'button', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'label' => 'x'],
            'actions' => [['type' => 'webhook', 'target' => 'hook', 'body' => ['text' => '${id}']]],
        ];
        $destinations = ['hook' => ['url' => self::PUBLIC_URL]];
        $during = null;
        WebhookSender::$transport = function () use (&$during) {
            $during = strval(\Exment::user()->id ?? '');
            throw new \RuntimeException('down');
        };

        // an exception in an action: the action failed, and the person is back
        $result = FlowRunner::run($flow, 'exception', TestDefine::TESTDATA_USER_LOGINID_ADMIN, new RunContext($record, 'button'), $destinations);
        $this->assertSame('failed', $result['status']);
        $this->assertSame('exception', $result['actions'][0]['error']);
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_ADMIN, $during, 'run as its maker');
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_USER1, strval(\Exment::user()->id));
        $this->assertSame(0, RunLimits::depth());

        // an exception out of the run itself (here, the log of the failed action): the person is back too
        $log = app('log');
        Log::partialMock()->shouldReceive('warning')->andThrow(new \RuntimeException('log down'));
        try {
            FlowRunner::run($flow, 'exception', TestDefine::TESTDATA_USER_LOGINID_ADMIN, new RunContext($record, 'button'), $destinations);
            $this->fail('the exception goes out of the run');
        } catch (\RuntimeException $ex) {
            $this->assertSame('log down', $ex->getMessage());
        } finally {
            Log::swap($log);
        }
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_USER1, strval(\Exment::user()->id));
        $this->assertSame(0, RunLimits::depth());
    }

    public function testASaveWithAQueueWorkerStartsAJob(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        Http::fake(['*' => Http::response('', 200)]);
        $this->assertNull(Destinations::put('hook', self::PUBLIC_URL, null));
        $flow = $this->flow(['created'], [['type' => 'webhook', 'target' => 'hook', 'body' => ['text' => '${value:text}']]]);

        // the save sends nothing: a job is queued
        $record = $this->create('queued ' . uniqid());
        Http::assertNothingSent();
        $this->assertCount(0, $this->runs($flow));
        Queue::assertPushed(AutomationRunJob::class, function (AutomationRunJob $job) use ($record, $flow) {
            return $job->table === TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL
                && strval($job->recordId) === strval($record->id)
                && $job->event === 'created'
                && $job->flowIds === [intval($flow->id)];
        });

        // the worker runs it: sent, and recorded
        foreach (Queue::pushed(AutomationRunJob::class) as $job) {
            $job->handle();
        }
        Http::assertSentCount(1);
        $runs = $this->runs($flow);
        $this->assertCount(1, $runs);
        $this->assertSame(['success', $record->id], [$runs[0]->status, $runs[0]->trigger_id]);
        $this->assertSame(0, RunLimits::depth());

        // a flow turned off since the save: the job does not run it
        $record = $this->create('queued 2 ' . uniqid());
        $flow->enabled = false;
        $flow->save();
        foreach (Queue::pushed(AutomationRunJob::class)->slice(1) as $job) {
            $job->handle();
        }
        Http::assertSentCount(1);
        $this->assertCount(1, $this->runs($flow));
    }
}
