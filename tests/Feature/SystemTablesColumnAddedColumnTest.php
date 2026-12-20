<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AccountInactivity;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A column added by an administrator to the users of a new 8.0 site (typed columns): the column gets its typed column,
 * the values saved on the users follow it, what reads it (the leaving date of AccountInactivity) finds them, and the
 * column deleted again takes its typed column and its values away. Not in a transaction: adding the column is an
 * ALTER TABLE of the typed table, which ends a transaction on MySQL / MariaDB, so the test removes what it made itself.
 * Skipped on a site whose users are JSON (php artisan exment:inittest --system-tables-column makes them typed).
 */
class SystemTablesColumnAddedColumnTest extends FeatureTestBase
{
    protected const COLUMN = 'systables_leave_date';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $user = CustomTable::getEloquent(SystemTableName::USER);
        if (!($user instanceof CustomTable) || !TableStorage::fresh($user)->readsPhysical()) {
            $this->markTestSkipped('the system tables are JSON: install the site with php artisan exment:inittest --system-tables-column');
        }
        // the typed column of a deleted column is dropped by a job: inside the call
        config(['queue.default' => 'sync']);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    public function testADateColumnAddedToTheUsers(): void
    {
        $userTable = CustomTable::getEloquent(SystemTableName::USER);
        $this->assertInstanceOf(CustomTable::class, $userTable);
        $db = getDBTableName($userTable);
        $login = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $baseUserId = intval($login->base_user_id);

        $column = CustomColumn::create([
            'custom_table_id' => $userTable->id,
            'column_name' => static::COLUMN,
            'column_view_name' => 'Leaving date (system tables in typed columns)',
            'column_type' => ColumnType::DATE,
            'options' => [],
        ]);
        System::clearCache();
        try {
            $column = CustomColumn::getEloquent(static::COLUMN, CustomTable::getEloquent(SystemTableName::USER));
            $this->assertInstanceOf(CustomColumn::class, $column);
            $pcol = PhysicalNaming::stagingColumn($column);
            $this->assertTrue(Schema::hasColumn($db, $pcol), 'the column of the users has its typed column');

            $yesterday = Carbon::yesterday()->toDateString();
            $user = getModelName(SystemTableName::USER)::findOrFail($baseUserId);
            $user->setValue(static::COLUMN, $yesterday);
            $user->save();

            $row = (array)DB::table($db)->where('id', $baseUserId)->first();
            $this->assertSame($yesterday, strval($row[$pcol]), 'the typed column follows the value saved');
            // the users with their JSON copy: the JSON has the value too (without the copy the typed column only)
            if (!\Exceedone\Exment\Services\Storage\ShadowlessQuery::appliesTo(CustomTable::getEloquent(SystemTableName::USER))) {
                $projection = Projection::of(CustomTable::getEloquent(SystemTableName::USER), Projection::decode($row['value']));
                $this->assertSame($yesterday, strval($projection->typed()[$pcol] ?? ''));
            }
            $this->assertArrayHasKey(static::COLUMN, AccountInactivity::dateColumns());
            $this->assertSame($yesterday, AccountInactivity::leavers(null, static::COLUMN)[$baseUserId] ?? null, 'the leaving date is found');
            $this->assertArrayNotHasKey($baseUserId, AccountInactivity::leavers(Carbon::yesterday(), static::COLUMN), 'the leaving day itself is not past');
        } finally {
            System::clearCache();
            $column = CustomColumn::getEloquent(static::COLUMN, CustomTable::getEloquent(SystemTableName::USER));
            if ($column instanceof CustomColumn) {
                $column->delete();
            }
            System::clearCache();
        }

        // the column and its values are gone
        $this->assertNull(CustomColumn::getEloquent(static::COLUMN, CustomTable::getEloquent(SystemTableName::USER)));
        $value = Projection::decode(DB::table($db)->where('id', $baseUserId)->value('value')) ?? [];
        $this->assertArrayNotHasKey(static::COLUMN, $value);
    }
}
