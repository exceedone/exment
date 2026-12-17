<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifyActionTarget;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A notification of "data was updated" is sent for an update right after the record was made,
 * by the API, by the form and by a save of the model, once for each update (8.0 sent none:
 * the mail sent log of the "created" notification, which has the record since 8.0, stopped
 * every update for 5 minutes). The "created" one is sent once.
 */
class NotifyUpdateTriggerTest extends ApiTestBase
{
    use DatabaseTransactions;

    /** @var CustomValue */
    private $user1;

    /** @var Notify */
    private $notify;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 10, 0, 0));
        // the notifications are made at once in the test (not after the response)
        config(['exment.notify_mode' => 'sync']);

        $admin = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertInstanceOf(LoginUser::class, $admin);
        $this->be($admin);

        $user1 = getModelName(SystemTableName::USER)::where('value->user_code', 'user1')->first();
        $this->assertNotNull($user1);
        $this->user1 = $user1;

        $target = function ($action) {
            return [
                'notify_action' => $action,
                'notify_action_target' => [NotifyActionTarget::FIXED_USER],
                'target_users' => [$this->user1->id],
            ];
        };
        $notify = new Notify();
        $notify->notify_view_name = 'notify_update_trigger_test';
        $notify->target_id = $this->targetTable()->id;
        $notify->notify_trigger = NotifyTrigger::CREATE_UPDATE_DATA;
        $notify->mail_template_id = 6;
        $notify->active_flg = 1;
        $notify->trigger_settings = ['notify_saved_trigger' => ['created', 'updated']];
        $notify->action_settings = [$target(NotifyAction::EMAIL), $target(NotifyAction::SHOW_PAGE)];
        $notify->save();
        $this->notify = $notify;
        System::clearCache();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        System::clearCache();
        parent::tearDown();
    }

    private function targetTable(): CustomTable
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        return $table;
    }

    private function makeRecord(string $text): CustomValue
    {
        $value = $this->targetTable()->getValueModel();
        $value->setValue('text', $text)->save();
        System::clearRequestSession();
        return $value;
    }

    private function reloadRecord(CustomValue $value): CustomValue
    {
        System::clearRequestSession();
        $record = $this->targetTable()->getValueModel()->query()->withoutGlobalScopes()->where('id', $value->id)->first();
        $this->assertInstanceOf(CustomValue::class, $record);
        return $record;
    }

    private function mailCount(CustomValue $value): int
    {
        $index_user = CustomColumn::getEloquent('user', SystemTableName::MAIL_SEND_LOG)->getIndexColumnName();
        return getModelName(SystemTableName::MAIL_SEND_LOG)::query()
            ->where($index_user, $this->user1->id)
            ->where('parent_id', $value->id)
            ->where('parent_type', $this->targetTable()->table_name)
            ->count();
    }

    private function alertCount(CustomValue $value): int
    {
        return NotifyNavbar::withoutGlobalScopes()
            ->where('notify_id', $this->notify->id)
            ->where('parent_id', $value->id)
            ->where('target_user_id', $this->user1->id)
            ->count();
    }

    public function testCreateIsToldOnce(): void
    {
        $value = $this->makeRecord('created');

        $this->assertSame(1, $this->mailCount($value), 'one mail for the create');
        $this->assertSame(1, $this->alertCount($value), 'one alert for the create');
    }

    public function testAnUpdateOfTheModelIsTold(): void
    {
        $value = $this->makeRecord('created');
        $this->at(0, 10);
        $value->setValue('text', 'updated')->save();

        $this->assertSame(2, $this->mailCount($value), 'the update is told with a mail');
        $this->assertSame(2, $this->alertCount($value), 'the update is told with an alert, once');

        // the next update too
        $this->at(1);
        $value->setValue('text', 'updated again')->save();
        $this->assertSame(3, $this->mailCount($value));
        $this->assertSame(3, $this->alertCount($value));
    }

    public function testAnUpdateByTheApiIsTold(): void
    {
        $value = $this->makeRecord('created');
        $token = $this->getAdminAccessToken([ApiScope::VALUE_WRITE]);
        $this->at(0, 10);

        $this->withHeaders(['Authorization' => "Bearer $token"])
            ->putJson(admin_urls('api', 'data', $this->targetTable()->table_name, $value->id), ['value' => ['text' => 'updated by api']])
            ->assertStatus(200);

        $this->assertSame('updated by api', $this->reloadRecord($value)->getValue('text'));
        $this->assertSame(2, $this->mailCount($value), 'the update by the API is told with a mail');
        $this->assertSame(2, $this->alertCount($value), 'the update by the API is told with an alert, once');
    }

    public function testAnUpdateByTheFormIsTold(): void
    {
        $value = $this->makeRecord('created');
        $this->at(0, 10);

        $response = $this->put(admin_url('data/' . $this->targetTable()->table_name . '/' . $value->id), ['value' => ['text' => 'updated by form']]);
        $this->assertLessThan(500, $response->getStatusCode(), 'the save did not fail');

        $this->assertSame('updated by form', $this->reloadRecord($value)->getValue('text'));
        $this->assertSame(2, $this->mailCount($value), 'the update by the form is told with a mail');
        $this->assertSame(2, $this->alertCount($value), 'the update by the form is told with an alert, once');
    }

    /**
     * A site that sets EXMENT_NOTIFY_SAVED_SKIP_MINUTES keeps the check: the update right after
     * the mail of the create is not told again.
     */
    public function testTheMinutesSetBySiteStillSkip(): void
    {
        config(['exment.notify_saved_skip_minutes' => 5]);
        $value = $this->makeRecord('created');
        $this->at(0, 10);
        $value->setValue('text', 'updated')->save();

        $this->assertSame(1, $this->mailCount($value));
        $this->assertSame(1, $this->alertCount($value));
    }

    private function at(int $minutes, int $seconds = 0): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 10, $minutes, $seconds));
    }
}
