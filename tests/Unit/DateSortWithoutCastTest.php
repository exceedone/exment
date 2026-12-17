<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * A date / datetime / time column with the search index is sorted by its index column itself,
 * without CAST (ColumnItems\CustomColumns\Date::getSortWrapTableColumn()), so the index of the
 * column is used.
 *
 * - the SQL of the sort has no CAST (it has with `exment.sort_date_cast`, and an integer column keeps it)
 * - the rows come in the same order as with the CAST, both directions, with no value (NULL),
 *   the same value twice, and the smallest / largest values
 * - a value written without a save as an empty text stays with the rows that have no value:
 *   before every date ascending, after every date descending (among those rows the order is no
 *   longer by id alone)
 *
 * The rows a test makes are rolled back.
 */
class DateSortWithoutCastTest extends UnitTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST;

    /** column name => the type of the CAST of the sort before */
    protected const COLUMNS = ['date' => 'date', 'datetime' => 'datetime', 'time' => 'time'];

    /** the form the save writes, per column */
    protected const FORMS = [
        'date' => '/^\d{4}-\d{2}-\d{2}$/',
        'datetime' => '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
        'time' => '/^\d{2}:\d{2}:\d{2}$/',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        if (\Exment::isSqlServer()) {
            $this->markTestSkipped('SQL Server keeps the CAST (its computed column has no index).');
        }
    }

    protected function tearDown(): void
    {
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function table(): CustomTable
    {
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertNotNull($table);
        return $table;
    }

    protected function column(string $name): CustomColumn
    {
        $column = CustomColumn::getEloquent($name, $this->table());
        $this->assertNotNull($column, $name);
        $this->assertTrue(boolval($column->index_enabled), "$name has the search index");
        return $column;
    }

    /** The index column of the column, with its table, quoted. */
    protected function indexColumn(string $name): string
    {
        return \Exment::wrapColumn(getDBTableName($this->table()) . '.' . $this->column($name)->getIndexColumnName());
    }

    /**
     * Rows saved as the screens save them: the smallest and the largest values, the same
     * date and datetime twice, and rows with no value.
     *
     * @return array<int, int> the ids
     */
    protected function makeRows(): array
    {
        $rows = [
            ['date' => '1000-01-01', 'datetime' => '1001-01-01 00:00:00', 'time' => '00:00:00'],
            ['date' => '9999-12-31', 'datetime' => '9998-12-31 23:59:59', 'time' => '23:59:59'],
            ['date' => '2024-02-29', 'datetime' => '2024-02-29 09:05:07', 'time' => '09:05:07'],
            ['date' => '2024-02-29', 'datetime' => '2024-02-29 09:05:07', 'time' => '09:05:08'],
            ['date' => '2024-03-01', 'datetime' => '2024-02-29 10:00:00', 'time' => '10:00:00'],
            ['date' => '2023-12-31', 'datetime' => '2024-02-28 23:59:59', 'time' => '12:30:00'],
            [],
            [],
        ];
        $ids = [];
        foreach ($rows as $values) {
            $row = $this->table()->getValueModel();
            foreach ($values as $name => $value) {
                $row->setValue($name, $value);
            }
            $row->save();
            $ids[] = intval($row->id);
        }
        return $ids;
    }

    /**
     * @param string $sql
     * @return array<int, int> the ids the statement returns, in its order
     */
    protected function ids(string $sql): array
    {
        return array_map(function ($row) {
            return intval($row->id);
        }, DB::select($sql));
    }

    /** The table of the data, quoted. */
    protected function dbTable(): string
    {
        return \Exment::wrapTable(getDBTableName($this->table()));
    }

    /**
     * @return array<int, int> the ids of the rows of the table, sorted by the expression, then by id
     */
    protected function idsSortedBy(string $expression, string $direction): array
    {
        $direction = $direction === 'desc' ? 'desc' : 'asc';
        return $this->ids("select id from {$this->dbTable()} where deleted_at is null order by $expression $direction, id $direction");
    }

    public function testTheSortHasNoCast(): void
    {
        foreach (static::COLUMNS as $name => $type) {
            $sql = $this->column($name)->column_item->getSortWrapTableColumn();
            $this->assertStringNotContainsString(" AS $type)", $sql, $name);
            $this->assertSame($this->indexColumn($name), $sql, $name);
            $this->assertStringNotContainsStringIgnoringCase('cast(', $sql, $name);
        }
    }

    public function testTheSettingBringsTheCastBack(): void
    {
        config(['exment.sort_date_cast' => true]);
        foreach (static::COLUMNS as $name => $type) {
            $sql = $this->column($name)->column_item->getSortWrapTableColumn();
            $this->assertSame('CAST(' . $this->indexColumn($name) . " AS $type)", $sql, $name);
        }
    }

    public function testAnIntegerColumnKeepsItsCast(): void
    {
        // an integer column is sorted by its numeric index column where the table has it (NumericIndexColumnTest);
        // with the setting of the CAST it keeps the CAST
        config(['exment.sort_number_cast' => true]);
        $sql = $this->column('integer')->column_item->getSortWrapTableColumn();
        $this->assertStringStartsWith('CAST(', $sql);
    }

    public function testTheSaveWritesTheFixedForm(): void
    {
        $ids = $this->makeRows();
        foreach (static::FORMS as $name => $form) {
            $values = DB::table(getDBTableName($this->table()))->whereIn('id', $ids)
                ->pluck($this->column($name)->getIndexColumnName(), 'id')->all();
            $this->assertCount(count($ids), $values);
            $withValue = array_filter($values, function ($value) {
                return !is_null($value);
            });
            // 6 rows with a value, 2 with none (NULL: the save takes the key out of the JSON)
            $this->assertCount(6, $withValue, $name);
            foreach ($withValue as $value) {
                $this->assertMatchesRegularExpression($form, strval($value), $name);
            }
        }
    }

    public function testTheOrderIsTheOrderOfTheCast(): void
    {
        $ids = $this->makeRows();
        foreach (static::COLUMNS as $name => $type) {
            $column = $this->indexColumn($name);
            foreach (['asc', 'desc'] as $direction) {
                $before = $this->idsSortedBy("CAST($column AS $type)", $direction);
                $after = $this->idsSortedBy($this->column($name)->column_item->getSortWrapTableColumn(), $direction);
                $this->assertSame($before, $after, "$name $direction");
                $this->assertCount(0, array_diff($ids, $after), "$name $direction: the new rows are in the list");
            }
        }
    }

    public function testAnEmptyTextStaysWithTheRowsWithNoValue(): void
    {
        $ids = $this->makeRows();
        // not what a save writes: an empty text put straight into the JSON of one row that had a date
        $emptied = $ids[2];
        DB::update("update {$this->dbTable()} set `value` = JSON_SET(`value`, '$.date', '') where id = ?", [$emptied]);

        $column = $this->indexColumn('date');
        $this->assertSame([$emptied], $this->ids("select id from {$this->dbTable()} where id = " . intval($emptied) . " and $column = ''"));
        $dated = $this->ids("select id from {$this->dbTable()} where deleted_at is null and $column is not null and $column <> ''");
        $this->assertNotContains($emptied, $dated);

        foreach (['asc', 'desc'] as $direction) {
            $before = $this->idsSortedBy("CAST($column AS date)", $direction);
            $after = $this->idsSortedBy($column, $direction);
            // the rows with a date: the same order
            $keepDated = function (array $list) use ($dated) {
                return array_values(array_filter($list, function ($id) use ($dated) {
                    return in_array($id, $dated, true);
                }));
            };
            $this->assertSame($keepDated($before), $keepDated($after), $direction);
            // the rows without a date (NULL and the empty text): all before the dates ascending, all after descending
            $empties = count($after) - count($dated);
            $this->assertGreaterThanOrEqual(3, $empties);
            foreach ([$before, $after] as $list) {
                $block = $direction === 'asc' ? array_slice($list, 0, $empties) : array_slice($list, count($dated));
                $this->assertCount(0, array_intersect($block, $dated), $direction);
                $this->assertContains($emptied, $block, $direction);
            }
        }
    }
}
