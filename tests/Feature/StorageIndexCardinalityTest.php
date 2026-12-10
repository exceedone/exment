<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\StorageStatistics;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ISS00064, the 1,000,000-row measurement of 2026-12-10: fresh statistics after the conversion, and no plain index
 * on a column with few values (MariaDB chose the index of a status / assignee column and a filter took 1-4 s).
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageIndexCardinalityTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    /**
     * 120 rows: `few` 3 values (search index on), `many` 120 values (search index on), `filtered` 2 values (a view
     * filters by it, no search index), `sparse` 5 values in 5 rows (search index on), then converted.
     */
    private function convertedTable(string $prefix): CustomTable
    {
        $table = $this->newTable($prefix . substr(md5((string)microtime(true)), 0, 8), [
            ['few', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['many', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['filtered', ColumnType::INTEGER, []],
            ['sparse', ColumnType::INTEGER, ['index_enabled' => '1']],
        ]);
        $filtered = CustomColumn::getEloquent('filtered', CustomTable::getEloquent($table->table_name));
        $view = DB::table('custom_views')->insertGetId([
            'suuid' => short_uuid(), 'custom_table_id' => $table->id, 'view_view_name' => 'card', 'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::DEFAULT, 'options' => '{}',
        ]);
        DB::table('custom_view_filters')->insert(['custom_view_id' => $view, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $filtered->id, 'view_filter_condition' => 1]);
        System::clearCache();
        $table = CustomTable::getEloquent($table->table_name);
        for ($i = 0; $i < 120; $i++) {
            $value = ['few' => (string)($i % 3), 'many' => (string)$i, 'filtered' => (string)($i % 2)];
            if ($i < 5) {
                $value['sparse'] = (string)$i;
            }
            $table->getValueModel()->setValue($value)->save();
        }
        $this->toPhysicalRead($table);
        return CustomTable::getEloquent($table->table_name);
    }

    /** @return array<string, array<string, mixed>> */
    private function candidates(CustomTable $table): array
    {
        $out = [];
        foreach (app(StorageAutoIndexer::class)->plan($table)['candidates'] as $c) {
            $out[$c['column']] = $c;
        }
        return $out;
    }

    /** @return array<string, array<int, string>> index name => its columns */
    private function indexes(CustomTable $table): array
    {
        $out = [];
        foreach (Schema::getIndexes(getDBTableName($table)) as $index) {
            $out[(string)$index['name']] = array_map('strval', (array)$index['columns']);
        }
        return $out;
    }

    public function testAColumnWithFewValuesGetsNoPlainIndex(): void
    {
        config([
            'exment.storage_auto_index_budget' => 40,
            'exment.storage_auto_index_low_cardinality_min_rows' => 60,
            'exment.storage_auto_index_low_cardinality_ratio' => 0.05,
        ]);
        $table = $this->convertedTable('hyb_card_');
        $col = function (string $name) use ($table): CustomColumn {
            return CustomColumn::getEloquent($name, $table);
        };

        $plan = $this->candidates($table);
        $this->assertSame(['non_empty' => 120, 'distinct' => 3], $plan['few']['cardinality']);
        $this->assertSame(['candidate', 'composite'], [$plan['few']['status'], $plan['few']['shape']], 'the search index is on: (column, id)');
        $this->assertSame(['candidate', 'single'], [$plan['many']['status'], $plan['many']['shape']]);
        $this->assertSame('excluded_low_cardinality', $plan['filtered']['status'], 'only a filter of a view: no index');
        $this->assertSame(['candidate', 'single'], [$plan['sparse']['status'], $plan['sparse']['shape']], 'mostly empty is not few values');

        $indexer = app(StorageAutoIndexer::class);
        for ($i = 0; $i < 10; $i++) {
            $result = $indexer->runOnce($table);
            if ($result['outcome'] !== 'created') {
                $this->assertSame(['skipped', 'nothing_to_create'], [$result['outcome'], $result['reason']]);
                break;
            }
        }
        $indexes = $this->indexes($table);
        $this->assertSame([PhysicalNaming::stagingColumn($col('few')), 'id'], $indexes[PhysicalNaming::stagingIndex($col('few'))] ?? null);
        $this->assertSame([PhysicalNaming::stagingColumn($col('many'))], $indexes[PhysicalNaming::stagingIndex($col('many'))] ?? null);
        $this->assertSame([PhysicalNaming::stagingColumn($col('sparse'))], $indexes[PhysicalNaming::stagingIndex($col('sparse'))] ?? null);
        $this->assertArrayNotHasKey(PhysicalNaming::stagingIndex($col('filtered')), $indexes);
    }

    public function testTheEstimateCanBeTurnedOffOrMadeStricter(): void
    {
        config([
            'exment.storage_auto_index_budget' => 40,
            'exment.storage_auto_index_low_cardinality_min_rows' => 60,
            'exment.storage_auto_index_low_cardinality_ratio' => 0.05,
        ]);
        $table = $this->convertedTable('hyb_cardm_');

        config(['exment.storage_auto_index_low_cardinality' => 'off']);
        $plan = $this->candidates($table);
        $this->assertSame(['candidate', 'single', null], [$plan['few']['status'], $plan['few']['shape'], $plan['few']['cardinality']]);
        $this->assertSame('candidate', $plan['filtered']['status']);

        config(['exment.storage_auto_index_low_cardinality' => 'skip']);
        $plan = $this->candidates($table);
        $this->assertSame('excluded_low_cardinality', $plan['few']['status'], 'skip: not even for the search index');
        $this->assertSame('candidate', $plan['many']['status']);

        // too few rows to judge: no decision, the plain index as before
        config(['exment.storage_auto_index_low_cardinality' => 'composite', 'exment.storage_auto_index_low_cardinality_min_rows' => 1000]);
        $plan = $this->candidates($table);
        $this->assertSame(['candidate', 'single'], [$plan['few']['status'], $plan['few']['shape']]);
        $this->assertSame('candidate', $plan['filtered']['status']);
    }

    /**
     * The sort of a view by a decimal column with "decimal digits" (`CAST(pcol AS DECIMAL(50, 2))` before): the
     * typed column itself, so its index serves the sort (2026-12-10: 1.9-2.3 s for 1,000,000 rows), same records in
     * the same order as on JSON. The sorted column gets its index without a budget.
     */
    public function testTheSortOfADecimalViewUsesTheTypedColumnAndItsIndex(): void
    {
        $table = $this->newTable('hyb_dsort_' . substr(md5((string)microtime(true)), 0, 8), [
            ['amount', ColumnType::DECIMAL, ['decimal_digit' => '2']],
        ]);
        $amount = CustomColumn::getEloquent('amount', CustomTable::getEloquent($table->table_name));
        $views = [];
        foreach ([1, -1] as $dir) {
            $view = \Exceedone\Exment\Model\CustomView::create(['custom_table_id' => $table->id, 'view_view_name' => 'dsort ' . $dir,
                'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::DEFAULT]);
            $sort = new \Exceedone\Exment\Model\CustomViewSort();
            $sort->custom_view_id = $view->id;
            $sort->view_column_type = \Exceedone\Exment\Enums\ConditionType::COLUMN;
            $sort->view_column_table_id = $table->id;
            $sort->view_column_target_id = $amount->id;
            $sort->sort = $dir;
            $sort->priority = 1;
            $sort->save();
            $views[$dir] = (int)$view->id;
        }
        System::clearCache();
        $table = CustomTable::getEloquent($table->table_name);
        foreach (['3.5', '1.25', '-1', '10', '2', '1.25'] as $v) {
            $table->getValueModel()->setValue(['amount' => $v])->save();
        }
        $run = function (int $dir) use ($table, $views): array {
            System::clearCache();
            $q = CustomTable::getEloquent($table->id)->getValueQuery();
            /** @var \Exceedone\Exment\Model\CustomView $view */
            $view = \Exceedone\Exment\Model\CustomView::query()->findOrFail($views[$dir]);
            $view->filterSortModel($q);
            $q->orderBy(getDBTableName($table) . '.id', $dir === 1 ? 'asc' : 'desc');
            return ['sql' => $q->toSql(), 'ids' => array_map('intval', $q->pluck('id')->all())];
        };
        $json = [1 => $run(1), -1 => $run(-1)];
        $this->assertStringContainsString('CAST(', $json[1]['sql'], 'JSON: the cast, as before');

        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($table->table_name);
        foreach ([1, -1] as $dir) {
            $physical = $run($dir);
            $this->assertStringNotContainsString('CAST(', $physical['sql'], 'the typed column itself');
            $this->assertStringContainsString(PhysicalNaming::stagingColumn($amount), $physical['sql']);
            $this->assertSame($json[$dir]['ids'], $physical['ids'], 'the same records in the same order');
        }

        $plan = $this->candidates($table);
        $this->assertSame(['sort', 'candidate'], [$plan['amount']['source'], $plan['amount']['status']]);
        $result = app(StorageAutoIndexer::class)->runOnce($table);
        $this->assertSame(['created', PhysicalNaming::stagingIndex($amount)], [$result['outcome'], $result['index_name']], 'no budget needed for a sorted column');
    }

    public function testTheStatisticsAreRefreshedOutsideATransactionOnly(): void
    {
        $table = $this->convertedTable('hyb_stat_');
        $sql = StorageStatistics::statement($table, getDBTableName($table));
        $this->assertStringStartsWith(PhysicalSchemaManager::driverFamily() === 'sqlsrv' ? 'UPDATE STATISTICS ' : 'ANALYZE TABLE ', $sql);

        $this->assertSame('analyzed', StorageStatistics::refresh($table, 'test'));
        DB::beginTransaction();
        try {
            $this->assertSame('in_transaction', StorageStatistics::refresh($table, 'test'), 'ANALYZE would commit the open transaction');
        } finally {
            DB::rollBack();
        }
        config(['exment.storage_analyze_after_conversion' => false]);
        $this->assertSame('disabled', StorageStatistics::refresh($table, 'test'));
        config(['exment.storage_analyze_after_conversion' => true]);

        if (PhysicalSchemaManager::driverFamily() === 'mariadb') {
            // with an index on a typed column, MariaDB also collects the histograms of those columns
            config(['exment.storage_auto_index_budget' => 40]);
            app(StorageAutoIndexer::class)->runOnce($table);
            $sql = StorageStatistics::statement($table, getDBTableName($table));
            $this->assertStringContainsString(' PERSISTENT FOR COLUMNS (', $sql);
            $this->assertSame('analyzed', StorageStatistics::refresh($table, 'test'));
        }
    }
}
