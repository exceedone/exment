<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifyActionTarget;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Jobs\NotifyUserJob;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Notify\NotifyNavbarBatch;
use Exceedone\Exment\Services\Notify\NotifyRunner;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;

/**
 * The notifications of a saved record are made after the response or by the queue, not while
 * the save waits (ISS02906). The same users get the same bells as when the save made them.
 */
class NotifyLaterTest extends UnitTestBase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        config(['exment.notify_mode' => 'auto']);
        parent::tearDown();
    }

    public function testMode(): void
    {
        config(['exment.notify_mode' => 'auto', 'queue.default' => 'database']);
        $this->assertSame(NotifyRunner::QUEUE, NotifyRunner::mode());

        // a command (the tests too): at once, as before
        config(['queue.default' => 'sync']);
        $this->assertSame(NotifyRunner::SYNC, NotifyRunner::mode());

        foreach ([NotifyRunner::QUEUE, NotifyRunner::AFTER_RESPONSE, NotifyRunner::SYNC] as $mode) {
            config(['exment.notify_mode' => $mode]);
            $this->assertSame($mode, NotifyRunner::mode());
        }
    }

    public function testTheSameBellsAfterTheResponse(): void
    {
        $sync = $this->bells(NotifyRunner::SYNC, 'later_sync');
        $this->assertSame(['user1', 'user2'], $sync['got']);

        $later = $this->bells(NotifyRunner::AFTER_RESPONSE, 'later_after');
        $this->assertSame([], $later['before'], 'no bell before the response is sent');
        $this->assertSame($sync['got'], $later['got']);
        $this->assertSame($sync['subjects'], $later['subjects']);
    }

    public function testTheSameBellsByTheQueue(): void
    {
        $sync = $this->bells(NotifyRunner::SYNC, 'later_sync_q');

        // only this job is held (the bells it makes go through the sync queue as always)
        $fake = Queue::fake([NotifyUserJob::class]);
        $queued = $this->bells(NotifyRunner::QUEUE, 'later_queue');
        $this->assertSame([], $queued['got'], 'nothing while the save waits');
        // one job for this notification (the other notifications of the table have their own)
        $notifyId = intval($queued['notify']->id);
        $jobs = $fake->pushed(NotifyUserJob::class, fn (NotifyUserJob $job) => $job->notifyId === $notifyId);
        $this->assertCount(1, $jobs);

        // the worker runs the job: the same bells
        foreach ($jobs as $job) {
            \Auth::guard('admin')->logout();
            $job->handle();
        }
        $got = $this->namesOf($queued['notify']);
        $this->assertSame($sync['got'], $got);
    }

    /**
     * The bells written at once have the same columns as the bells saved one by one.
     */
    public function testTheBellsWrittenAtOnceAreTheSame(): void
    {
        $columns = function (Notify $notify): array {
            return NotifyNavbar::withoutGlobalScopes()->where('notify_id', $notify->id)->orderBy('target_user_id')->get()
                ->map(function ($bell) {
                    $row = $bell->getAttributes();
                    // the record and the notification differ (two saves), the rest is the same
                    unset($row['id'], $row['notify_id'], $row['parent_id'], $row['notify_subject'], $row['notify_body'], $row['created_at'], $row['updated_at']);
                    ksort($row);
                    return $row;
                })->all();
        };
        $sync = $this->bells(NotifyRunner::SYNC, 'bulk_sync');
        // before the next save: it notifies with the first notification too (the same table and trigger)
        $syncColumns = $columns($sync['notify']);
        $later = $this->bells(NotifyRunner::AFTER_RESPONSE, 'bulk_later');

        $this->assertCount(2, $syncColumns);
        $this->assertCount(2, $columns($later['notify']));
        $this->assertEquals($syncColumns, $columns($later['notify']));
    }

    /**
     * Several records of one save: who may see the table and the template are read once for all of them,
     * the bells are the same in the same order, and a notification that fails does not stop the others.
     */
    public function testManyRecordsOfOneSave(): void
    {
        [$notify, $table] = $this->notifyWhoMaySee();
        $save = function (string $mode) use ($notify, $table): array {
            config(['exment.notify_mode' => $mode]);
            $first = NotifyNavbar::withoutGlobalScopes()->max('id') ?? 0;
            $ids = [];
            foreach (range(1, 4) as $number) {
                $record = $table->getValueModel();
                $record->setValue('text', 'record ' . $number)->save();
                $ids[] = $record->id;
            }
            $lookups = 0;
            \DB::listen(function ($query) use (&$lookups) {
                $lookups += strpos($query->sql, 'role_group_permissions') !== false && strpos($query->sql, 'exists') !== false ? 1 : 0;
            });
            app()->terminate();
            $bells = NotifyNavbar::withoutGlobalScopes()->where('notify_id', $notify->id)->where('id', '>', $first)->orderBy('id')->get()
                ->map(function ($bell) use ($ids) {
                    return array_search($bell->parent_id, $ids) . ' ' . $bell->target_user_id . ' ' . preg_replace('/[0-9]+/', '#', strval($bell->notify_subject));
                })->all();
            return [$bells, $lookups];
        };
        [$sync] = $save(NotifyRunner::SYNC);
        [$later, $lookups] = $save(NotifyRunner::AFTER_RESPONSE);
        $this->assertGreaterThan(7, count($sync), 'more than one user for each record');
        $this->assertSame($sync, $later);
        $this->assertLessThanOrEqual(3, $lookups, 'not once for each record');

        // outside of the notifications nothing is kept
        $made = 0;
        foreach ([1, 2] as $ignored) {
            NotifyRunner::keep('x', function () use (&$made) {
                return ++$made;
            });
        }
        $this->assertSame(2, $made);
        // nothing is left for the next answer
        $count = NotifyNavbar::withoutGlobalScopes()->count();
        app()->terminate();
        $this->assertSame($count, NotifyNavbar::withoutGlobalScopes()->count());
    }

    /**
     * One notification of a save fails: the others are made. One bell cannot be written: the others are.
     */
    public function testOneFailureDoesNotStopTheOthers(): void
    {
        [$notify, $table] = $this->notifyWhoMaySee();
        config(['exment.notify_mode' => NotifyRunner::SYNC]);
        $record = $table->getValueModel();
        $record->setValue('text', 'failure')->save();
        $first = NotifyNavbar::withoutGlobalScopes()->max('id') ?? 0;
        $bells = function () use (&$first): int {
            return NotifyNavbar::withoutGlobalScopes()->where('id', '>', $first)->count();
        };
        $fails = new class () extends Notify {
            /**
             * @param mixed $custom_value
             * @param mixed $options
             * @return void
             */
            public function notifyUser($custom_value, $options = [])
            {
                throw new \RuntimeException('no');
            }
        };
        $run = new \ReflectionMethod(NotifyRunner::class, 'run');
        $run->invoke(null, [[$notify, $record, []]]);
        $each = $bells();
        $this->assertGreaterThan(1, $each);
        $run->invoke(null, [[$notify, $record, []], [$fails, $record, []], [$notify, $record, []]]);
        $this->assertSame(3 * $each, $bells());

        $first = NotifyNavbar::withoutGlobalScopes()->max('id');
        NotifyNavbarBatch::start();
        foreach ([1 => 'subject', 3 => ['no text'], 2 => 'subject'] as $user => $subject) {
            NotifyNavbarBatch::add($notify->id, $record->id, $table->table_name, $subject, 'body', $user, 1);
        }
        NotifyNavbarBatch::flush();
        $this->assertSame([1, 2], NotifyNavbar::withoutGlobalScopes()->where('id', '>', $first)->orderBy('id')->pluck('target_user_id')->map(function ($id) {
            return intval($id);
        })->all());
        $this->assertFalse(NotifyNavbarBatch::collecting());
    }

    /**
     * The bells kept are written after a second too: slow mails between them do not hold them back.
     */
    public function testBellsAreNotKeptForLong(): void
    {
        [$notify, $table] = $this->notifyWhoMaySee();
        $first = NotifyNavbar::withoutGlobalScopes()->max('id') ?? 0;
        NotifyNavbarBatch::start();
        try {
            NotifyNavbarBatch::add($notify->id, 1, $table->table_name, 'subject', 'body', 1, 1);
            NotifyNavbarBatch::writeFull();
            $this->assertFalse(NotifyNavbar::withoutGlobalScopes()->where('id', '>', $first)->exists());
            usleep(1100000);
            NotifyNavbarBatch::writeFull();
            $this->assertTrue(NotifyNavbar::withoutGlobalScopes()->where('id', '>', $first)->exists());
        } finally {
            NotifyNavbarBatch::flush();
        }
    }

    /**
     * A notification of a created record to the users who may see it.
     *
     * @return array{0: Notify, 1: CustomTable}
     */
    protected function notifyWhoMaySee(): array
    {
        $table = CustomTable::getEloquent('custom_value_edit_all');
        $notify = new Notify();
        $notify->notify_view_name = 'who may see';
        $notify->target_id = $table->id;
        $notify->notify_trigger = NotifyTrigger::CREATE_UPDATE_DATA;
        $notify->mail_template_id = 6;
        $notify->active_flg = 1;
        $notify->trigger_settings = ['notify_saved_trigger' => ['created']];
        $notify->action_settings = [['notify_action' => NotifyAction::SHOW_PAGE, 'notify_action_target' => [NotifyActionTarget::HAS_ROLES]]];
        $notify->save();
        System::clearCache();
        $admin = LoginUser::where('base_user_id', getModelName(SystemTableName::USER)::withoutGlobalScopes()->where('value->user_code', 'admin')->first()->id)->first();
        \Auth::guard('admin')->login($admin);
        return [$notify, $table];
    }

    public function testTheShareAndTheDeleteStayAtOnce(): void
    {
        config(['exment.notify_mode' => NotifyRunner::AFTER_RESPONSE]);
        $this->assertFalse(NotifyRunner::defers('shared', ['targetUserOrgs' => []]));
        $this->assertFalse(NotifyRunner::defers('deleted', []));
        $this->assertTrue(NotifyRunner::defers('updated', []));
        $this->assertTrue(NotifyRunner::defers('comment', ['comment' => 'text']));
        config(['exment.notify_mode' => NotifyRunner::SYNC]);
        $this->assertFalse(NotifyRunner::defers('updated', []));
    }

    /**
     * Save a record of custom_value_edit_all with a notification to user1 and user2 (admin saves).
     *
     * @return array{got: array<int, string>, before: array<int, string>, subjects: array<int, string>, notify: Notify}
     */
    protected function bells(string $mode, string $name): array
    {
        config(['exment.notify_mode' => $mode]);
        $userModel = getModelName(SystemTableName::USER);
        $byCode = function ($code) use ($userModel): CustomValue {
            return $userModel::withoutGlobalScopes()->where('value->user_code', $code)->first();
        };
        $actor = $byCode('admin');
        $user1 = $byCode('user1');
        $user2 = $byCode('user2');

        $table = CustomTable::getEloquent('custom_value_edit_all');
        $notify = new Notify();
        $notify->notify_view_name = $name;
        $notify->target_id = $table->id;
        $notify->notify_trigger = NotifyTrigger::CREATE_UPDATE_DATA;
        $notify->mail_template_id = 6;
        $notify->active_flg = 1;
        $notify->trigger_settings = ['notify_saved_trigger' => ['created']];
        $notify->action_settings = [[
            'notify_action' => NotifyAction::SHOW_PAGE,
            'notify_action_target' => [NotifyActionTarget::FIXED_USER],
            'target_users' => [$user1->id, $user2->id],
        ]];
        $notify->save();
        System::clearCache();

        \Auth::guard('admin')->login(LoginUser::where('base_user_id', $actor->id)->first());
        $table->getValueModel()->setValue('text', $name)->save();

        $before = $this->namesOf($notify);
        if ($mode === NotifyRunner::AFTER_RESPONSE) {
            // the answer is sent: the terminating callbacks run
            app()->terminate();
        }

        return [
            'got' => $this->namesOf($notify),
            'before' => $before,
            'subjects' => NotifyNavbar::withoutGlobalScopes()->where('notify_id', $notify->id)->orderBy('target_user_id')->pluck('notify_subject')
                // without the name of the record and the numbers (its id, the time)
                ->map(fn ($subject) => preg_replace('/[0-9]+/', '#', str_replace($name, '', strval($subject))))->all(),
            'notify' => $notify,
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function namesOf(Notify $notify): array
    {
        $userModel = getModelName(SystemTableName::USER);
        return NotifyNavbar::withoutGlobalScopes()->where('notify_id', $notify->id)->pluck('target_user_id')
            ->map(function ($id) use ($userModel) {
                $user = $userModel::withoutGlobalScopes()->find($id);
                return $user ? strval($user->getValue('user_code')) : strval($id);
            })->sort()->values()->all();
    }
}
