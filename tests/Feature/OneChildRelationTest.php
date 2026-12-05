<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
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
        $child->setValue(['text' => 'child ' . uniqid()]);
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

    public function testTheSettingsPageHasTheSwitch(): void
    {
        $html = strval($this->get(admin_url('relation/' . $this->parent->table_name . '/' . $this->relation->id . '/edit'))->assertStatus(200)->getContent());
        $this->assertStringContainsString('one_child', $html);
        $this->assertStringContainsString(exmtrans('custom_relation.one_child'), $html);
    }
}
