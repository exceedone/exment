<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewSort;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Search\NumericIndexColumn;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalTableInitializer;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\ViewFilter\ViewFilterBase;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * Number columns (integer, decimal, currency) of a table reading its typed columns are sorted and compared as
 * numbers, as on a JSON table with its numeric index column (NumericIndexColumn::numberKey): the API (orderby,
 * query-column gt / gte / lt / lte / eq), the sort of a view (the list) and the range filters of a view.
 * Before, the API of a table reading its typed columns sorted and compared the text of the search index column
 * ('10' < '9': -100, -5, 0, 10, 10, 1000000, 2, ...; "num lt 10" gave 3 rows of 6).
 *
 * The same rows go into a JSON table and a table reading its typed columns; both must give the order of the
 * numbers. ISOLATED test database only (DDL, not transactional), like StoragePhysicalCreationTest.
 */
class StoragePhysicalNumberOrderTest extends ApiTestBase
{
    /** [num, dec, cur, day] of each row, in the order they are saved */
    private const ROWS = [
        [null, '0.25', '1000', '2024-03-01'],
        ['-100', '-1.5', '999.99', '2023-12-31'],
        ['-5', '10', '5000', null],
        ['0', '2.75', '12', '2024-01-02'],
        ['10', '100.5', '0', '2024-10-01'],
        ['10', '9.99', '-3', '2024-02-01'],
        ['1000000', '0', '100000', '2025-01-01'],
        ['2', '-0.001', '2500.5', '2024-01-10'],
        ['3', '3', '1000', '2024-01-09'],
        ['500', '1000.125', '7', '2022-05-05'],
        ['7', '7.5', '999', '2024-12-31'],
        ['999', null, null, '2024-01-01'],
        // the form PHP writes a small float in (the API stored it): 0.00000001, not "no value"
        ['1', '1.0E-8', '1.0E-8', '2024-06-06'],
    ];

    private const COLUMNS = ['num' => 0, 'dec' => 1, 'cur' => 2, 'day' => 3];

    /** @var array<string, array<int, int>> table name => row index => id */
    private $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.' . config('database.default'));
        $legacy = (int)$c['port'] === 3408 && $c['database'] === 'hyb_p1_test';
        if (!($legacy || \Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider::guardsPass($this->app)) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only');
        }
        $this->app->instance(ConversionAvailability::class, new class () implements ConversionAvailability {
            public function isAvailable(): bool
            {
                return true;
            }

            public function missing(): array
            {
                return [];
            }
        });
        config(['queue.default' => 'sync']);
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    // ------------------------------------------------------------------ fixture

