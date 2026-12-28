<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomValueAuthoritable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The view of a notification is checked more than once in one request: when a workflow action shares the record with several
 * users (each one is a share), or when two notifications have the same view. Each check has the joins of its view (#3526).
 */
class NotifyViewSeveralTimesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** a table with a workflow */
    private const TABLE = 'custom_value_access_all';

    private CustomTable $table;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->clear();
    }

    protected function tearDown(): void
    {
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    private function clear(): void
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent(self::TABLE);
        $this->assertInstanceOf(CustomTable::class, $table);
        $this->table = $table;
    }

    /** The records whose workflow has not started. */
    private function workflowView(int $condition = FilterOption::WORKFLOW_EQ_STATUS): CustomView
    {
        $view = CustomView::create(['custom_table_id' => $this->table->id, 'view_view_name' => uniqid('v'), 'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::FILTER, 'options' => []]);
        $filter = new CustomViewFilter();
        $filter->custom_view_id = $view->id;
        $filter->view_column_type = ConditionType::WORKFLOW;
        $filter->view_column_table_id = $this->table->id;
        $filter->view_column_target_id = SystemColumn::WORKFLOW_STATUS()->option()['id'];
        $filter->view_filter_condition = $condition;
        $filter->view_filter_condition_value_text = strval(json_encode([Define::WORKFLOW_START_KEYNAME]));
        $filter->save();
        return $view;
    }

    private function notify(CustomView $view, string $trigger): Notify
    {
        $notify = new Notify();
        $notify->notify_view_name = uniqid('n');
        $notify->target_id = $this->table->id;
        $notify->notify_trigger = $trigger;
        $notify->mail_template_id = 6;
        $notify->active_flg = 1;
        $notify->custom_view_id = $view->id;
        // not sent for a share: the view is checked first all the same
        $notify->trigger_settings = ['notify_saved_trigger' => ['created']];
        $notify->action_settings = [];
        $notify->save();
        return $notify;
    }

    /** A record whose workflow has not started. */
    private function record(): CustomValue
    {
        $record = $this->table->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $record);
        $record->setValue(['text' => 'notify view'])->save();
        DB::table('custom_value_authoritables')->where('parent_type', self::TABLE)->where('parent_id', $record->id)->delete();
        $this->clear();
        $record = $this->table->getValueModel($record->id);
        $this->assertInstanceOf(CustomValue::class, $record);
        return $record;
    }

    public function testTheRecordIsSharedWithSeveralUsers(): void
    {
        $record = $this->record();
        $this->notify($this->workflowView(), NotifyTrigger::CREATE_UPDATE_DATA);
        $this->clear();
        $record = $this->table->getValueModel($record->id);
        $this->assertInstanceOf(CustomValue::class, $record);
        $this->assertGreaterThan(0, $record->custom_table->notifies->count());
        $users = $this->table->getAccessibleUserIds()->take(3)->map(fn ($id) => ['related_id' => $id, 'related_type' => SystemTableName::USER])->values();
        $this->assertCount(3, $users, 'Fixture: three users who may open the table');

        // as WorkflowAction::executeAction() does for the users of the next step
        CustomValueAuthoritable::setAuthoritableByUserOrgArray($record, $users, true);

        $this->assertSame(3, DB::table('custom_value_authoritables')->where('parent_type', self::TABLE)->where('parent_id', $record->id)->count());
    }

    public function testEachCheckTellsOfItsRecord(): void
    {
        $record = $this->record();
        $started = $this->workflowView(FilterOption::WORKFLOW_NE_STATUS);
        $notStarted = $this->workflowView();
        // two notifications with the same view, and one with another
        $first = $this->notify($notStarted, NotifyTrigger::BUTTON);
        $second = $this->notify($notStarted, NotifyTrigger::BUTTON);
        $third = $this->notify($started, NotifyTrigger::BUTTON);
        $this->clear();
        foreach ([1, 2] as $time) {
            $this->assertTrue($first->isNotifyTarget($record, NotifyTrigger::BUTTON), "$time");
            $this->assertTrue($second->isNotifyTarget($record, NotifyTrigger::BUTTON), "$time");
            $this->assertFalse($third->isNotifyTarget($record, NotifyTrigger::BUTTON), "$time");
        }
    }
}
