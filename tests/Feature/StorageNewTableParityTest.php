<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\CustomViewSort;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\TestDefine;

/**
 * From 8.0 new tables are typed columns (ISS00064): the same data in a JSON table and in a new typed table gives the
 * same values, the same rows for the filters of a view and the same order (D-1 decimals, D-2 dates given as objects
 * or other text, D-3 empty values, D-6 Japanese text). Every difference is listed in one failure.
 * ISOLATED test database only (DDL, not transactional), like StorageNewTableModeCreationTest.
 */
class StorageNewTableParityTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.' . config('database.default'));
        $legacy = (int)$c['port'] === 3408 && $c['database'] === 'hyb_p1_test';
        if (!($legacy || \Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider::guardsPass($this->app)) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only');
        }
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        config(['queue.default' => 'sync']);
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::clearRequestSession();
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        return CustomTable::getEloquent($name);
    }

    private function createTable(string $name, string $mode): CustomTable
    {
        (new TemplateImporter())->setStorageMode($mode)->import(['custom_tables' => [[
            'table_name' => $name,
            'table_view_name' => $name,
            'description' => '',
            'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
            'custom_columns' => [
                ['column_name' => 'n', 'column_view_name' => 'n', 'column_type' => ColumnType::INTEGER, 'options' => ['index_enabled' => 1]],
                ['column_name' => 'd', 'column_view_name' => 'd', 'column_type' => ColumnType::DECIMAL, 'options' => ['decimal_digit' => 2]],
                ['column_name' => 'dt', 'column_view_name' => 'dt', 'column_type' => ColumnType::DATE, 'options' => []],
                ['column_name' => 't', 'column_view_name' => 't', 'column_type' => ColumnType::TEXT, 'options' => ['index_enabled' => 1]],
            ],
        ]]]);
        $table = $this->fresh($name);
        $this->assertSame($mode, TableStorage::fresh($table)->mode());
        return $table;
    }

    /**
     * The rows: the same in both tables (index => values).
     *
     * @return array<int, array<string, mixed>>
     */
    private function rows(): array
    {
        return [
            ['n' => '0', 'd' => '1.50', 'dt' => '2026-12-17', 't' => 'あ'],
            ['n' => '', 'd' => '', 'dt' => '', 't' => ''],
            ['n' => null, 'd' => null, 'dt' => null, 't' => null],
            ['n' => '-3', 'd' => '-0.5', 'dt' => '2026-02-28', 't' => 'ア'],
            ['n' => '5', 'd' => '0.123456789', 'dt' => new \Carbon\Carbon('2026-12-01 10:00:00'), 't' => 'ｱ'],
            // the largest a decimal column takes (Decimal::setValidates: 14 digits, here 12 + 2; a value beyond it is not
            // saved by the screens, the API or the import, and does not fit the typed column DECIMAL(22,8) either)
            ['n' => '2147483648', 'd' => '999999999999.99', 'dt' => '2026/12/18', 't' => 'A'],
            ['n' => 'abc', 'd' => 'x', 'dt' => '2026-02-30', 't' => 'a'],
            ['n' => '7', 'd' => '2', 'dt' => '2026-12-31 08:00:00', 't' => '亜'],
            ['n' => '-10', 'd' => '0', 'dt' => '2025-01-01', 't' => '１'],
        ];
    }

    /**
     * @return array<int, int> row index => id
     */
    private function fill(CustomTable $table): array
    {
        $ids = [];
        foreach ($this->rows() as $i => $row) {
            $model = $table->getValueModel();
            $model->setValue($row);
            $model->save();
            $ids[$i] = intval($model->id);
        }
        return $ids;
    }

    /**
     * The row indexes a view with this filter and this sort gives, in its order.
     *
     * @param array<int, int> $ids
     * @return array<int, int>
     */
    private function runView(CustomTable $table, array $ids, string $column, ?int $condition, ?string $text, int $sort): array
    {
        $view = CustomView::create(['custom_table_id' => $table->id, 'view_view_name' => 'parity ' . substr(md5(uniqid('', true)), 0, 8),
            'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::DEFAULT]);
        $target = CustomColumn::getEloquent($column, $table);
        if (!is_null($condition)) {
            $filter = new CustomViewFilter();
            $filter->custom_view_id = $view->id;
            $filter->view_column_type = ConditionType::COLUMN;
            $filter->view_column_table_id = $table->id;
            $filter->view_column_target_id = $target->id;
            $filter->view_filter_condition = $condition;
            $filter->view_filter_condition_value_text = $text;
            $filter->save();
        }
        $order = new CustomViewSort();
        $order->custom_view_id = $view->id;
        $order->view_column_type = ConditionType::COLUMN;
        $order->view_column_table_id = $table->id;
        $order->view_column_target_id = $target->id;
        $order->sort = $sort;
        $order->priority = 1;
        $order->save();
        System::clearCache();
        $query = $this->fresh($table->table_name)->getValueQuery();
        /** @var CustomView $found */
        $found = CustomView::find($view->id);
        $found->filterSortModel($query);
        $index = array_flip($ids);
        return array_map(function ($id) use ($index) {
            return $index[intval($id)] ?? -1;
        }, $query->pluck('id')->all());
    }

    public function testTheSameDataGivesTheSameValuesRowsAndOrder(): void
    {
        $suffix = substr(md5(uniqid('', true)), 0, 6);
        $json = $this->createTable('hyb_par_j_' . $suffix, StorageMode::JSON);
        $typed = $this->createTable('hyb_par_c_' . $suffix, StorageMode::PHYSICAL);
        $jsonIds = $this->fill($json);
        $typedIds = $this->fill($typed);
        $json = $this->fresh($json->table_name);
        $typed = $this->fresh($typed->table_name);

        $differences = [];

        // the values (the screen, the API, the plugins)
        foreach (array_keys($this->rows()) as $i) {
            /** @var CustomValue $a */
            $a = $json->getValueModel()->find($jsonIds[$i]);
            /** @var CustomValue $b */
            $b = $typed->getValueModel()->find($typedIds[$i]);
            foreach (['n', 'd', 'dt', 't'] as $column) {
                $va = json_encode(array_get((array)$a->value, $column));
                $vb = json_encode(array_get((array)$b->value, $column));
                if ($va !== $vb) {
                    $differences[] = "value row $i $column: json $va / typed $vb";
                }
                $ta = json_encode($a->getValue($column, true));
                $tb = json_encode($b->getValue($column, true));
                if ($ta !== $tb) {
                    $differences[] = "text row $i $column: json $ta / typed $tb";
                }
            }
        }

        // the free word search (the columns "search index" on: n and t)
        foreach (['あ', 'ア', 'A', 'a', '5', '0', '亜'] as $word) {
            $index = function (array $ids, $found) {
                $flip = array_flip($ids);
                $out = [];
                foreach ((is_iterable($found) ? $found : []) as $row) {
                    $out[] = $flip[intval($row instanceof CustomValue ? $row->id : 0)] ?? -1;
                }
                sort($out);
                return $out;
            };
            try {
                $a = $index($jsonIds, $this->fresh($json->table_name)->searchValue($word, ['maxCount' => 50]));
                $b = $index($typedIds, $this->fresh($typed->table_name)->searchValue($word, ['maxCount' => 50]));
                if ($a !== $b) {
                    $differences[] = "search '$word': json [" . implode(',', $a) . '] / typed [' . implode(',', $b) . ']';
                }
            } catch (\Throwable $ex) {
                $differences[] = "search '$word' failed: " . $ex->getMessage();
            }
        }

        // the filters of a view (with a sort, both directions)
        $cases = [
            ['n', FilterOption::NUMBER_GT, '0'],
            ['n', FilterOption::NUMBER_GT, '-5'],
            ['n', FilterOption::NUMBER_LT, '1'],
            ['n', FilterOption::EQ, '0'],
            ['n', FilterOption::NULL, null],
            ['n', FilterOption::NOT_NULL, null],
            ['d', FilterOption::NUMBER_GT, '0.12'],
            ['d', FilterOption::NUMBER_LTE, '0'],
            ['d', FilterOption::EQ, '1.5'],
            ['d', FilterOption::NULL, null],
            ['d', FilterOption::NOT_NULL, null],
            ['dt', FilterOption::DAY_ON, '2026-12-17'],
            ['dt', FilterOption::DAY_ON_OR_AFTER, '2026-12-01'],
            ['dt', FilterOption::DAY_ON_OR_BEFORE, '2026-03-01'],
            ['dt', FilterOption::DAY_NULL, null],
            ['dt', FilterOption::DAY_NOT_NULL, null],
            ['t', FilterOption::EQ, 'あ'],
            ['t', FilterOption::LIKE, 'a'],
            ['t', FilterOption::NULL, null],
            ['t', FilterOption::NOT_NULL, null],
            ['n', null, null],
            ['d', null, null],
            ['dt', null, null],
            ['t', null, null],
        ];
        foreach ($cases as [$column, $condition, $text]) {
            foreach ([1, -1] as $sort) {
                $label = $column . ' ' . ($condition ?? 'all') . ' ' . ($text ?? '') . ($sort === 1 ? ' asc' : ' desc');
                try {
                    $a = $this->runView($json, $jsonIds, $column, $condition, $text, $sort);
                } catch (\Throwable $ex) {
                    $differences[] = "$label: the JSON table failed: " . $ex->getMessage();
                    continue;
                }
                try {
                    $b = $this->runView($typed, $typedIds, $column, $condition, $text, $sort);
                } catch (\Throwable $ex) {
                    $differences[] = "$label: the typed table failed: " . $ex->getMessage();
                    continue;
                }
                // the same rows; in the same order of the values (rows with the same value may come in any order)
                $sa = $a;
                $sb = $b;
                sort($sa);
                sort($sb);
                if ($sa !== $sb) {
                    $differences[] = "$label rows: json [" . implode(',', $a) . '] / typed [' . implode(',', $b) . ']';
                    continue;
                }
                $rows = $this->rows();
                $valuesOf = function (array $order) use ($rows, $column) {
                    return array_map(function ($i) use ($rows, $column) {
                        $v = $rows[$i][$column] ?? null;
                        // an integer as a save writes it ('' and 'abc' are 0): rows with the same number may come in any order
                        if ($column === 'n' && !is_null($v)) {
                            $v = strval(intval($v));
                        }
                        // empty and null are both empty: they may come in any order between them
                        // a text compares as its search index column (utf8mb4_general_ci): 'A' and 'a' are the same value, and
                        // rows with the same value may come in any order
                        return $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : (is_null($v) || $v === '' ? '(empty)' : ($column === 't' ? mb_strtolower(strval($v)) : strval($v)));
                    }, $order);
                };
                if ($valuesOf($a) !== $valuesOf($b)) {
                    $differences[] = "$label order: json [" . implode(',', $a) . '] / typed [' . implode(',', $b) . ']';
                }
            }
        }

        $this->assertSame([], $differences, "JSON and typed tables differ:\n" . implode("\n", $differences));
    }
}