    /**
     * A table with num (integer), dec (decimal), cur (currency), day (date), all with the search index, and the rows.
     */
    private function makeNumberTable(string $name, bool $physical): CustomTable
    {
        CustomTable::create([
            'table_name' => $name,
            'table_view_name' => $name,
            'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
        ]);
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $table->createTable();
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $class */
        $class = ltrim(getModelName($table, true), '\\');
        \Illuminate\Database\Eloquent\Relations\Relation::morphMap([$name => $class]);
        if ($physical) {
            app(PhysicalTableInitializer::class)->initialize($table, 1);
        }
        foreach ([
            ['num', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['dec', ColumnType::DECIMAL, ['index_enabled' => '1']],
            ['cur', ColumnType::CURRENCY, ['index_enabled' => '1', 'currency_symbol' => 'USD']],
            // a decimal with "decimal digits": the value is cut to the digits when it is saved (floorDigit)
            ['dig', ColumnType::DECIMAL, ['index_enabled' => '1', 'decimal_digit' => '2']],
            ['day', ColumnType::DATE, ['index_enabled' => '1']],
        ] as [$column, $type, $options]) {
            CustomColumn::create([
                'custom_table_id' => $table->id,
                'column_name' => $column,
                'column_view_name' => $column,
                'column_type' => $type,
                'options' => $options,
            ]);
        }
        $table = $this->freshTable($name);
        $this->assertSame($physical, TableStorage::fromModel($table)->readsPhysical(), $name);

        $this->ids[$name] = [];
        foreach (self::ROWS as $k => $row) {
            $model = $table->getValueModel();
            foreach (self::COLUMNS as $column => $i) {
                if ($row[$i] !== null) {
                    $model->setValue($column, $row[$i]);
                }
            }
            if ($k === 12) {
                $model->setValue('dig', '1.0E-8');
            }
            $model->save();
            $this->ids[$name][$k] = (int)$model->id;
        }
        return $table;
    }

    private function freshTable(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertNotNull($table, $name);
        return $table;
    }

    /** @return array{0: CustomTable, 1: CustomTable} the JSON table and the table reading its typed columns */
    private function makeBothTables(): array
    {
        $suffix = substr(md5(uniqid('', true)), 0, 6);
        $json = $this->makeNumberTable('hyb_nsj_' . $suffix, false);
        $physical = $this->makeNumberTable('hyb_nsp_' . $suffix, true);
        return [$this->freshTable($json->table_name), $this->freshTable($physical->table_name)];
    }

    private function columnOf(CustomTable $table, string $name): CustomColumn
    {
        $column = CustomColumn::getEloquent($name, $table);
        $this->assertInstanceOf(CustomColumn::class, $column, $table->table_name . '.' . $name);
        return $column;
    }

    /** Whether the JSON table sorts its numbers as numbers (its numeric index column is there). */
    private function jsonSortsNumbers(CustomTable $json): bool
    {
        return NumericIndexColumn::readableName($this->columnOf($json, 'num')) !== null;
    }

    /** The value of a row as a number to compare (null: no value). */
    private static function numberOf(?string $value): ?float
    {
        return $value === null ? null : floatval($value);
    }

    /**
     * The row indexes in the order of the numbers (no value first ascending, last descending), the same value
     * in the order of the rows in the same direction (the API orders by id in the same direction).
     *
     * @return array<int, int>
     */
    private function expectedOrder(string $column, string $direction): array
    {
        $i = self::COLUMNS[$column];
        $keys = array_keys(self::ROWS);
        usort($keys, function ($a, $b) use ($i, $column) {
            $va = self::ROWS[$a][$i];
            $vb = self::ROWS[$b][$i];
            if ($va === null || $vb === null) {
                $c = ($va === null ? 0 : 1) <=> ($vb === null ? 0 : 1);
            } elseif ($column === 'day') {
                $c = strcmp($va, $vb);
            } else {
                $c = self::numberOf($va) <=> self::numberOf($vb);
            }
            return $c !== 0 ? $c : $a <=> $b;
        });
        return $direction === 'desc' ? array_reverse($keys) : $keys;
    }

    /**
     * The row indexes whose value passes "<column> <mark> <bound>" as numbers (<, <=, >, >=), ascending.
     *
     * @return array<int, int>
     */
    private function expectedMatches(string $column, string $mark, string $bound): array
    {
        $i = self::COLUMNS[$column];
        $out = [];
        foreach (self::ROWS as $k => $row) {
            $v = self::numberOf($row[$i]);
            if ($v === null) {
                continue;
            }
            $b = floatval($bound);
            switch ($mark) {
                case '<':
                    $pass = $v < $b;
                    break;
                case '<=':
                    $pass = $v <= $b;
                    break;
                case '>':
                    $pass = $v > $b;
                    break;
                default:
                    $pass = $v >= $b;
            }
            if ($pass) {
                $out[] = $k;
            }
        }
        return $out;
    }

    /**
     * Ids of the answer to row indexes.
     *
     * @param array<int, int> $ids
     * @return array<int, int>
     */
    private function rowIndexes(CustomTable $table, array $ids): array
    {
        $flip = array_flip($this->ids[$table->table_name]);
        return array_map(function ($id) use ($flip, $table) {
            $this->assertArrayHasKey($id, $flip, $table->table_name . ": id $id");
            return $flip[$id];
        }, $ids);
    }

    /** @return array<int, int> the row indexes in the order of the answer of the API */
    private function apiRowIndexes(CustomTable $table, string $path, string $query): array
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $url = $path === '' ? exment_api_urls('api', 'data', $table->table_name) : exment_api_urls('api', 'data', $table->table_name, $path);
        $response = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->get($url . '?count=100&' . $query)
            ->assertStatus(200);
        $json = json_decode(strval($response->baseResponse->getContent()), true);
        $ids = array_map(function ($row) {
            return intval(data_get($row, 'id'));
        }, (array)data_get($json, 'data', []));
        return $this->rowIndexes($table, $ids);
    }

