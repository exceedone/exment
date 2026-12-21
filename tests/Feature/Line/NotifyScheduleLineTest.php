<?php

namespace Exceedone\Exment\Tests\Feature\Line;

use Carbon\Carbon;
use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifyActionTarget;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Jobs\LineSendJob;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LineAccountLink;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\NotifyTarget;
use Exceedone\Exment\Services\Line\LineSendLogger;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\Feature\FeatureTestBase;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

class NotifyScheduleLineTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    /**
     * The time the tests run at, stopped in the middle of the hour: a reminder is set for the hour
     * of now and the schedule command reads the hour again, so the hour turning in between (a run
     * at 0:59:59) made the reminder not sent.
     *
     * @var Carbon|null
     */
    protected $frozenNow = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->frozenNow = Carbon::now()->startOfHour()->addMinutes(30);
        Carbon::setTestNow($this->frozenNow);
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_USER1));
        config(['exment.line.dedupe_minutes' => 0]);
        Http::fake(['api.line.me/*' => Http::response('{}', 200)]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return mixed
     */
    protected function jobProperty(LineSendJob $job, string $name)
    {
        $prop = (new \ReflectionClass($job))->getProperty($name);
        return $prop->getValue($job);
    }

    /**
     * @param int|string|null $flexTemplateId
     * @return array<int, mixed> [notify, table, recordId, recipientUserId, lineUserId]
     */
    protected function setupTimeReminder($flexTemplateId = null): array
    {
        $hh = Carbon::now()->format('G');
        $targetDate = Carbon::today()->addDays(100)->format('Y-m-d');
        $loginUserId = \Exment::user()->base_user_id;

        /** @var Notify $notify */
        $notify = Notify::where('notify_trigger', NotifyTrigger::TIME)->first();
        $notify->setTriggerSetting('notify_hour', $hh);
        $notify->setTriggerSetting('notify_day', 100);
        $notify->setTriggerSetting('notify_beforeafter', -1);

        $action = [
            'notify_action' => NotifyAction::LINE,
            'notify_action_target' => [NotifyActionTarget::CREATED_USER],
        ];
        if ($flexTemplateId !== null) {
            $action['flex_template_id'] = $flexTemplateId;
        }
        $notify->action_settings = [$action];
        $notify->save();

        /** @var CustomTable $table */
        $table = CustomTable::find($notify->target_id);
        $record = $table->getValueModel()
            ->where('created_user_id', '<>', $loginUserId)->orderBy('id')->first();
        $this->assertNotNull($record, 'Fixture: a record created by another user is required.');
        // Only this record may fall due that day: another one with the same date (from the seed
        // data, or left behind by an earlier test) gets its own reminder and adds a job.
        // (written around Exment, as before: in the JSON, or in the typed column of a table without the JSON copy of
        // the single-valued columns - physical only - where a value in the JSON would be refused)
        $dateColumn = CustomColumn::getEloquent('date', $table);
        if (ShadowlessQuery::appliesTo($table) && $dateColumn instanceof CustomColumn) {
            $pcol = PhysicalNaming::stagingColumn($dateColumn);
            \DB::table(getDBTableName($table))->where('id', '<>', $record->id)->whereDate($pcol, $targetDate)->update([$pcol => null]);
            \DB::table(getDBTableName($table))->where('id', $record->id)->update([$pcol => $targetDate]);
        } else {
            $table->getValueModel()->where('id', '<>', $record->id)
                ->whereDate('value->date', $targetDate)
                ->update(['value->date' => null]);
            $record->update(['value->date' => $targetDate]);
        }

        $recipientUserId = (int) $record->created_user_id;
        $lineUserId = 'Ureminder' . $recipientUserId;
        LineAccountLink::forUser($recipientUserId)->markLinked($lineUserId);

        return [$notify, $table, (int) $record->id, $recipientUserId, $lineUserId];
    }

    protected function seedLog(int $userId, int $parentId, string $parentType): void
    {
        LineSendLogger::record(
            [
                'line_user_id' => 'Useed' . $userId,
                'user_id' => $userId,
                'parent_id' => $parentId,
                'parent_type' => $parentType,
                'message_type' => LineSendLogger::TYPE_TEXT,
                'subject' => 'seed',
                'save_body' => true,
            ],
            [['type' => 'text', 'text' => 'seed']],
            ['ok' => true, 'status' => 200]
        );
    }

    public function testReminderTextDispatchesLineJobForLinkedUser(): void
    {
        Bus::fake();
        [$notify, $table, $recordId, , $lineUserId] = $this->setupTimeReminder();

        $notify->notifySchedule();

        Bus::assertDispatchedAfterResponse(LineSendJob::class, function ($job) use ($lineUserId, $recordId, $table) {
            if ($this->jobProperty($job, 'to') !== $lineUserId) {
                return false;
            }
            $context = $this->jobProperty($job, 'context');
            $this->assertEquals($recordId, $context['parent_id']);
            $this->assertEquals($table->table_name, $context['parent_type']);
            $this->assertEquals('text', $context['message_type']);
            return true;
        });
    }

    public function testReminderSkipsUnlinkedUser(): void
    {
        Bus::fake();
        [$notify, , , $recipientUserId] = $this->setupTimeReminder();
        LineAccountLink::where('user_id', $recipientUserId)->delete();

        $notify->notifySchedule();

        Bus::assertNotDispatchedAfterResponse(LineSendJob::class);
    }

    public function testReminderWithFlexTemplateDispatchesFlexJob(): void
    {
        Bus::fake();

        $tmpl = CustomTable::getEloquent('line_flex_template')->getValueModel();
        $tmpl->setValue([
            'template_name' => 'reminder-test',
            'title' => '${value}',
            'body_items' => '',
        ]);
        $tmpl->save();

        [$notify] = $this->setupTimeReminder((int) $tmpl->id);

        $notify->notifySchedule();

        Bus::assertDispatchedAfterResponse(LineSendJob::class, function ($job) use ($tmpl) {
            $messages = $this->jobProperty($job, 'messages');
            $this->assertEquals('flex', $messages[0]['type']);
            $context = $this->jobProperty($job, 'context');
            $this->assertEquals('flex', $context['message_type']);
            $this->assertEquals((int) $tmpl->id, (int) $context['flex_template_id']);
            return true;
        });
    }

    public function testDedupeOffSendsOnEveryRun(): void
    {
        Bus::fake();
        config(['exment.line.dedupe_minutes' => 0]);
        [$notify] = $this->setupTimeReminder();

        $notify->notifySchedule();
        $notify->notifySchedule();

        Bus::assertDispatchedAfterResponseTimes(LineSendJob::class, 2);
    }

    public function testScheduleCommandDispatchesReminder(): void
    {
        Bus::fake();
        [, , , , $lineUserId] = $this->setupTimeReminder();

        \Artisan::call('exment:notifyschedule');

        Bus::assertDispatchedAfterResponse(LineSendJob::class, function ($job) use ($lineUserId) {
            return $this->jobProperty($job, 'to') === $lineUserId;
        });
    }

    public function testDedupeBlocksSecondSendWithinWindow(): void
    {
        Bus::fake();
        config(['exment.line.dedupe_minutes' => 60]);
        [$notify, $table, $recordId, $recipientUserId] = $this->setupTimeReminder();

        $this->seedLog($recipientUserId, $recordId, $table->table_name);

        $notify->notifySchedule();

        Bus::assertNotDispatchedAfterResponse(LineSendJob::class);
    }

    public function testDedupeAllowsSendWhenLogOlderThanWindow(): void
    {
        Bus::fake();
        config(['exment.line.dedupe_minutes' => 60]);
        [$notify, $table, $recordId, $recipientUserId] = $this->setupTimeReminder();

        Carbon::setTestNow(Carbon::now()->subHours(2));
        $this->seedLog($recipientUserId, $recordId, $table->table_name);
        Carbon::setTestNow($this->frozenNow);

        $notify->notifySchedule();

        Bus::assertDispatchedAfterResponse(LineSendJob::class);
    }

    public function testDeletedUserGetsNoLineMessage(): void
    {
        $userId = (int) TestDefine::TESTDATA_USER_LOGINID_USER1;
        LineAccountLink::forUser($userId)->markLinked('Unotifydeleted');
        $userModel = getModelName(SystemTableName::USER);
        $params = ['subject' => 'subject', 'body' => 'body'];

        Bus::fake();
        \Exceedone\Exment\Services\NotifyService::notifyLine(['user' => NotifyTarget::getModelAsUser($userModel::find($userId))] + $params);
        Bus::assertDispatchedAfterResponse(LineSendJob::class);

        $userModel::find($userId)->delete();

        // a target such as "created user" reads the user withTrashed, so a deleted user still arrives here
        Bus::fake();
        \Exceedone\Exment\Services\NotifyService::notifyLine(['user' => NotifyTarget::getModelAsUser($userModel::withTrashed()->find($userId))] + $params);
        Bus::assertNotDispatched(LineSendJob::class);
    }

    public function testDedupeDoesNotApplyToNonTimeTrigger(): void
    {
        Bus::fake();
        config(['exment.line.dedupe_minutes' => 60]);
        [, $table, $recordId, $recipientUserId, $lineUserId] = $this->setupTimeReminder();

        $this->seedLog($recipientUserId, $recordId, $table->table_name);

        $record = $table->getValueModel()->find($recordId);
        $wfNotify = Notify::where('notify_trigger', NotifyTrigger::WORKFLOW)->first();
        $this->assertNotNull($wfNotify, 'Fixture: a WORKFLOW notify is required.');
        $user = \Exceedone\Exment\Model\NotifyTarget::getModelAsUser(LoginUser::where('id', $recipientUserId)->firstOrFail()->base_user);

        \Exceedone\Exment\Services\NotifyService::notifyLine([
            'notify' => $wfNotify,
            'user' => $user,
            'custom_value' => $record,
            'subject' => 'wf subject',
            'body' => 'wf body',
        ]);

        Bus::assertDispatchedAfterResponse(LineSendJob::class, function ($job) use ($lineUserId) {
            return $this->jobProperty($job, 'to') === $lineUserId;
        });
    }
}
