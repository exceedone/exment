<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\SummaryCondition;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Exceedone\Exment\Tests\Unit\CustomViewTrait;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Sums on the side of a several-choice reference: a summary of a table with numbers of its own and the numbers of the records
 * that refer to it with a column that takes several. Each record of the table has its own numbers once, however many
 * different lists it is in; the number of a record that refers to two of them is counted for both.
 */
class StorageSummarySeveralChoicesTest extends ApiTestBase
{
    use IsolatedStorageFixture;
    use TablesOfEveryStorage;
    use CustomViewTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    /**
     * Four records of 100, 200, 300 and 400, and records that refer to them: a list of the places in $lists for each, with
     * the amounts 1, 2, 4, ...
     *
     * @param array<int, array<int, int>> $lists
     * @return array{0: CustomTable, 1: CustomTable}
     */
    private function tables(string $kind, array $lists): array
    {
        $target = $this->makeTable($kind, 'hyb_smt_', [['title', ColumnType::TEXT, []], ['weight', ColumnType::INTEGER, []]]);
        $ids = [];
        foreach ([100, 200, 300, 400] as $weight) {
            $model = $target->getValueModel();
            $model->setValue(['title' => "name $weight", 'weight' => $weight])->save();
            $ids[] = strval($model->id);
        }
        $several = ['select_target_table_name' => $target->table_name, 'multiple_enabled' => '1'];
        $table = $this->makeTable($kind, 'hyb_smf_', [
            ['title', ColumnType::TEXT, []],
            ['amount', ColumnType::INTEGER, []],
            ['many', ColumnType::SELECT_TABLE, ['index_enabled' => '1'] + $several],
            ['plain', ColumnType::SELECT_TABLE, $several],
            ['people', ColumnType::USER, ['index_enabled' => '1', 'multiple_enabled' => '1']],
        ]);
        foreach ($lists as $i => $list) {
            $list = array_map(fn ($place) => $ids[$place], $list);
            $model = $table->getValueModel();
            $model->setValue(['title' => $i % 2 === 0 ? 'even' : 'odd', 'amount' => 2 ** $i, 'many' => $list, 'plain' => $list, 'people' => $i % 2 === 0 ? ['1', '2'] : ['1']])->save();
        }
        return [$this->fresh($target->table_name), $this->fresh($table->table_name)];
    }

    /**
     * @param array<int, array<string, mixed>> $columns
     * @param array<int, array<string, mixed>> $filters
     * @return array<string, array<int, float>> the columns grouped by => the own number, the sum, the count, the smallest, the largest
     */
    private function summary(CustomTable $target, CustomTable $table, string $name, string $own = 'weight', array $columns = [], array $filters = []): array
    {
        $of = ['reference_table' => $table->table_name, 'reference_column' => $name, 'is_refer' => true, 'column_name' => 'amount'];
        $columns = $columns ?: [['column_name' => 'title']];
        $data = $this->getCustomViewData([
            'target_table_name' => $target->table_name,
            'column_settings' => $columns,
            'filter_settings' => $filters,
            'summary_settings' => [
                ['column_name' => $own, 'summary_condition' => $own === 'weight' ? SummaryCondition::SUM : SummaryCondition::COUNT],
                $of + ['summary_condition' => SummaryCondition::SUM],
                $of + ['summary_condition' => SummaryCondition::COUNT],
                $of + ['summary_condition' => SummaryCondition::MIN],
                $of + ['summary_condition' => SummaryCondition::MAX],
            ],
        ], ViewKindType::AGGREGATE);
        $found = [];
        foreach ($data as $row) {
            $values = array_values(array_filter($row->getAttributes(), fn ($key) => str_starts_with(strval($key), 'ckey_'), ARRAY_FILTER_USE_KEY));
            $key = implode(' ', array_map('strval', array_splice($values, 0, count($columns))));
            $this->assertArrayNotHasKey($key, $found);
            $found[$key] = array_map('floatval', $values);
        }
        ksort($found);
        return $found;
    }

    #[DataProvider('kinds')]
    public function testARecordHasItsOwnNumbersOnce(string $kind): void
    {
        // the first is in three different lists, the second in three, the third in one, the fourth in none
        [$target, $table] = $this->tables($kind, [[0], [0, 1], [1], [1], [0, 1, 2]]);
        foreach (['many', 'plain'] as $name) {
            $this->assertSame([
                'name 100' => [100.0, 19.0, 3.0, 1.0, 16.0],
                'name 200' => [200.0, 30.0, 4.0, 2.0, 16.0],
                'name 300' => [300.0, 16.0, 1.0, 16.0, 16.0],
                'name 400' => [400.0, 0.0, 0.0, 0.0, 0.0],
            ], $this->summary($target, $table, $name), $name);
        }
    }