    // ------------------------------------------------------------------ the API

    public function testTheApiOrdersNumbersAsNumbers(): void
    {
        [$json, $physical] = $this->makeBothTables();
        foreach (['num', 'dec', 'cur', 'day'] as $column) {
            foreach (['asc', 'desc'] as $direction) {
                $expected = $this->expectedOrder($column, $direction);
                $query = 'orderby=' . rawurlencode("$column $direction");
                $this->assertSame($expected, $this->apiRowIndexes($physical, '', $query), "physical: $column $direction");
                if ($column === 'day' || $this->jsonSortsNumbers($json)) {
                    $this->assertSame($expected, $this->apiRowIndexes($json, '', $query), "json: $column $direction");
                }
            }
        }
        // 207's case: the numbers in the order of the numbers, not of the text
        $nums = array_map(function ($k) {
            return self::ROWS[$k][0];
        }, $this->apiRowIndexes($physical, '', 'orderby=num'));
        $this->assertSame([null, '-100', '-5', '0', '1', '2', '3', '7', '10', '10', '500', '999', '1000000'], $nums);
    }

    public function testTheApiQueryColumnComparesNumbersAsNumbers(): void
    {
        [$json, $physical] = $this->makeBothTables();
        $marks = ['lt' => '<', 'lte' => '<=', 'gt' => '>', 'gte' => '>='];
        $bounds = ['num' => ['10', '-5', '0', '999'], 'dec' => ['0', '2.75', '10', '-1.5'], 'cur' => ['1000', '0', '999.99', '12']];
        foreach ($bounds as $column => $values) {
            foreach ($marks as $op => $mark) {
                foreach ($values as $bound) {
                    $expected = $this->expectedMatches($column, $mark, $bound);
                    $query = 'orderby=id&q=' . rawurlencode("$column $op $bound");
                    $this->assertSame($expected, $this->apiRowIndexes($physical, 'query-column', $query), "physical: $column $op $bound");
                    if ($this->jsonSortsNumbers($json)) {
                        $this->assertSame($expected, $this->apiRowIndexes($json, 'query-column', $query), "json: $column $op $bound");
                    }
                }
            }
        }
        // 207's case: 6 rows, not 3
        $this->assertSame([1, 2, 3, 7, 8, 10, 12], $this->apiRowIndexes($physical, 'query-column', 'orderby=id&q=' . rawurlencode('num lt 10')));
        // eq stays on the text of the search index column, on both tables
        foreach (['num eq 10' => [4, 5], 'dec eq 3' => [8], 'cur eq 1000' => [0, 8]] as $q => $expected) {
            $this->assertSame($expected, $this->apiRowIndexes($physical, 'query-column', 'orderby=id&q=' . rawurlencode($q)), "physical: $q");
            $this->assertSame($expected, $this->apiRowIndexes($json, 'query-column', 'orderby=id&q=' . rawurlencode($q)), "json: $q");
        }
    }

    // ------------------------------------------------------------------ the list (the sort of a view) and the filters of a view

    public function testTheSortOfAViewOrdersNumbersAsNumbers(): void
    {
        [$json, $physical] = $this->makeBothTables();
        foreach (['num', 'dec', 'cur'] as $column) {
            foreach ([1 => 'asc', -1 => 'desc'] as $sort => $direction) {
                $expectedValues = array_map(function ($k) use ($column) {
                    return self::numberOf(self::ROWS[$k][self::COLUMNS[$column]]);
                }, $this->expectedOrder($column, $direction));
                foreach (['json' => $json, 'physical' => $physical] as $label => $table) {
                    $rows = $this->rowIndexes($table, $this->viewSortedIds($table, $column, $sort));
                    $values = array_map(function ($k) use ($column) {
                        return self::numberOf(self::ROWS[$k][self::COLUMNS[$column]]);
                    }, $rows);
                    $this->assertSame($expectedValues, $values, "$label: view sort $column $direction");
                }
            }
            // the typed column itself on the table reading them (no CAST, no text)
            $sql = $this->columnOf($physical, $column)->column_item->getSortWrapTableColumn();
            $this->assertStringContainsString(PhysicalNaming::stagingColumn($this->columnOf($physical, $column)), $sql, $column);
            $this->assertStringNotContainsStringIgnoringCase('cast(', $sql, $column);
        }
    }

