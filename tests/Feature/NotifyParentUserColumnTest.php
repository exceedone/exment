<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\NotifyTarget;
use Exceedone\Exment\Services\NotifyService;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A notification to the person in charge of the parent record: the user column of the parent
 * (1:n) is offered as a target, for a mail and for the bell, and the user it points at is told.
 */
class NotifyParentUserColumnTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(\Exceedone\Exment\Model\LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function key(CustomTable $child, CustomColumn $parentUser): string
    {
        return "{$parentUser->id}?view_pivot_column_id=" . Define::PARENT_ID_NAME . "&view_pivot_table_id={$child->id}";
    }

    public function testTheParentUserColumnIsOffered(): void
    {
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $parentUser = CustomColumn::getEloquent('user', $parent);
        $parentText = CustomColumn::getEloquent('text', $parent);
        $key = $this->key($child, $parentUser);

        foreach ([NotifyAction::SHOW_PAGE, NotifyAction::EMAIL] as $action) {
            $ids = array_column(NotifyService::getNotifyTargetColumns($child, $action, ['get_realtion_email' => true]), 'id');
            $this->assertContains($key, $ids, "the user column of the parent, for the action {$action}");
            $this->assertNotContains($this->key($child, $parentText), $ids, 'a text column is not a target');
        }

        // without the relation option (the public form, the workflow): as before
        $ids = array_column(NotifyService::getNotifyTargetColumns($child, NotifyAction::SHOW_PAGE, []), 'id');
        $this->assertNotContains($key, $ids);
    }

    public function testTheUserOfTheParentIsTold(): void
    {
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $parentUser = CustomColumn::getEloquent('user', $parent);

        /** @var \Exceedone\Exment\Model\CustomValue|null $childValue */
        $childValue = $child->getValueModel()->query()->whereNotNull('parent_id')->first();
        $this->assertNotNull($childValue);
        /** @var \Exceedone\Exment\Model\CustomValue $parentValue */
        $parentValue = $parent->getValueModel()->query()->find($childValue->getAttribute('parent_id'));
        $userId = array_get((array) $parentValue->getAttribute('value'), 'user');
        if (is_nullorempty($userId)) {
            $parentValue->setValue('user', TestDefine::TESTDATA_USER_LOGINID_USER1)->save();
            $userId = TestDefine::TESTDATA_USER_LOGINID_USER1;
        }

        $notify = new Notify(['notify_trigger' => \Exceedone\Exment\Enums\NotifyTrigger::CREATE_UPDATE_DATA, 'custom_table_id' => $child->id]);
        $targets = NotifyTarget::getModels($notify, $childValue, $this->key($child, $parentUser), [], $child)->filter()->values();

        $this->assertCount(1, $targets);
        $this->assertSame(intval($userId), intval($targets[0]->id()));
    }
}