    /** twice in one list, also written in another way: once; what is no id: of no record; no list: none */
    #[DataProvider('kinds')]
    public function testARecordTwiceInOneList(string $kind): void
    {
        [$target, $table] = $this->tables($kind, [[0], [0], [0], [0], [0], [0]]);
        $db = getDBTableName($table);
        $first = intval(DB::table(getDBTableName($target))->min('id'));
        $second = $first + 1;
        $lists = [["$first", "$first"], ["$first", "0$first", "$first.0"], ["$first", "$second", "$first"], ['abc', "$second.5", '', '1\\"]'], [], null];
        foreach (DB::table($db)->orderBy('id')->pluck('value', 'id') as $id => $value) {
            $list = array_shift($lists);
            DB::table($db)->where('id', $id)->update(['value' => json_encode(['many' => $list, 'plain' => $list] + json_decode(strval($value), true))]);
        }
        foreach (['many', 'plain'] as $name) {
            $this->assertSame([
                'name 100' => [100.0, 7.0, 3.0, 1.0, 4.0],
                'name 200' => [200.0, 4.0, 1.0, 4.0, 4.0],
                'name 300' => [300.0, 0.0, 0.0, 0.0, 0.0],
                'name 400' => [400.0, 0.0, 0.0, 0.0, 0.0],
            ], $this->summary($target, $table, $name), $name);
        }
    }

    /** the filter by the records that refer to it, and grouped by a column of theirs too */
    #[DataProvider('kinds')]
    public function testAFilterAndAGroupOfTheOtherTable(string $kind): void
    {
        [$target, $table] = $this->tables($kind, [[0], [0, 1], [1], [1], [0, 1, 2]]);
        $of = ['reference_table' => $table->table_name, 'reference_column' => 'many', 'is_refer' => true];
        $this->assertSame([
            'name 100' => [100.0, 18.0, 2.0, 2.0, 16.0],
            'name 200' => [200.0, 30.0, 4.0, 2.0, 16.0],
            'name 300' => [300.0, 16.0, 1.0, 16.0, 16.0],
            'name 400' => [400.0, 0.0, 0.0, 0.0, 0.0],
        ], $this->summary($target, $table, 'many', 'weight', [], [$of + ['column_name' => 'amount', 'filter_condition' => FilterOption::NUMBER_GT, 'filter_value_text' => '1']]));

        // only a filter by them: the own numbers once too
        $data = $this->getCustomViewData([
            'target_table_name' => $target->table_name,
            'column_settings' => [['column_name' => 'title']],
            'filter_settings' => [$of + ['column_name' => 'amount', 'filter_condition' => FilterOption::NUMBER_GT, 'filter_value_text' => '1']],
            'summary_settings' => [['column_name' => 'weight', 'summary_condition' => SummaryCondition::SUM]],
        ], ViewKindType::AGGREGATE);
        $own = $data->map(fn ($row) => array_sum(array_filter($row->getAttributes(), 'is_numeric')))->sort()->values()->all();
        $this->assertEquals([100, 200, 300, 400], $own);

        $this->assertSame([
            'name 100 even' => [100.0, 17.0, 2.0, 1.0, 16.0],
            'name 100 odd' => [100.0, 2.0, 1.0, 2.0, 2.0],
            'name 200 even' => [200.0, 20.0, 2.0, 4.0, 16.0],
            'name 200 odd' => [200.0, 10.0, 2.0, 2.0, 8.0],
            'name 300 even' => [300.0, 16.0, 1.0, 16.0, 16.0],
            'name 400 ' => [400.0, 0.0, 0.0, 0.0, 0.0],
        ], $this->summary($target, $table, 'many', 'weight', [['column_name' => 'title'], $of + ['column_name' => 'title']]));
    }

    /** a column of users that takes several */
    #[DataProvider('kinds')]
    public function testSeveralUsers(string $kind): void
    {
        [, $table] = $this->tables($kind, [[0], [0], [0]]);
        $users = CustomTable::getEloquent(SystemTableName::USER);
        $this->assertInstanceOf(CustomTable::class, $users);
        $found = array_filter($this->summary($users, $table, 'people', 'user_code', [['column_name' => 'user_code']]), fn ($values) => $values[1] > 0);
        // how many users have the code: one
        $expected = [
            strval($users->getValueModel(1)?->getValue('user_code')) => [1.0, 7.0, 3.0, 1.0, 4.0],
            strval($users->getValueModel(2)?->getValue('user_code')) => [1.0, 5.0, 2.0, 1.0, 4.0],
        ];
        ksort($expected);
        $this->assertSame($expected, $found);
    }
}
