<?php

namespace Exceedone\Exment\Tests\Unit;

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
use Exceedone\Exment\Revisionable\Revision;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Moving a record to the trash and restoring it do not save the record again (ISS03092): the
 * values are kept as they are, byte for byte, even values a save would change (a number too
 * long, an empty number, "1.50", a date that does not exist, yes/no as a string, a date column
 * set on every save). The trash and the restore still set and clear deleted_user_id, move the
 * children, notify the delete and record the revisions of the delete and the restore.
 */
class TrashKeepsValuesTest extends UnitTestBase
{
    use DatabaseTransactions;

    /** @var array<string, int> the times each save event of a record ran */
    protected array $saveEvents = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.delete_force_custom_value' => false, 'exment.notify_mode' => 'sync']);

        $userModel = getModelName(SystemTableName::USER);
        $admin = $userModel::withoutGlobalScopes()->where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::USER, 'user_code'), 'admin')->first();
        \Auth::guard('admin')->login(LoginUser::where('base_user_id', $admin->id)->first());
    }

    protected function tearDown(): void
    {
        config(['exment.notify_mode' => 'auto']);
        System::clearCache();
        parent::tearDown();
    }

    public function testTrashAndRestoreKeepTheValues(): void
    {
        $parentTable = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $childTable = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $this->assertNotNull($parentTable);
        $this->assertNotNull($childTable);

        $childModel = getModelName($childTable);
        $child = $childModel::withoutGlobalScopes()->where('parent_type', $parentTable->table_name)->whereNotNull('parent_id')->orderBy('id')->first();
        $this->assertNotNull($child, 'the test data has a child row');
        $parentId = intval($child->parent_id);

        // the date of the children is set on every save
        $dateColumn = CustomColumn::getEloquent('date', $childTable);
        $options = $dateColumn->options ?? [];
        $options['datetime_now_saving'] = '1';
        DB::table($dateColumn->getTable())->where('id', $dateColumn->id)->update(['options' => json_encode($options)]);
        System::clearCache();

        // values a save would change
        $parentValue = $this->writeValue($parentTable, $parentId, [
            'integer' => '12345678901234567890',
            'decimal' => '1.50',
            'date' => '2026-02-30',
            'multiples_of_3' => '0',
        ]);
        $childIds = $childModel::withoutGlobalScopes()->where('parent_type', $parentTable->table_name)->where('parent_id', $parentId)->pluck('id')->all();
        $this->assertNotEmpty($childIds);
        $childValues = [];
        foreach ($childIds as $childId) {
            $childValues[$childId] = $this->writeValue($childTable, $childId, [
                'integer' => '',
                'decimal' => '1.50',
                'date' => '2001-01-01',
            ]);
        }

        // the delete is notified
        $notify = $this->notify($parentTable, ['deleted']);
        $updateNotify = $this->notify($parentTable, ['updated']);

        $revisions = $this->revisionCount($parentTable, $parentId);
        $this->listenSaveEvents([$parentTable->table_name, $childTable->table_name]);

        // to the trash
        $parent = getModelName($parentTable)::find($parentId);
        $this->assertNotNull($parent);
        $parent->delete();

        $this->assertSame([], $this->saveEvents, 'the record and its children are not saved again');
        $row = $this->row($parentTable, $parentId);
        $this->assertNotNull($row->deleted_at);
        $this->assertSame(intval(\Exment::getUserId()), intval($row->deleted_user_id));
        $this->assertSame($parentValue, $row->value, 'the values are kept as they are');
        foreach ($childValues as $childId => $value) {
            $childRow = $this->row($childTable, $childId);
            $this->assertNotNull($childRow->deleted_at, 'the child is in the trash too');
            $this->assertSame(intval(\Exment::getUserId()), intval($childRow->deleted_user_id));
            $this->assertSame($value, $childRow->value, 'the values of the child are kept as they are');
        }
        $this->assertSame(1, $this->bells($notify), 'the delete is notified');
        $this->assertSame(0, $this->bells($updateNotify), 'the trash is not an update');
        $this->assertSame($revisions + 1, $this->revisionCount($parentTable, $parentId), 'the revision of the delete');

        // back from the trash
        System::clearRequestSession();
        $parent = getModelName($parentTable)::withTrashed()->find($parentId);
        $this->assertTrue($parent->trashed());
        $this->assertTrue($parent->restore());

        $this->assertSame([], $this->saveEvents, 'the record and its children are not saved again');
        $this->assertFalse($parent->trashed());
        $row = $this->row($parentTable, $parentId);
        $this->assertNull($row->deleted_at);
        $this->assertNull($row->deleted_user_id);
        $this->assertSame($parentValue, $row->value, 'the values are kept as they are');
        foreach ($childValues as $childId => $value) {
            $childRow = $this->row($childTable, $childId);
            $this->assertNull($childRow->deleted_at, 'the child is back too');
            $this->assertNull($childRow->deleted_user_id);
            $this->assertSame($value, $childRow->value, 'the values of the child are kept as they are');
        }
        $this->assertSame(0, $this->bells($updateNotify), 'the restore is not an update');
        $this->assertSame($revisions + 2, $this->revisionCount($parentTable, $parentId), 'the revision of the restore');
    }

    /**
     * Write values of a row as they are (as an import or an older version may have left them),
     * and return the value column as the database keeps it.
     *
     * @param array<string, mixed> $values
     */
    protected function writeValue(CustomTable $table, int $id, array $values): string
    {
        $row = $this->row($table, $id);
        $value = json_decode(strval($row->value), true) ?: [];
        $value = array_merge($value, $values);
        DB::table(getDBTableName($table))->where('id', $id)->update(['value' => json_encode($value)]);
        System::clearRequestSession();
        return strval($this->row($table, $id)->value);
    }

    protected function row(CustomTable $table, int $id): \stdClass
    {
        /** @var \stdClass|null $row */
        $row = DB::table(getDBTableName($table))->where('id', $id)->first();
        if ($row === null) {
            $this->fail("the row $id of {$table->table_name}");
        }
        return $row;
    }

    /**
     * @param array<int, string> $tableNames
     */
    protected function listenSaveEvents(array $tableNames): void
    {
        foreach (['saving', 'saved', 'updating', 'updated'] as $event) {
            Event::listen("eloquent.$event: *", function ($eventName, $payload) use ($event, $tableNames) {
                $model = $payload[0] ?? null;
                if ($model instanceof CustomValue && in_array($model->custom_table->table_name, $tableNames, true)) {
                    $this->saveEvents[$event] = ($this->saveEvents[$event] ?? 0) + 1;
                }
            });
        }
    }

    /**
     * @param array<int, string> $triggers
     */
    protected function notify(CustomTable $table, array $triggers): Notify
    {
        $userModel = getModelName(SystemTableName::USER);
        $user1 = $userModel::withoutGlobalScopes()->where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::USER, 'user_code'), 'user1')->first();

        $notify = new Notify();
        $notify->notify_view_name = 'trash_keeps_values_' . implode('_', $triggers);
        $notify->target_id = $table->id;
        $notify->notify_trigger = NotifyTrigger::CREATE_UPDATE_DATA;
        $notify->mail_template_id = 6;
        $notify->active_flg = 1;
        $notify->trigger_settings = ['notify_saved_trigger' => $triggers];
        $notify->action_settings = [[
            'notify_action' => NotifyAction::SHOW_PAGE,
            'notify_action_target' => [NotifyActionTarget::FIXED_USER],
            'target_users' => [$user1->id],
        ]];
        $notify->save();
        System::clearCache();
        return $notify;
    }

    protected function bells(Notify $notify): int
    {
        return NotifyNavbar::withoutGlobalScopes()->where('notify_id', $notify->id)->count();
    }

    protected function revisionCount(CustomTable $table, int $id): int
    {
        return Revision::where('revisionable_type', $table->getValueModel()->getMorphClass())->where('revisionable_id', $id)->count();
    }
}
