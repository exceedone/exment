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
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Services\ViewFilter\ViewFilterBase;
use Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The search value of a filter that compares it with the column ("=", "<>", "<", ">", "in"), on a table reading its
 * typed columns: a value of the type of the column (CellConverter) is compared with the typed column; a value that is
 * not one ('0' or 'x' for a time, '2026-02-30' for a date, 'abc' for a number, '') is compared as a JSON table
 * compares it, with the JSON key of the column. Before, the typed column was compared with the text and the database
 * cast it: on MariaDB a time "= '0'" found the rows of 00:00:00 (the JSON table none) and "<> '0'" lost them.
 *
 * The same rows go into a JSON table and a typed table; the filters must find the same rows. ISOLATED test database
 * only (DDL, not transactional): run by tests/Support/run-storage-tests.sh.
 */
class StorageTypedSearchValueTest extends ApiTestBase
{
    /** [t, t2, d, dt, n, m] of each row (t2: a time without the search index: its JSON key is value->t2) */
    private const ROWS = [
        ['00:00:00', '00:00:00', '2026-02-28', '2026-02-28 00:00:00', '0', '0'],
        ['12:34:00', '12:34:00', '2026-03-02', '2026-03-02 12:34:00', '5', '1.5'],
        ['23:59:59', '23:59:59', '2026-12-18', '2026-12-18 10:00:00', '-3', '-2.25'],
        [null, null, null, null, null, null],
    ];

    private const COLUMNS = ['t' => 0, 't2' => 1, 'd' => 2, 'dt' => 3, 'n' => 4, 'm' => 5];

