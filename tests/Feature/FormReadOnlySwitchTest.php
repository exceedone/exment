<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A YES/NO column the form shows as read-only (a switch) keeps the value it has when the form is
 * saved with another value for it: on the parent, and in a row of a child table (1:n) of the form.
 * Everything a test writes is rolled back.
 */
class FormReadOnlySwitchTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected CustomTable $parent;
    protected CustomTable $child;
    protected CustomRelation $relation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $this->parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $this->child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $relation = CustomRelation::getRelationByParentChild($this->parent, $this->child, RelationType::ONE_TO_MANY, true);
        $this->assertNotNull($relation, 'the test data has the 1:n relation parent_table -> child_table');
        $this->relation = $relation;
    }

    protected function tearDown(): void
    {
        System::clearRequestSession();
        System::clearCache();
        parent::tearDown();
    }

    /** The block of the parent's form: its own columns (DEFAULT) or the rows of the child (ONE_TO_MANY). */
    protected function block(int $type): CustomFormBlock
    {
        $form = $this->parent->getPriorityForm();
        $target = $type === FormBlockType::DEFAULT ? $this->parent : $this->child;
        $block = CustomFormBlock::where('custom_form_id', $form->id)
            ->where('form_block_type', $type)
            ->where('form_block_target_table_id', $target->id)
            ->first();
        if (!isset($block)) {
            $block = CustomFormBlock::create([
                'custom_form_id' => $form->id,
                'form_block_view_name' => 'read-only-switch-block',
                'form_block_type' => $type,
                'form_block_target_table_id' => $target->id,
                'available' => 1,
            ]);
        }
        \DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
        return $block;
    }

    /**
     * Show a column of the block: read-only or as an input.
     */
    protected function showColumn(CustomFormBlock $block, CustomTable $table, string $name, bool $readOnly): void
    {
        $column = CustomColumn::getEloquent($name, $table);
        $formColumn = CustomFormColumn::where('custom_form_block_id', $block->id)
            ->where('form_column_type', FormColumnType::COLUMN)
            ->where('form_column_target_id', $column->id)
            ->first();
        if (!isset($formColumn)) {
            $formColumn = new CustomFormColumn();
            $formColumn->custom_form_block_id = $block->id;
            $formColumn->form_column_type = FormColumnType::COLUMN;
            $formColumn->form_column_target_id = $column->id;
            $formColumn->row_no = 1;
            $formColumn->column_no = 1;
            $formColumn->order = 100 + intval($column->id);
        }
        $options = is_array($formColumn->options) ? $formColumn->options : [];
        $options['field_showing_type'] = $readOnly ? 'read_only' : 'default';
        $options['read_only'] = $readOnly ? '1' : '0';
        $options['view_only'] = '0';
        $formColumn->options = $options;
        $formColumn->save();
        System::clearRequestSession();
        System::clearCache();
    }

    protected function newParent(): CustomValue
    {
        $parent = $this->parent->getValueModel();
        $parent->setValue(['text' => 'parent', 'multiples_of_3' => 1]);
        $parent->saveOrFail();
        return $parent;
    }

    protected function newChild(CustomValue $parent): CustomValue
    {
        $child = $this->child->getValueModel();
        $child->parent_id = $parent->id;
        $child->parent_type = $this->parent->table_name;
        $child->setValue(['text' => 'child', 'index_text' => 'before', 'multiples_of_3' => 1]);
        $child->saveOrFail();
        return $child;
    }

    protected function reload(CustomTable $table, int $id): CustomValue
    {
        System::clearRequestSession();
        /** @var CustomValue $value */
        $value = $table->getValueModel()->query()->withoutGlobalScopes()->findOrFail($id);
        return $value;
    }

    /**
     * The parent's form sent, with the YES/NO column turned to NO (as the page sent it after Space
     * on the switch) and another column changed.
     */
    protected function save(CustomValue $parent, ?CustomValue $child = null): void
    {
        $data = ['value' => ['text' => 'parent edited', 'multiples_of_3' => '0']];
        if (isset($child)) {
            $data[$this->relation->getRelationName()] = [
                $child->id => [
                    'id' => $child->id,
                    'value' => ['text' => 'child', 'index_text' => 'after', 'multiples_of_3' => '0'],
                    '_remove_' => 0,
                ],
            ];
        }
        $this->put(admin_url('data/' . $this->parent->table_name . '/' . $parent->id), $data);
    }

    public function testTheParentsReadOnlySwitchKeepsItsValue(): void
    {
        $this->showColumn($this->block(FormBlockType::DEFAULT), $this->parent, 'multiples_of_3', true);
        $parent = $this->newParent();

        // the page shows the switch as read-only
        $html = strval($this->get(admin_url('data/' . $this->parent->table_name . '/' . $parent->id . '/edit'))->assertStatus(200)->getContent());
        preg_match_all('/<input type="checkbox"[^>]*>/', $html, $inputs);
        $switches = array_values(array_filter($inputs[0], function ($input) {
            return str_contains($input, 'multiples_of_3') && str_contains($input, 'la_checkbox');
        }));
        $this->assertNotEmpty($switches, 'the switch of multiples_of_3 is on the form');
        $this->assertStringContainsString('readonly', $switches[0]);

        $this->save($parent);

        $saved = $this->reload($this->parent, $parent->id);
        $this->assertSame('parent edited', $saved->getValue('text'), 'the form was saved');
        $this->assertSame(1, intval($saved->getValue('multiples_of_3')));
    }

    public function testTheParentsSwitchNotReadOnlyIsSavedAsSent(): void
    {
        $this->showColumn($this->block(FormBlockType::DEFAULT), $this->parent, 'multiples_of_3', false);
        $parent = $this->newParent();

        $this->save($parent);

        $saved = $this->reload($this->parent, $parent->id);
        $this->assertSame('parent edited', $saved->getValue('text'));
        $this->assertSame(0, intval($saved->getValue('multiples_of_3')));
    }

    public function testAChildRowsReadOnlySwitchKeepsItsValue(): void
    {
        $block = $this->block(FormBlockType::ONE_TO_MANY);
        foreach (['text', 'index_text'] as $name) {
            $this->showColumn($block, $this->child, $name, false);
        }
        $this->showColumn($block, $this->child, 'multiples_of_3', true);
        $parent = $this->newParent();
        $child = $this->newChild($parent);

        $this->save($parent, $child);

        $saved = $this->reload($this->child, $child->id);
        $this->assertSame('after', $saved->getValue('index_text'), 'the row was saved');
        $this->assertSame(1, intval($saved->getValue('multiples_of_3')));
    }

    public function testAChildRowsSwitchNotReadOnlyIsSavedAsSent(): void
    {
        $block = $this->block(FormBlockType::ONE_TO_MANY);
        foreach (['text', 'index_text', 'multiples_of_3'] as $name) {
            $this->showColumn($block, $this->child, $name, false);
        }
        $parent = $this->newParent();
        $child = $this->newChild($parent);

        $this->save($parent, $child);

        $saved = $this->reload($this->child, $child->id);
        $this->assertSame('after', $saved->getValue('index_text'));
        $this->assertSame(0, intval($saved->getValue('multiples_of_3')));
    }
}
