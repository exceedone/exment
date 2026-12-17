<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The list of a child table asks each row for its parent twice: CustomValue::enableEdit() reads
 * it (kept for the request), then the row actions read it again without the scopes
 * (getParentValue(null, true), DefaultGrid::manageRowAction()). The second read was a query per
 * row; the parent kept for the request is the same row and is used. A parent that is not kept
 * is read as before.
 */
class ParentValueReuseTest extends UnitTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        System::clearRequestSession();
        parent::tearDown();
    }

    /**
     * @return array<int, CustomValue>
     */
    protected function children(): array
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $this->assertNotNull($table);
        $children = [];
        foreach ($table->getValueModel()::query()->whereNotNull('parent_id')->take(20)->get() as $child) {
            if ($child instanceof CustomValue) {
                $children[] = $child;
            }
        }
        $this->assertGreaterThan(1, count($children), 'the test data has child rows with a parent');
        return $children;
    }

    public function testTheParentKeptForTheRequestIsNotReadAgain(): void
    {
        $children = $this->children();
        // as enableEdit() does for each row first
        foreach ($children as $child) {
            $this->assertNotNull($child->getParentValue());
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $parents = [];
        foreach ($children as $child) {
            $parents[$child->id] = $child->getParentValue(null, true);
        }
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, $queries, count($queries) . ' queries for ' . count($children) . ' rows');

        // the same rows as a read without the scopes
        foreach ($children as $child) {
            $read = CustomTable::getEloquent($child->parent_type)->getValueModel()->withoutGlobalScopes()->find($child->parent_id);
            $this->assertInstanceOf(CustomValue::class, $read);
            $this->assertNotNull($parents[$child->id]);
            $this->assertSame($read->id, $parents[$child->id]->id);
            $this->assertEquals($read->getAttributes(), $parents[$child->id]->getAttributes());
        }
    }

    public function testAParentNotKeptIsReadAsBefore(): void
    {
        $child = $this->children()[0];
        System::clearRequestSession();

        $parent = $child->getParentValue(null, true);
        $this->assertNotNull($parent);
        $this->assertSame(intval($child->parent_id), intval($parent->id));
    }

    public function testAParentInTheTrashIsStillFound(): void
    {
        $child = $this->children()[0];
        $parent_table = CustomTable::getEloquent($child->parent_type);
        DB::beginTransaction();
        try {
            DB::table(getDBTableName($parent_table))->where('id', $child->parent_id)->update(['deleted_at' => now()]);
            System::clearRequestSession();
            // the scoped read keeps null for the parent in the trash
            $this->assertNull($child->getParentValue());

            $parent = $child->getParentValue(null, true);
            $this->assertNotNull($parent, 'found without the scopes, as before');
            $this->assertTrue($parent->trashed());
        } finally {
            DB::rollBack();
            System::clearRequestSession();
        }
    }
}