    /** @return array<int, int> ids in the order of a view sorted by one column */
    private function viewSortedIds(CustomTable $table, string $column, int $sort): array
    {
        $view = CustomView::create(['custom_table_id' => $table->id, 'view_view_name' => "sort $column $sort",
            'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::DEFAULT]);
        $viewSort = new CustomViewSort();
        $viewSort->custom_view_id = $view->id;
        $viewSort->view_column_type = ConditionType::COLUMN;
        $viewSort->view_column_table_id = $table->id;
        $viewSort->view_column_target_id = $this->columnOf($table, $column)->id;
        $viewSort->sort = $sort;
        $viewSort->priority = 1;
        $viewSort->save();

        $table = $this->freshTable($table->table_name);
        $query = $table->getValueQuery();
        /** @var CustomView $fresh */
        $fresh = CustomView::query()->findOrFail($view->id);
        $fresh->filterSortModel($query);
        return array_map('intval', $query->pluck('id')->all());
    }

    public function testTheRangeFiltersOfAViewCompareNumbersAsNumbers(): void
    {
        [$json, $physical] = $this->makeBothTables();
        $marks = [FilterOption::NUMBER_GT => '>', FilterOption::NUMBER_GTE => '>=', FilterOption::NUMBER_LT => '<', FilterOption::NUMBER_LTE => '<='];
        $bounds = ['num' => ['10', '-5', '0'], 'dec' => ['0', '2.75', '10'], 'cur' => ['1000', '0', '999.99']];
        foreach ($bounds as $column => $values) {
            foreach ($marks as $option => $mark) {
                foreach ($values as $bound) {
                    $expected = $this->expectedMatches($column, $mark, $bound);
                    foreach (['json' => $json, 'physical' => $physical] as $label => $table) {
                        $item = $this->columnOf($table, $column)->column_item;
                        $query = getModelName($table)::query()->withoutGlobalScopes();
                        $filter = ViewFilterBase::make($option, $item);
                        $this->assertNotNull($filter, strval($option));
                        $filter->setFilter($query, $bound);
                        $ids = array_map('intval', $query->orderBy('id')->pluck('id')->all());
                        $this->assertSame($expected, $this->rowIndexes($table, $ids), "$label: $column $mark $bound");
                    }
                }
            }
        }
        // the small decimal of the exponent form is a number on both: "dec >= 0" and "dec > 0" have it
        $this->assertContains(12, $this->expectedMatches('dec', '>', '0'));
    }

    /**
     * The typed column holds the number of "1.0E-8" (it held NULL); the value is saved as its digits ("0.00000001"). A
     * decimal with "decimal digits" cuts it to 0 (it became 1).
     */
    public function testTheExponentFormIsStoredAsTheNumber(): void
    {
        [$json, $physical] = $this->makeBothTables();
        $row = (array)DB::table(getDBTableName($physical))->where('id', $this->ids[$physical->table_name][12])->first();
        foreach (['dec', 'cur'] as $column) {
            $pcol = PhysicalNaming::stagingColumn($this->columnOf($physical, $column));
            $this->assertNotNull($row[$pcol], $column);
            $this->assertEqualsWithDelta(1.0E-8, floatval($row[$pcol]), 1.0E-12, $column);
        }
        $original = json_decode(strval($row[PhysicalNaming::VALUE_ORIGINAL] ?: '[]'), true);
        // given as "1.0E-8", it is saved as its digits (Decimal::saving, DecimalText): the typed column gives it back
        // as it is, so value_original has no entry for it
        $this->assertNull(data_get($original, 'dec'));
        $this->assertSame('0.00000001', data_get(json_decode(strval($row['value']), true), 'dec'));
        // with "decimal digits" (2): cut to 0, as 0.001 is, on both tables. It was cut as the text "1.0E" and saved as 1.
        foreach ([$json, $physical] as $table) {
            $saved = $table->getValueModel($this->ids[$table->table_name][12]);
            $this->assertNotNull($saved, $table->table_name);
            $this->assertEquals(0, floatval($saved->getValue('dig')), $table->table_name . ': ' . strval($saved->getValue('dig')));
        }
        $pcol = PhysicalNaming::stagingColumn($this->columnOf($physical, 'dig'));
        $this->assertEquals(0, floatval($row[$pcol]));
    }
}
