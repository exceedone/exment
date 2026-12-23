<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\DashboardBoxType;
use Exceedone\Exment\Enums\SummaryCondition;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\DashboardBoxItems\ChartItem;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DashboardBox;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * The GROUP BY of a summary view on a table that reads physical (ISS00064 H-13): which column the
 * statement groups by. ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageGroupByColumnTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    /** @return array{0: CustomTable, 1: array<string, CustomColumn>} */
    private function convertedTable(): array
    {
        $table = $this->newTable('hyb_grp_' . substr(md5((string)microtime(true)), 0, 8), [
            ['label', ColumnType::TEXT, []],
            ['day', ColumnType::DATE, ['index_enabled' => '1']],
            ['status', ColumnType::SELECT, ['index_enabled' => '1', 'select_item' => "a\nb\nc"]],
            ['amount', ColumnType::INTEGER, []],
            ['qty', ColumnType::INTEGER, ['index_enabled' => '1']],
        ]);
        foreach ([['x', '2026-01-05', 'a', '10', '1'], ['y', '2026-01-20', 'b', '20', '2'], ['z', '2026-02-03', 'a', '30', '1']] as [$label, $day, $status, $amount, $qty]) {
            $m = $table->getValueModel();
            $m->setValue(['label' => $label, 'day' => $day, 'status' => $status, 'amount' => $amount, 'qty' => $qty])->save();
        }
        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($table->table_name);
        $columns = [];
        foreach (['label', 'day', 'status', 'amount', 'qty'] as $name) {
            $columns[$name] = CustomColumn::getEloquent($name, $table);
        }
        return [$table, $columns];
    }

    /**
     * the GROUP BY statement a chart box of an aggregate view grouped by $group (and summing amount) runs
     * @param array<mixed> $groupOptions
     */
    private function groupBySql(CustomTable $table, CustomColumn $group, CustomColumn $sum, array $groupOptions = []): string
    {
        $viewId = DB::table('custom_views')->insertGetId([
            'suuid' => short_uuid(), 'custom_table_id' => $table->id, 'view_view_name' => 'h13', 'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::AGGREGATE, 'options' => '{}',
        ]);
        $columnId = DB::table('custom_view_columns')->insertGetId([
            'suuid' => short_uuid(), 'custom_view_id' => $viewId, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $group->id, 'order' => 1,
            'options' => json_encode((object)$groupOptions),
        ]);
        $summaryId = DB::table('custom_view_summaries')->insertGetId([
            'suuid' => short_uuid(), 'custom_view_id' => $viewId, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $sum->id,
            'view_summary_condition' => SummaryCondition::SUM, 'options' => '{}',
        ]);
        System::clearRequestSession();

        $box = new DashboardBox();
        $box->dashboard_box_type = DashboardBoxType::CHART;
        $box->suuid = short_uuid();
        $box->options = [
            'target_table_id' => $table->id, 'target_view_id' => $viewId, 'chart_type' => 'bar',
            'chart_axisx' => ViewKindType::DEFAULT . '_' . $columnId, 'chart_axisy' => ViewKindType::AGGREGATE . '_' . $summaryId,
        ];
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        try {
            (string)(new ChartItem($box))->body();
        } finally {
            app('events')->forget(\Illuminate\Database\Events\QueryExecuted::class);
        }
        $name = preg_quote(getDBTableName($table), '/');
        $found = array_values(preg_grep('/from [`"\[]?' . $name . '[`"\]]?.* group by /is', $queries));
        $this->assertNotEmpty($found, "no GROUP BY query among:\n" . implode("\n", $queries));
        return strtolower($found[0]);
    }

    /** the column the statement selects and groups by is the typed column of a date and of a number */
    public function testADateAndANumberGroupByTheirTypedColumn(): void
    {
        [$table, $c] = $this->convertedTable();
        foreach (['day', 'qty', 'amount'] as $name) {
            $sql = $this->groupBySql($table, $c[$name], $c['qty']);
            $this->assertStringContainsString(strtolower(PhysicalNaming::stagingColumn($c[$name])), $sql, $name);
            $this->assertStringNotContainsString('`column_', $sql, $name . ': no generated index column of the JSON shadow');
        }
    }

    /**
     * A string column (D-6): with exment.storage_text_on_pcol on (the default) it groups by its typed column, created
     * with the collation of its generated index column (PhysicalTextSearch), so the groups are those of the JSON side;
     * with it off, by the generated index column of the JSON shadow, as before.
     */
    public function testAStringColumnGroupsByItsTypedColumnWithTheSwitchOn(): void
    {
        [$table, $c] = $this->convertedTable();
        if (\Exceedone\Exment\Services\Storage\PhysicalTextSearch::enabled()) {
            // the typed column is read once it has its index (the index job, or ensureSearchIndexes); until then the
            // generated index column, with its index and the same groups
            $sql = $this->groupBySql($table, $c['status'], $c['amount']);
            if (!\Exceedone\Exment\Services\Storage\PhysicalTextSearch::indexed($table, PhysicalNaming::stagingColumn($c['status']))) {
                $this->assertStringContainsString(strtolower($c['status']->getIndexColumnName()), $sql, 'no index on the typed column yet');
            }
            app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class)->ensureSearchIndexes($table);
            System::clearRequestSession();
            $sql = $this->groupBySql($table, $c['status'], $c['amount']);
            $this->assertStringContainsString(strtolower(PhysicalNaming::stagingColumn($c['status'])), $sql);
            $this->assertStringNotContainsString(strtolower($c['status']->getIndexColumnName()), $sql);
        }

        config(['exment.storage_text_on_pcol' => false]);
        $sql = $this->groupBySql($table, $c['status'], $c['amount']);
        $this->assertStringContainsString(strtolower($c['status']->getIndexColumnName()), $sql);
        $this->assertStringNotContainsString(strtolower(PhysicalNaming::stagingColumn($c['status'])), $sql);
    }

    /**
     * The GROUP BY of a table with typed columns on MariaDB does not read the index of deleted_at alone
     * (SummaryIndexHint; 100,000 rows, MariaDB 10.11, 2026-12-19: 3,395 ms -> 2,168 ms), and gives the same rows as
     * without the hint. MySQL: as before.
     */
    public function testTheGroupByIgnoresTheIndexOfDeletedAtOnMariaDB(): void
    {
        [$table, $c] = $this->convertedTable();
        \Exceedone\Exment\Services\Storage\StorageListIndexHint::forget();
        $index = \Exceedone\Exment\Services\Storage\StorageListIndexHint::deletedAtIndex(getDBTableName($table));
        $this->assertNotNull($index, 'the value table keeps the index of deleted_at alone after the conversion');
        $sql = $this->groupBySql($table, $c['day'], $c['amount'], ['view_group_condition' => 'ym']);
        $hint = 'ignore index (' . strtolower($index) . ')';
        if (\Exceedone\Exment\Services\Storage\PhysicalSchemaManager::driverFamily() !== 'mariadb') {
            $this->assertStringNotContainsString('ignore index', $sql, 'MySQL: as before');
            return;
        }
        // the chart ran it (groupBySql): the statement with the hint is valid on the table with typed columns
        $this->assertStringContainsString($hint, $sql);

        // the same groups with and without the hint
        $view = \Exceedone\Exment\Model\CustomView::query()->where('custom_table_id', $table->id)->where('view_kind_type', ViewKindType::AGGREGATE)->orderByDesc('id')->firstOrFail();
        $hinted = $view->getQuery($table->getValueQuery());
        $plain = $view->getQuery($table->getValueQuery());
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Builder::class, $hinted);
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Builder::class, $plain);
        $plain->getQuery()->indexHint = null;
        $rows = fn ($query) => $query->toBase()->get()->map(fn ($r) => (array)$r)->all();
        $without = $rows($plain);
        $this->assertCount(2, $without, 'two months: ' . json_encode($without));
        $this->assertSame($without, $rows($hinted));
    }

    /**
     * The indexes of the typed columns a summary groups by and adds up are ignored too (SummaryIndexHint::applyOn with the
     * view: on MariaDB in the product, here on every database): the table is read in its order. Kept: the index a filter
     * of the statement can use, and the one that holds all the summary needs. A JSON table: as before.
     */
    public function testTheIndexesOfTheGroupAreIgnoredButForAFilterOnThem(): void
    {
        [$table, $c] = $this->convertedTable();
        app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class)->ensureSearchIndexes($table);
        System::clearRequestSession();
        $deletedAt = strtolower(strval(\Exceedone\Exment\Services\Storage\StorageListIndexHint::deletedAtIndex(getDBTableName($table))));
        $indexOf = fn (string $name): string => strtolower(PhysicalNaming::stagingIndex($c[$name]));
        $hint = function ($query): string {
            return preg_match('/ignore index \(([^)]*)\)/', strtolower($query->toSql()), $m) === 1 ? $m[1] : '';
        };
        $summary = function (string $group, string $sum) use ($table, $c): array {
            $this->groupBySql($table, $c[$group], $c[$sum]);
            $view = \Exceedone\Exment\Model\CustomView::query()->where('custom_table_id', $table->id)->where('view_kind_type', ViewKindType::AGGREGATE)->orderByDesc('id')->firstOrFail();
            $query = function () use ($view, $table): \Illuminate\Database\Eloquent\Builder {
                $query = $view->getQuery($table->getValueQuery());
                $this->assertInstanceOf(\Illuminate\Database\Eloquent\Builder::class, $query);
                $query->getQuery()->indexHint = null;
                return $query;
            };
            $hinted = $query();
            \Exceedone\Exment\Services\Search\SummaryIndexHint::applyOn($hinted, $table, $view);
            return [$query(), $hinted];
        };
        $rows = fn ($query): array => $query->toBase()->get()->map(fn ($r) => (array)$r)->all();

        [$plain, $hinted] = $summary('day', 'qty');
        $this->assertSame([$deletedAt, $indexOf('day'), $indexOf('qty')], explode(',', $hint($hinted)));
        $this->assertNotEmpty($rows($plain));
        $this->assertSame($rows($plain), $rows($hinted));

        // a condition of the screen, put on after the hint: its index stays
        $day = PhysicalNaming::stagingColumn($c['day']);
        foreach ([$plain, $hinted] as $query) {
            $query->where(getDBTableName($table) . '.' . $day, '>=', '2000-01-01');
        }
        $this->assertSame([$deletedAt, $indexOf('qty')], explode(',', $hint($hinted)));
        $this->assertSame($rows($plain), $rows($hinted));

        // a condition on a joined table: the records are found by the column of the join (the records of some customers)
        foreach (['join', 'leftJoin'] as $join) {
            [$plain, $hinted] = $summary('day', 'qty');
            $on = getDBTableName($table) . '.' . PhysicalNaming::stagingColumn($c['qty']);
            foreach ([$plain, $hinted] as $query) {
                $query->{$join}('custom_tables as joined_x', 'joined_x.id', '=', $on);
            }
            // only looked up for a record that is read anyway
            $this->assertSame([$deletedAt, $indexOf('day'), $indexOf('qty')], explode(',', $hint($hinted)), $join);
            foreach ([$plain, $hinted] as $query) {
                $query->join('custom_columns as joined_y', 'joined_y.custom_table_id', '=', 'joined_x.id')->where('joined_y.id', '>', 0);
            }
            $this->assertSame([$deletedAt, $indexOf('day')], explode(',', $hint($hinted)), "$join, by the next join");
            $this->assertSame($rows($plain), $rows($hinted));
        }

        // a hint of a plugin that names one index only is never emptied
        $own = $table->getValueQuery()->getQuery()->where($day, '>=', '2000-01-01')->ignoreIndex(PhysicalNaming::stagingIndex($c['day']));
        $this->assertStringContainsString('ignore index (' . $indexOf('day') . ')', strtolower($own->toSql()));

        // the group and the sum are one column: read from its index alone
        [$plain, $hinted] = $summary('qty', 'qty');
        $this->assertSame([$deletedAt], explode(',', $hint($hinted)));
        $this->assertSame($rows($plain), $rows($hinted));
    }

    public function testASummaryOfAJsonTableIsReadAsBefore(): void
    {
        $table = CustomTable::getEloquent(\Exceedone\Exment\Tests\TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $this->assertInstanceOf(CustomTable::class, $table);
        if (!\Exceedone\Exment\Services\Storage\TableStorage::fromModel($table)->isJson()) {
            $this->markTestSkipped('the table of the test data is not JSON');
        }
        $view = \Exceedone\Exment\Model\CustomView::query()->where('custom_table_id', $table->id)->where('view_kind_type', ViewKindType::AGGREGATE)->firstOrFail();
        $this->assertSame([], \Exceedone\Exment\Services\Search\SummaryIndexHint::indexesOfTheSummary($table, $view));
    }
}