    /** @var array<string, string> side => table name */
    private array $names = [];
    /** @var array<string, array<int, int>> side => id => row index */
    private array $rowOf = [];

    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.' . config('database.default'));
        $legacy = (int)$c['port'] === 3408 && $c['database'] === 'hyb_p1_test';
        if (!($legacy || IsolatedConversionExecutionProvider::guardsPass($this->app)) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only');
        }
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column']);
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::clearRequestSession();
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table, $name);
        return $table;
    }

    /** The JSON table and the typed table with the rows. */
    private function makeTables(): void
    {
        $suffix = substr(md5(uniqid('', true)), 0, 6);
        $columns = [
            ['t', ColumnType::TIME, ['index_enabled' => '1']],
            ['t2', ColumnType::TIME, []],
            ['d', ColumnType::DATE, ['index_enabled' => '1']],
            ['dt', ColumnType::DATETIME, ['index_enabled' => '1']],
            ['n', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['m', ColumnType::DECIMAL, ['index_enabled' => '1', 'decimal_digit' => '2']],
        ];
        foreach (['json' => StorageMode::JSON, 'physical' => StorageMode::PHYSICAL] as $side => $mode) {
            $name = "hyb_tsv_{$side[0]}_$suffix";
            (new TemplateImporter())->setStorageMode($mode)->import(['custom_tables' => [[
                'table_name' => $name,
                'table_view_name' => $name,
                'description' => '',
                'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
                'custom_columns' => array_map(function ($column) {
                    return ['column_name' => $column[0], 'column_view_name' => $column[0], 'column_type' => $column[1], 'options' => $column[2]];
                }, $columns),
            ]]]);
            $table = $this->fresh($name);
            $this->assertSame($mode === StorageMode::PHYSICAL, TableStorage::fromModel($table)->readsPhysical(), "$name reads its typed columns");
            $this->names[$side] = $name;
            $this->rowOf[$side] = [];
            foreach (self::ROWS as $k => $row) {
                $model = $table->getValueModel();
                foreach (self::COLUMNS as $column => $i) {
                    if (!is_null($row[$i])) {
                        $model->setValue($column, $row[$i]);
                    }
                }
                $model->save();
                $this->rowOf[$side][intval($model->id)] = $k;
            }
        }
    }

    /**
     * The rows a view with this filter gives (row indexes, ascending), and the SQL of its query.
     *
     * @return array{0: array<int, int>, 1: string}
     */
    private function filtered(string $side, string $column, int $condition, ?string $value): array
    {
        $table = $this->fresh($this->names[$side]);
        $view = CustomView::create(['custom_table_id' => $table->id, 'view_view_name' => 'tsv ' . substr(md5(uniqid('', true)), 0, 8),
            'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::DEFAULT]);
        $filter = new CustomViewFilter();
        $filter->custom_view_id = $view->id;
        $filter->view_column_type = ConditionType::COLUMN;
        $filter->view_column_table_id = $table->id;
        $target = CustomColumn::getEloquent($column, $table);
        $this->assertInstanceOf(CustomColumn::class, $target);
        $filter->view_column_target_id = $target->id;
        $filter->view_filter_condition = $condition;
        $filter->view_filter_condition_value_text = $value;
        $filter->save();

        $query = $this->fresh($table->table_name)->getValueQuery();
        /** @var CustomView $found */
        $found = CustomView::find($view->id);
        $found->filterModel($query);
        $sql = $query->toSql();
        $rows = array_map(function ($id) use ($side) {
            return $this->rowOf[$side][intval($id)];
        }, $query->pluck('id')->all());
        sort($rows);
        return [$rows, $sql];
    }

    /** Whether the typed table keeps no JSON copy (EXMENT_STORAGE_PHYSICAL_ONLY=1: the tables of a new site). */
    private function withoutCopy(): bool
    {
        return \Exceedone\Exment\Services\Storage\ShadowlessQuery::appliesTo($this->fresh($this->names['physical']));
    }

    private function typedColumn(string $column): string
    {
        $target = CustomColumn::getEloquent($column, $this->fresh($this->names['physical']));
        $this->assertInstanceOf(CustomColumn::class, $target);
        return PhysicalNaming::stagingColumn($target);
    }

    /**
     * Each [column, condition, value, the rows expected]: the JSON table finds them, the typed table must too.
     *
     * @return array<int, array{0: string, 1: int, 2: string, 3: array<int, int>, 4: bool}> the last: the typed column is read
     */
    private static function cases(): array
    {
        return [
            // a time: '0' and a text are no time (the typed column would read '0' as 00:00:00)
            ['t', FilterOption::EQ, '0', [], false],
            ['t', FilterOption::NE, '0', [0, 1, 2], false],
            ['t', FilterOption::EQ, 'not-in-the-rows', [], false],
            ['t', FilterOption::NE, 'not-in-the-rows', [0, 1, 2], false],
            ['t', FilterOption::EQ, '25:00:00', [], false],
            ['t', FilterOption::EQ, '', [], false],
            ['t', FilterOption::EQ, '00:00:00', [0], true],
            ['t', FilterOption::NE, '00:00:00', [1, 2], true],
            ['t2', FilterOption::EQ, '0', [], false],
            ['t2', FilterOption::NE, '0', [0, 1, 2], false],
            ['t2', FilterOption::EQ, '23:59:59', [2], true],
            // a date: a day that does not exist, a text, nothing
            ['d', FilterOption::EQ, '2026-02-30', [], false],
            ['d', FilterOption::NE, '2026-02-30', [0, 1, 2], false],
            ['d', FilterOption::EQ, 'x', [], false],
            ['d', FilterOption::EQ, '', [], false],
            ['d', FilterOption::NE, '', [0, 1, 2], false],
            ['d', FilterOption::EQ, '2026-03-02', [1], true],
            ['dt', FilterOption::EQ, '2026-02-30 10:00:00', [], false],
            ['dt', FilterOption::EQ, 'x', [], false],
            ['dt', FilterOption::NE, 'x', [0, 1, 2], false],
            ['dt', FilterOption::EQ, '2026-12-18 10:00:00', [2], true],
            // a number: a text is read as a JSON table reads it (the search value of an integer filter is its intval: 0)
            ['n', FilterOption::EQ, 'abc', [0], false],
            ['n', FilterOption::NE, 'abc', [1, 2], false],
            ['n', FilterOption::NUMBER_GT, 'abc', [1], false],
            ['n', FilterOption::NUMBER_LT, 'abc', [2], false],
            ['n', FilterOption::EQ, '5', [1], true],
            ['n', FilterOption::NUMBER_GTE, '0', [0, 1], true],
            ['m', FilterOption::EQ, 'abc', [0], false],
            ['m', FilterOption::NUMBER_GT, 'abc', [1], false],
            ['m', FilterOption::EQ, '1.5', [1], true],
            ['m', FilterOption::NUMBER_LTE, '-2.25', [2], true],
        ];
    }

    public function testAFilterFindsWhatTheJsonTableFinds(): void
    {
        $this->makeTables();
        $wrong = [];
        foreach (self::cases() as [$column, $condition, $value, $expected, $readsTyped]) {
            [$json] = $this->filtered('json', $column, $condition, $value);
            [$physical, $sql] = $this->filtered('physical', $column, $condition, $value);
            $label = "$column " . FilterOption::getFilterOptionText($condition) . " '$value'";
            if ($json !== $expected) {
                $wrong[] = "$label: the JSON table found " . json_encode($json) . ', expected ' . json_encode($expected);
            }
            if ($physical !== $json) {
                $wrong[] = "$label: the typed table found " . json_encode($physical) . ', the JSON table ' . json_encode($json);
            }
            // a table without the JSON copy has no other key: a value that does not fit is left out of the condition
            $typed = strpos($sql, $this->typedColumn($column)) !== false;
            if ($typed !== $readsTyped && !$this->withoutCopy()) {
                $wrong[] = "$label: " . ($readsTyped ? 'the typed column is not read' : 'the typed column is read') . ": $sql";
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    /**
     * A value of the type in another form is compared as the value of the type: "12:34" is the time 12:34:00 (a save
     * of "12:34" keeps "12:34:00" too). The JSON table compares the text and finds nothing.
     */
    public function testAValueOfTheTypeInAnotherFormIsReadAsTheType(): void
    {
        $this->makeTables();
        [$rows, $sql] = $this->filtered('physical', 't', FilterOption::EQ, '12:34');
        $this->assertSame([1], $rows, $sql);
        [$rows] = $this->filtered('physical', 't', FilterOption::NE, '12:34');
        $this->assertSame([0, 2], $rows);
    }

    /** "in" (the select of a user, an organization, a row of a table): the list read as the type, or as JSON. */
    public function testTheValuesOfAnInConditionAreConvertedTogether(): void
    {
        $this->makeTables();
        $table = $this->fresh($this->names['physical']);
        $n = CustomColumn::getEloquent('n', $table);
        $this->assertInstanceOf(CustomColumn::class, $n);
        $item = $n->column_item;

        $exists = ViewFilterBase::make(FilterOption::SELECT_EXISTS, $item);
        $this->assertNotNull($exists);
        $query = $table->getValueQuery();
        $this->applyFilter($exists, $query, ['5', '-3']);
        $this->assertStringContainsString($this->typedColumn('n'), $query->toSql());
        $this->assertSame([1, 2], $this->rowsOf($query));

        // one value is no number: the whole condition reads the JSON key
        $query = $table->getValueQuery();
        $this->applyFilter($exists, $query, ['5', 'x']);
        if (!$this->withoutCopy()) {
            $this->assertStringNotContainsString($this->typedColumn('n'), $query->toSql());
        }
    }

    /**
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>|\Illuminate\Database\Query\Builder $query
     * @return array<int, int>
     */
    private function rowsOf($query): array
    {
        $rows = array_map(function ($id) {
            return $this->rowOf['physical'][intval($id)];
        }, $query->pluck('id')->all());
        sort($rows);
        return $rows;
    }

    /**
     * The filter on the query of the table (an Eloquent builder, as the view gives it; setFilter() names the query builder).
     *
     * @param mixed $query
     * @param array<int, string> $values
     */
    private function applyFilter(ViewFilterBase $filter, $query, array $values): void
    {
        $filter->setFilter($query, $values);
    }
}
