<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FeaturePacks;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The blocks of lines of the bundled packs become a table in the forms of a site that installed
 * a pack before its template had them so (FeaturePacks::lineBlocksAsTables, run by a migration of
 * 7.3.4). Only a block whose "table form" was never set; the column of the order when the table
 * has it. Everything a test writes is rolled back.
 */
class PackLineBlocksAsTablesTest extends UnitTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        // the form of a table is chosen for the user logged in
        $this->be(\Exceedone\Exment\Model\LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    /**
     * A block of the lines of child_table in the form of parent_table, with these options.
     *
     * @param array<string, mixed>|null $options
     */
    protected function block(?array $options): CustomFormBlock
    {
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $form = $parent->getPriorityForm();
        $block = CustomFormBlock::query()->where('custom_form_id', $form->id)->where('form_block_type', FormBlockType::ONE_TO_MANY)->where('form_block_target_table_id', $child->id)->first();
        if (!isset($block)) {
            $block = new CustomFormBlock();
            $block->custom_form_id = $form->id;
            $block->form_block_type = FormBlockType::ONE_TO_MANY;
            $block->form_block_target_table_id = $child->id;
            $block->available = 1;
        }
        $block->options = $options;
        $block->save();
        return $block;
    }

    /**
     * @return string[]
     */
    protected function makeTable(?string $sortColumn): array
    {
        $method = new \ReflectionMethod(FeaturePacks::class, 'lineBlockAsTable');
        $method->setAccessible(true);
        $result = $method->invoke(null, TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE, $sortColumn);
        return is_array($result) ? $result : [];
    }

    public function testABlockNeverSetBecomesATableOnce(): void
    {
        $block = $this->block(null);
        $this->assertCount(1, $this->makeTable('index_text'));
        $block->refresh();
        $this->assertSame('1', strval(array_get($block->options, 'hasmany_type')));
        $this->assertSame('index_text', array_get($block->options, 'sort_column'), 'the column of the order, the table has it');
        // the second time: nothing (it is set now)
        $this->assertSame([], $this->makeTable('index_text'));
    }

    public function testABlockSetByAPersonStays(): void
    {
        $block = $this->block(['hasmany_type' => '0']);
        $this->assertSame([], $this->makeTable(null));
        $block->refresh();
        $this->assertSame('0', strval(array_get($block->options, 'hasmany_type')));
    }

    public function testAColumnOfTheOrderTheTableDoesNotHaveIsNotSet(): void
    {
        $block = $this->block(['other' => 'kept']);
        $this->assertCount(1, $this->makeTable('no_such_column'));
        $block->refresh();
        $this->assertSame('1', strval(array_get($block->options, 'hasmany_type')));
        $this->assertNull(array_get($block->options, 'sort_column'));
        $this->assertSame('kept', array_get($block->options, 'other'), 'the other options stay');
    }

    public function testTheTablesOfAPackNotInstalledAreNotThere(): void
    {
        // the test site has none of the tables of the packs: nothing is changed, nothing fails
        foreach (['sales_order', 'request_expense', 'asset_stocktake', 'hr_procedure'] as $name) {
            if (CustomTable::getEloquent($name) !== null) {
                $this->markTestSkipped("the test site has $name");
            }
        }
        $this->assertSame([], FeaturePacks::lineBlocksAsTables());
    }
}
