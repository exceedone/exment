<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * A list shows the same user, or the same record of another table, in many cells. When the
 * login user cannot see it through the default scopes - a deleted user, an id that is gone -
 * each cell read the database again: getUserName() the user in the trash
 * (getValueModel($id, true) keeps only what the scopes find), the select box column whether
 * the id is there at all (hasCustomValueInDB()). They are read once for the request now; what
 * the cells show is the same.
 */
class DisplayMissingReferenceTest extends UnitTestBase
{
    protected const CELLS = 30;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        System::clearRequestSession();
        parent::tearDown();
    }

    /**
     * A user of the test data, put in the trash (straight in the table: no event).
     */
    protected function deletedUserId(): int
    {
        $login = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertNotNull($login);
        $id = intval($login->base_user_id);
        $table = CustomTable::getEloquent(SystemTableName::USER);
        DB::table(getDBTableName($table))->where('id', $id)->update(['deleted_at' => now()]);
        System::clearRequestSession();
        return $id;
    }

    /**
     * The first cell reads what the request needs once (the user, the table, the settings);
     * the queries counted are those of the other cells, one per cell or more before.
     *
     * @param \Closure $cell draws one cell
     * @return array{0: array<int, mixed>, 1: array<int, array<string, mixed>>} what the cells drew, the queries of the cells after the first
     */
    protected function drawCells(\Closure $cell): array
    {
        $drawn = [$cell()];
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            for ($i = 1; $i < static::CELLS; $i++) {
                $drawn[] = $cell();
            }
            return [$drawn, DB::getQueryLog()];
        } finally {
            DB::disableQueryLog();
        }
    }

    public function testADeletedUserIsReadOnceForTheCellsOfTheRequest(): void
    {
        $id = $this->deletedUserId();

        [$drawn, $queries] = $this->drawCells(function () use ($id) {
            return getUserName(strval($id), true, true);
        });

        $this->assertSame(array_fill(0, static::CELLS, exmtrans('common.trashed_user')), $drawn, 'every cell says the user is deleted');
        $this->assertLessThanOrEqual(1, count($queries), count($queries) . ' queries for ' . (static::CELLS - 1) . ' cells after the first');
    }

    public function testAnIdThatIsGoneIsAskedOnceForTheCellsOfTheRequest(): void
    {
        $id = intval(DB::table(getDBTableName(CustomTable::getEloquent(SystemTableName::USER)))->max('id')) + 1000;

        [$drawn, $queries] = $this->drawCells(function () use ($id) {
            return getUserName(strval($id));
        });

        $this->assertSame(array_fill(0, static::CELLS, null), $drawn);
        $this->assertLessThanOrEqual(1, count($queries), count($queries) . ' queries for ' . (static::CELLS - 1) . ' cells after the first');
    }

    public function testASelectBoxColumnOfADeletedUserIsAskedOnce(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->assertNotNull($table);
        $column = $table->custom_columns_cache->first(function ($custom_column) {
            return $custom_column->column_type == ColumnType::USER && !boolval($custom_column->getOption('multiple_enabled'));
        });
        $this->assertNotNull($column, 'the table has a column that selects a user');
        $id = $this->deletedUserId();

        $custom_value = $table->getValueModel();
        $custom_value->setValue($column->column_name, $id);
        $item = $column->column_item;

        [$drawn, $queries] = $this->drawCells(function () use ($item, $custom_value) {
            return strval($item->setCustomValue($custom_value)->html());
        });

        $this->assertCount(1, array_unique($drawn), 'every cell draws the same');
        $this->assertLessThanOrEqual(1, count($queries), count($queries) . ' queries for ' . (static::CELLS - 1) . ' cells after the first');
    }
}
