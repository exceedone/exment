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
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction;
use Exceedone\Exment\Services\Relation\OneChild;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * One child per parent on a 1:n relation (ISS02875, GitHub #995): the option one_child of the
 * relation refuses a second child, from the child's form, the API, the import (CustomTable /
 * CustomValue validation) and the parent's form (its rows); it cannot be turned on while a parent
 * has two children. Everything a test writes is rolled back.
 */
class OneChildRelationTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected CustomTable $parent;
    protected CustomTable $child;
    protected CustomRelation $relation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $this->parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $this->child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $relation = CustomRelation::getRelationByParentChild($this->parent, $this->child, RelationType::ONE_TO_MANY, true);
        $this->assertNotNull($relation, 'the test data has the 1:n relation parent_table -> child_table');
        $this->relation = $relation;
    }

    protected function tearDown(): void
    {
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function setOneChild(bool $on): void
    {
        $this->relation->setOption('one_child', $on ? 1 : 0);
        $this->relation->save();
        System::clearRequestSession();
        System::clearCache();
    }

    /** A parent without children. */
    protected function newParent(): \Exceedone\Exment\Model\CustomValue
    {
        $parent = $this->parent->getValueModel();
        $parent->setValue(['text' => 'one child ' . uniqid()]);
        $parent->saveOrFail();
        return $parent;
    }

    protected function newChild(\Exceedone\Exment\Model\CustomValue $parent): \Exceedone\Exment\Model\CustomValue
    {
        $child = $this->child->getValueModel();
        $child->parent_id = $parent->id;
        $child->parent_type = $this->parent->table_name;
        $child->setValue(['index_text' => 'child ' . uniqid()]);
        $child->saveOrFail();
        return $child;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<int, string> the errors on parent_id of a new child of this parent
     */
    protected function newChildErrors(\Exceedone\Exment\Model\CustomValue $parent, array $options = []): array
    {
        $validator = $this->child->validateValue([
            'parent_id' => $parent->id,
            'parent_type' => $this->parent->table_name,
            'value' => ['text' => 'next'],
        ], null, array_merge(['systemColumn' => true, 'column_name_prefix' => 'value.', 'asApi' => true, 'checkCustomValueExists' => false], $options));
        // the errors of Exment's own checks are appended: getMessages() has them (errors() does not)
        $validator->fails();
        return array_values((array) array_get($validator->getMessages(), 'parent_id', []));
    }

    public function testOffASecondChildIsAllowed(): void
    {
        $this->setOneChild(false);
        $parent = $this->newParent();
        $this->newChild($parent);
        $this->assertSame([], $this->newChildErrors($parent));
        $this->assertSame([], OneChild::rowsErrors($this->relation, [['a'], ['b']], 'pivot'));
    }

    public function testOnTheFirstChildIsAllowedAndTheSecondIsRefused(): void
    {
        $parent = $this->newParent();
        $this->setOneChild(true);
        $this->assertTrue(OneChild::enabled($this->relation));

        // no child yet: allowed (the API, the import, the child's form)
        $this->assertSame([], $this->newChildErrors($parent));
        $first = $this->newChild($parent);

        // a second one: refused, with the name of the parent table
        $errors = $this->newChildErrors($parent);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString(strval($this->parent->table_view_name), strval(implode(' ', $errors)));

        // the form of the child (CustomValue::validateSaving)
        $second = $this->child->getValueModel();
        $result = $second->validateSaving(['parent_id' => $parent->id, 'parent_type' => $this->parent->table_name, 'value' => ['text' => 'x']]);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('parent_id', $result);

        // the child itself edited: allowed
        $this->assertTrue($first->validateSaving(['parent_id' => $parent->id, 'parent_type' => $this->parent->table_name, 'value' => ['text' => 'edited']]));

        // the child moved to another parent with no child: allowed
        $other = $this->newParent();
        $this->assertTrue($first->validateSaving(['parent_id' => $other->id, 'parent_type' => $this->parent->table_name, 'value' => ['text' => 'moved']]));

        // a row of the parent's form: counted there, not here
        $this->assertTrue($second->validateSaving(['parent_id' => $parent->id, 'parent_type' => $this->parent->table_name, 'value' => ['text' => 'x']], ['skipOneChild' => true]));

        // the deleted child does not count
        $first->delete();
        $this->assertSame([], $this->newChildErrors($parent));
    }

    public function testTwoRowsOfTheSameImportWithTheSameParent(): void
    {
        $parent = $this->newParent();
        $this->setOneChild(true);
        $errors = $this->newChildErrors($parent, ['uniqueCheckSiblings' => [['parent_id' => $parent->id, 'parent_type' => $this->parent->table_name, 'value' => ['text' => 'other row']]]]);
        $this->assertCount(1, $errors);
        // another parent in the other row: allowed
        $other = $this->newParent();
        $this->assertSame([], $this->newChildErrors($parent, ['uniqueCheckSiblings' => [['parent_id' => $other->id, 'value' => ['text' => 'other row']]]]));
    }

    /** The import itself (it gives the check an index of the rows, not the list): two rows of a parent, nothing is saved. */
    public function testAnImportWithTwoRowsOfTheSameParent(): void
    {
        [$one, $two, $three] = [$this->newParent(), $this->newParent(), $this->newParent()];
        $moved = $this->newChild($three);
        $type = $this->parent->table_name;
        $import = function (array $rows) use ($type) {
            System::clearRequestSession();
            $sheet = [['id', 'parent_id', 'parent_type', 'value.index_text', 'deleted_at'], ['ID', 'parent', 'type', 'text', 'deleted']];
            foreach ($rows as $i => [$id, $parent, $deleted]) {
                $sheet[] = [$id, $parent, $type, 'imported ' . uniqid() . $i, $deleted];
            }
            $result = (new CustomTableAction(['custom_table' => $this->child]))->import([$this->child->table_name => $sheet]);
            return is_array($result) ? '' : strval(json_decode(strval($result->getContent()), true)['errors']['import_error_message']['message']);
        };
        $children = fn ($parent) => $this->child->getValueModel()->query()->where('parent_id', $parent->id)->where('parent_type', $type)->count();

        $this->setOneChild(true);
        // (the IDs of an xlsx file are numbers, those of a csv file text)
        $error = $import([['', $one->id, ''], ['', $two->id, ''], ['', strval($one->id), '']]);
        $message = exmtrans('custom_relation.message.one_child_same_file', ['parent' => $this->parent->table_view_name, 'count' => 2, 'rows' => '1, 3']);
        $this->assertSame(2, substr_count($error, $message), $error);
        $this->assertSame([0, 0], [$children($one), $children($two)], 'nothing is saved');
        // an existing child moved to a parent that gets a new one in the same file
        $this->assertNotSame('', $import([[$moved->id, $one->id, ''], ['', $one->id, '']]));
        // a parent that has its child already
        $this->assertStringContainsString(exmtrans('custom_relation.message.one_child_taken', ['parent' => $this->parent->table_view_name]), $import([['', $three->id, '']]));

        $this->assertSame('', $import([['', $one->id, ''], ['', $two->id, ''], ['', '', ''], ['', '', '']]), 'one for each parent, and two without a parent');
        $this->assertSame([1, 1, 1], [$children($one), $children($two), $children($three)]);

        $this->setOneChild(false);
        $this->assertSame('', $import([['', $one->id, ''], ['', $one->id, '']]), 'the relation takes several children');
        $this->assertSame(3, $children($one));
    }

    public function testTheParentsFormTakesOneRow(): void
    {
        $this->setOneChild(true);
        $this->assertSame([], OneChild::rowsErrors($this->relation, [['value' => ['text' => 'a']]], 'children'));
        $errors = OneChild::rowsErrors($this->relation, [['value' => ['text' => 'a']], ['value' => ['text' => 'b']]], 'children');
        $this->assertArrayHasKey('children', $errors);
        $this->assertStringContainsString(strval($this->child->table_view_name), $errors['children'][0]);
    }

    public function testItCannotBeTurnedOnWhileAParentHasTwoChildren(): void
    {
        $parent = $this->newParent();
        $this->newChild($parent);
        $this->newChild($parent);
        $error = OneChild::settingError($this->parent, $this->child);
        $this->assertNotNull($error);

        // the settings page refuses it
        $response = $this->put(admin_url('relation/' . $this->parent->table_name . '/' . $this->relation->id), [
            'child_custom_table_id' => $this->child->id,
            'relation_type' => RelationType::ONE_TO_MANY,
            'options' => ['one_child' => 1],
        ]);
        $response->assertRedirect();
        System::clearRequestSession();
        /** @var CustomRelation $saved */
        $saved = CustomRelation::query()->where('id', $this->relation->id)->first();
        $this->assertFalse(boolval($saved->getOption('one_child')));
    }

    public function testTheParentsFormHidesTheButtonsAtOneRow(): void
    {
        $url = admin_url('data/' . $this->parent->table_name . '/create');
        // both styles of the block: a table (1) and blocks (0). Off first: the scripts of a page are
        // kept by admin-core for the rest of the process, so a page after one with the script has it too
        $this->setOneChild(false);
        foreach ([1, 0] as $style) {
            $this->prepareChildBlock($style);
            $html = strval($this->get($url)->assertStatus(200)->getContent());
            $this->assertStringContainsString($style ? 'has-many-table-' : 'has-many-', $html, 'the block is on the form');
            $this->assertStringNotContainsString('admin_hasmany_row_change.max_rows', $html);
        }
        $this->setOneChild(true);
        foreach ([1, 0] as $style) {
            $this->prepareChildBlock($style);
            $html = strval($this->get($url)->assertStatus(200)->getContent());
            $this->assertStringContainsString('admin_hasmany_row_change.max_rows', $html, 'style ' . $style);
            $this->assertStringContainsString($style ? "'#has-many-table-" : "'#has-many-", str_replace('"', "'", $html));
            $this->assertStringContainsString('toggle(shown < 1)', $html);
        }
    }

    public function testTheShowPageShowsTheChildAsOneRecord(): void
    {
        $this->prepareChildBlock(1);
        $this->setOneChild(true);
        $parent = $this->newParent();
        $url = admin_url('data/' . $this->parent->table_name . '/' . $parent->id);
        // no child: said so, with the button that makes one
        $html = strval($this->get($url)->assertStatus(200)->getContent());
        $this->assertStringContainsString('one-child-empty', $html);
        $this->assertStringContainsString('select_parent=' . $parent->id, $html);

        // a child: its values, not a list
        $child = $this->newChild($parent);
        $html = strval($this->get($url)->assertStatus(200)->getContent());
        $this->assertStringContainsString('one-child-values', $html);
        $this->assertStringContainsString(esc_html(strval($child->getValue('index_text'))), $html);
        $this->assertStringNotContainsString('one-child-empty', $html);

        // off: the list as before
        $this->setOneChild(false);
        $this->assertStringNotContainsString('one-child-values', strval($this->get($url)->assertStatus(200)->getContent()));
    }

    /** The form of the parent with a 1:n block of the child (1: a table, 0: blocks), available. */
    protected function prepareChildBlock(int $style): void
    {
        $form = $this->parent->getPriorityForm();
        $block = CustomFormBlock::where('custom_form_id', $form->id)
            ->where('form_block_type', FormBlockType::ONE_TO_MANY)
            ->where('form_block_target_table_id', $this->child->id)
            ->first();
        if (!isset($block)) {
            $block = CustomFormBlock::create([
                'custom_form_id' => $form->id,
                'form_block_view_name' => 'one-child-block',
                'form_block_type' => FormBlockType::ONE_TO_MANY,
                'form_block_target_table_id' => $this->child->id,
                'available' => 1,
            ]);
            CustomFormColumn::create([
                'custom_form_block_id' => $block->id,
                'form_column_type' => FormColumnType::COLUMN,
                'form_column_target_id' => CustomColumn::getEloquent('index_text', $this->child)->id,
                'row_no' => 1,
                'column_no' => 1,
                'order' => 1,
            ]);
        }
        $options = is_array($block->options) ? $block->options : [];
        $options['hasmany_type'] = $style;
        \DB::table('custom_form_blocks')->where('id', $block->id)->update(['options' => json_encode($options), 'available' => 1]);
        System::clearRequestSession();
        System::clearCache();
    }

    public function testTheSettingsPageHasTheSwitch(): void
    {
        $html = strval($this->get(admin_url('relation/' . $this->parent->table_name . '/' . $this->relation->id . '/edit'))->assertStatus(200)->getContent());
        $this->assertStringContainsString('one_child', $html);
        $this->assertStringContainsString(exmtrans('custom_relation.one_child'), $html);
    }
}
