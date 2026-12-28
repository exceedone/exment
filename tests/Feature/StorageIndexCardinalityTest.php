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
        // the default depends on the database ('skip' on MariaDB): these tests state the mode they check
        config(['exment.storage_auto_index_low_cardinality' => 'composite']);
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
        // every index of a value table: (column, deleted_at, id), whatever the shape (no index_merge with deleted_at)
        $this->assertSame([PhysicalNaming::stagingColumn($col('few')), 'deleted_at', 'id'], $indexes[PhysicalNaming::stagingIndex($col('few'))] ?? null);
        $this->assertSame([PhysicalNaming::stagingColumn($col('many')), 'deleted_at', 'id'], $indexes[PhysicalNaming::stagingIndex($col('many'))] ?? null);
        $this->assertSame([PhysicalNaming::stagingColumn($col('sparse')), 'deleted_at', 'id'], $indexes[PhysicalNaming::stagingIndex($col('sparse'))] ?? null);
        $this->assertArrayNotHasKey(PhysicalNaming::stagingIndex($col('filtered')), $indexes);
    }

    /**
     * A table converted with another mode (here 'composite', as the tester's MariaDB table) is brought to the mode of
     * now ('skip') by exment:storage-reindex, without converting it again; a second run changes nothing.
     */
    public function testReindexBringsAConvertedTableToTheCurrentMode(): void
    {
        config([
            'exment.storage_auto_index_budget' => 40,
            'exment.storage_auto_index_low_cardinality_min_rows' => 60,
            'exment.storage_auto_index_low_cardinality_ratio' => 0.05,
        ]);
        $table = $this->convertedTable('hyb_cardr_');
        $few = PhysicalNaming::stagingIndex(CustomColumn::getEloquent('few', $table));
        $many = PhysicalNaming::stagingIndex(CustomColumn::getEloquent('many', $table));

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('exment:storage-reindex', ['table' => $table->table_name]));
        $indexes = $this->indexes($table);
        $this->assertSame([PhysicalNaming::stagingColumn(CustomColumn::getEloquent('few', $table)), 'deleted_at', 'id'], $indexes[$few] ?? null, 'composite: (column, deleted_at, id)');
        $this->assertArrayHasKey($many, $indexes);
        $this->assertSame([], app(StorageAutoIndexer::class)->lowCardinalityMismatches($table));

        config(['exment.storage_auto_index_low_cardinality' => 'skip']);
        $this->assertSame([$few], array_column(app(StorageAutoIndexer::class)->lowCardinalityMismatches($table), 'index_name'));
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('exment:storage-reindex', ['table' => $table->table_name, '--dry-run' => true]));
        $this->assertArrayHasKey($few, $this->indexes($table), 'a dry run changes nothing');

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('exment:storage-reindex', ['table' => (string)$table->id]));
        $indexes = $this->indexes($table);
        $this->assertArrayNotHasKey($few, $indexes, 'skip: the column with few values has no index');
        $this->assertArrayHasKey($many, $indexes, 'the other indexes stay');

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('exment:storage-reindex', ['table' => $table->table_name]));
        $this->assertSame($indexes, $this->indexes($table), 'run again: nothing changes');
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
            // a view sorts only by a column with the index setting on (CustomItem::sortable()): otherwise the sort is skipped
            ['amount', ColumnType::DECIMAL, ['decimal_digit' => '2', 'index_enabled' => '1']],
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
            System::clearRequestSession();
            $q = CustomTable::getEloquent($table->id)->getValueQuery();
            /** @var \Exceedone\Exment\Model\CustomView $view */
            $view = \Exceedone\Exment\Model\CustomView::query()->findOrFail($views[$dir]);
            $view->filterSortModel($q);
            $q->orderBy(getDBTableName($table) . '.id', $dir === 1 ? 'asc' : 'desc');
            return ['sql' => $q->toSql(), 'ids' => array_map('intval', $q->pluck('id')->all())];
        };
        $json = [1 => $run(1), -1 => $run(-1)];
        // JSON: the numeric index column made with the new search index (NumericIndexColumn), else the cast as before
        $this->assertMatchesRegularExpression('/CAST\(|' . preg_quote(\Exceedone\Exment\Services\Search\NumericIndexColumn::name($amount), '/') . '/', $json[1]['sql'], 'JSON: the numeric column, or the cast');

        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($table->table_name);
        foreach ([1, -1] as $dir) {
            $physical = $run($dir);
            $this->assertStringNotContainsString('CAST(', $physical['sql'], 'the typed column itself');
            $this->assertStringContainsString(PhysicalNaming::stagingColumn($amount), $physical['sql']);
            $this->assertSame($json[$dir]['ids'], $physical['ids'], 'the same records in the same order');
        }

        $plan = $this->candidates($table);
        // the index setting is on: source 'setting' (a view sort on a column without it is never applied, so it plans
        // no index: StorageAutoIndexViewsTest)
        $this->assertSame(['setting', 'candidate', ['sort']], [$plan['amount']['source'], $plan['amount']['status'], $plan['amount']['used_by']]);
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

    /**
     * A select column (its filter reads the generated index column, D-6) and a user column, both with the search
     * index on: after the automatic indexes of the converted table, the index of each generated index column is
     * (column_<suuid>, deleted_at, id) under the same name where the engine supports it (MySQL 8+, MariaDB 10.5+), and MariaDB
     * collects the histograms of those columns. 'off' keeps them on the column alone.
     */
    public function testTheGeneratedIndexColumnsGetTheIdOnAConvertedTable(): void
    {
        $table = $this->newTable('hyb_gen_' . substr(md5((string)microtime(true)), 0, 8), [
            ['status', ColumnType::SELECT, ['index_enabled' => '1', 'select_item' => "a\nb\nc"]],
            ['assignee', ColumnType::USER, ['index_enabled' => '1']],
        ]);
        $table = CustomTable::getEloquent($table->table_name);
        for ($i = 0; $i < 30; $i++) {
            $table->getValueModel()->setValue(['status' => ['a', 'b', 'c'][$i % 3], 'assignee' => (string)(1 + $i % 2)])->save();
        }
        $db = getDBTableName($table);
        $status = PhysicalNaming::virtualColumn(CustomColumn::getEloquent('status', $table));
        $assignee = PhysicalNaming::virtualColumn(CustomColumn::getEloquent('assignee', $table));
        $this->assertSame([$status], $this->indexes($table)["index_$status"] ?? null, 'JSON: the column alone, as before');

        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($table->table_name);
        $this->assertSame([$status], $this->indexes($table)["index_$status"] ?? null, 'nothing changes at the cutover');

        $family = PhysicalSchemaManager::driverFamily();
        $version = $family === 'sqlsrv' ? null : strval(DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION));
        $supported = StorageAutoIndexer::supportsCompositeGeneratedIndex($family, $version);

        config(['exment.storage_auto_index_low_cardinality' => 'off']);
        $generated = [];
        foreach (app(StorageAutoIndexer::class)->plan($table)['generated'] as $g) {
            $generated[$g['column']] = $g['status'];
        }
        $this->assertSame(['status' => 'off', 'assignee' => 'off'], $generated);
        $this->assertSame([], app(StorageAutoIndexer::class)->upgradeGeneratedIndexes($table));
        $this->assertSame([$status], $this->indexes($table)["index_$status"] ?? null);

        config(['exment.storage_auto_index_low_cardinality' => 'composite']);
        $plan = app(StorageAutoIndexer::class)->plan($table);
        $generated = [];
        foreach ($plan['generated'] as $g) {
            $generated[$g['column']] = $g['status'];
        }
        $expected = $supported ? 'upgrade' : 'unsupported_engine';
        $this->assertSame(['status' => $expected, 'assignee' => $expected], $generated);
        if ($supported) {
            $this->assertTrue($plan['enabled'], 'a pending rebuild is enough to run the chain');
        }

        $before = count($this->indexes($table));
        $indexer = app(StorageAutoIndexer::class);
        $result = [];
        for ($i = 0; $i < 10; $i++) {
            $result = $indexer->runOnce($table);
            if ($result['outcome'] !== 'created' || $result['remaining'] === 0) {
                break;
            }
        }
        $indexes = $this->indexes($table);
        if ($supported) {
            $this->assertSame([$status, 'deleted_at', 'id'], $indexes["index_$status"] ?? null);
            $this->assertSame([$assignee, 'deleted_at', 'id'], $indexes["index_$assignee"] ?? null);
            $done = $result['generated'] ?? [];
            $this->assertSame('upgraded', $done["index_$status"] ?? null, (string)json_encode($result));
        } else {
            $this->assertSame([$status], $indexes["index_$status"] ?? null);
        }
        $typedIndexes = count(array_filter(array_keys($indexes), function ($n) {
            return strpos($n, PhysicalNaming::STAGING_INDEX_PREFIX) === 0;
        }));
        // the end of the chain makes the index of the time of change (ensureChangedTimeIndex()): not one of the rebuild
        $changedTime = isset($indexes[\Exceedone\Exment\Services\Storage\StorageListIndexHint::CHANGED_TIME_INDEX]) ? 1 : 0;
        $this->assertSame($before + $typedIndexes + $changedTime, count($indexes), 'the rebuild adds no index');

        // again: nothing to do
        $this->assertSame([], $indexer->upgradeGeneratedIndexes($table));

        if ($family === 'mariadb') {
            $statements = StorageStatistics::statements($table, $db);
            $last = (string)end($statements);
            $this->assertStringContainsString($status, $last);
            $this->assertStringContainsString($assignee, $last);
            $this->assertSame('analyzed', StorageStatistics::refresh($table, 'test'));
        }
    }

    /**
     * A select column (generated index column) and a number column with many values, both with the search index on,
     * converted: their indexes for the engine (MySQL 8+ / MariaDB 10.5+) and the supported version only.
     *
     * @return array{0: CustomTable, 1: string, 2: string, 3: string}|null table, generated column, its index, the typed index
     */
    private function convertedWithStatus(string $prefix, int $rows): ?array
    {
        $family = PhysicalSchemaManager::driverFamily();
        $version = $family === 'sqlsrv' ? null : strval(DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION));
        if (!StorageAutoIndexer::supportsCompositeGeneratedIndex($family, $version)) {
            return null;
        }
        $table = $this->newTable($prefix . substr(md5((string)microtime(true)), 0, 8), [
            ['status', ColumnType::SELECT, ['index_enabled' => '1', 'select_item' => "a\nb\nc"]],
            ['amount', ColumnType::INTEGER, ['index_enabled' => '1']],
        ]);
        $table = CustomTable::getEloquent($table->table_name);
        for ($i = 0; $i < $rows; $i++) {
            $table->getValueModel()->setValue(['status' => ['a', 'b', 'c'][$i % 3], 'amount' => (string)$i])->save();
        }
        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($table->table_name);
        $indexer = app(StorageAutoIndexer::class);
        for ($i = 0; $i < 10; $i++) {
            $result = $indexer->runOnce($table);
            if ($result['outcome'] !== 'created' || $result['remaining'] === 0) {
                break;
            }
        }
        $status = PhysicalNaming::virtualColumn(CustomColumn::getEloquent('status', $table));
        return [$table, $status, "index_$status", PhysicalNaming::stagingIndex(CustomColumn::getEloquent('amount', $table))];
    }

    /**
     * ISS00064 (MariaDB 10.11, 1,000,000 rows, 2026-12-11): a table converted by an earlier version has its indexes
     * as (column_<suuid>, id) and (typed column); exment:storage-reindex rebuilds them under the same names as
     * (column, deleted_at, id), prints each step, changes nothing on a dry run and nothing when run again.
     */
    public function testReindexRebuildsTheIndexesOfAnEarlierVersion(): void
    {
        $converted = $this->convertedWithStatus('hyb_reb_', 30);
        if ($converted === null) {
            $this->markTestSkipped('MySQL 8+ / MariaDB 10.5+ only');
        }
        [$table, $status, $statusIndex, $amountIndex] = $converted;
        $amount = PhysicalNaming::stagingColumn(CustomColumn::getEloquent('amount', $table));
        $indexes = $this->indexes($table);
        $this->assertSame([$status, 'deleted_at', 'id'], $indexes[$statusIndex] ?? null, 'a new conversion: the shape of now');
        $this->assertSame([$amount, 'deleted_at', 'id'], $indexes[$amountIndex] ?? null);

        // the shapes of the earlier version
        $grammar = DB::connection()->getQueryGrammar();
        $family = PhysicalSchemaManager::driverFamily();
        $db = $grammar->wrapTable(getDBTableName($table));
        DB::statement((string)StorageAutoIndexer::rebuildIndexSql($family, $db, $statusIndex, [$status, 'id'], [$grammar, 'wrap']));
        DB::statement((string)StorageAutoIndexer::rebuildIndexSql($family, $db, $amountIndex, [$amount], [$grammar, 'wrap']));
        $old = $this->indexes($table);
        $this->assertSame([$status, 'id'], $old[$statusIndex] ?? null);
        $this->assertSame([$amount], $old[$amountIndex] ?? null);

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('exment:storage-reindex', ['table' => $table->table_name, '--dry-run' => true]));
        $output = \Illuminate\Support\Facades\Artisan::output();
        // one wording for the typed and the generated index columns: index (column: its columns now) to ... as (...)
        $this->assertStringContainsString("$statusIndex (status: $status, id) to rebuild as ($status, deleted_at, id)", $output);
        $this->assertStringContainsString("$amountIndex (amount: $amount) to rebuild as ($amount, deleted_at, id)", $output);
        $this->assertStringNotContainsString('->', $output);
        $this->assertSame($old, $this->indexes($table), 'a dry run changes nothing');

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('exment:storage-reindex', ['table' => $table->table_name]));
        $output = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString("rebuilt: $amountIndex", $output);
        $this->assertStringContainsString("upgraded: $statusIndex", $output);
        $this->assertMatchesRegularExpression('/step 1: no index left to make; generated index columns rebuilt: 1, statistics refreshed, \d+\.\d s/', $output, 'each step with what it did and its time');
        $this->assertStringNotContainsString('skipped (nothing_to_create)', $output);
        $indexes = $this->indexes($table);
        $this->assertSame([$status, 'deleted_at', 'id'], $indexes[$statusIndex] ?? null);
        $this->assertSame([$amount, 'deleted_at', 'id'], $indexes[$amountIndex] ?? null);
        $this->assertSame(array_keys($old), array_keys($indexes), 'the same indexes, under the same names');

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('exment:storage-reindex', ['table' => $table->table_name]));
        $output = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringNotContainsString('to rebuild', $output, 'run again: nothing to rebuild');
        $this->assertStringNotContainsString('rebuilt: ' . $amountIndex, $output);
        $this->assertStringNotContainsString('upgraded', $output);
        $this->assertStringContainsString('step 1: no index left to make; generated index columns rebuilt: 0, statistics refreshed', $output);
        $this->assertSame($indexes, $this->indexes($table));
    }

    /**
     * ISS00064 (MariaDB 10.11, 1,000,000 rows, 2026-12-11): `status = x AND deleted_at IS NULL` was answered by an
     * index_merge (intersect) of the deleted_at index and (column_<status>, id), 125,000 rows read: 0.8 s for the page,
     * 0.83 s for the count. With (column_<status>, deleted_at, id) the plan is one index: no index_merge, and the count
     * reads that index only. Checked with EXPLAIN on the database of the test (MySQL and MariaDB); the soft-deleted
     * rows make the deleted_at index a choice the optimizer has.
     */
    public function testTheFilterOfAConvertedTableReadsOneIndex(): void
    {
        $converted = $this->convertedWithStatus('hyb_plan_', 30);
        if ($converted === null) {
            $this->markTestSkipped('MySQL 8+ / MariaDB 10.5+ only');
        }
        [$table, $status, $statusIndex] = $converted;
        $name = getDBTableName($table);
        $grammar = DB::connection()->getQueryGrammar();
        $wrapped = $grammar->wrapTable($name);

        // more rows (copies of these, without the generated columns) and some of them deleted
        $copy = [];
        foreach (Schema::getColumns($name) as $c) {
            if ($c['name'] !== 'id' && empty($c['generation'])) {
                $copy[] = $grammar->wrap((string)$c['name']);
            }
        }
        $list = implode(', ', $copy);
        for ($i = 0; $i < 6; $i++) {
            DB::statement("INSERT INTO $wrapped ($list) SELECT $list FROM $wrapped");
        }
        DB::table($name)->whereRaw('MOD(id, 7) = 0')->update(['deleted_at' => now()]);
        $this->assertSame('analyzed', StorageStatistics::refresh($table, 'test'));
        $deletedAtIndexes = array_keys(array_filter($this->indexes($table), function ($columns) {
            return $columns === ['deleted_at'];
        }));

        $where = $grammar->wrap($status) . " = 'a' AND " . $grammar->wrap('deleted_at') . ' IS NULL';
        $plans = [
            'list' => "SELECT id FROM $wrapped WHERE $where ORDER BY id DESC LIMIT 20",
            'count' => "SELECT COUNT(*) AS c FROM $wrapped WHERE $where",
        ];
        foreach ($plans as $what => $sql) {
            $rows = array_map(function ($r) {
                return array_change_key_case((array)$r, CASE_LOWER);
            }, DB::select("EXPLAIN $sql"));
            $this->assertCount(1, $rows, $what);
            $plan = $rows[0];
            $message = $what . ': ' . (string)json_encode($plan);
            $this->assertNotSame('index_merge', $plan['type'], $message);
            $this->assertNotContains((string)$plan['key'], $deletedAtIndexes, $message);
            $this->assertStringNotContainsString('intersect', (string)($plan['extra'] ?? ''), $message);
            if ($what === 'count') {
                $this->assertSame($statusIndex, $plan['key'], $message);
                $this->assertStringContainsString('Using index', (string)$plan['extra'], $message . ' (the index alone)');
            }
        }
        $this->assertSame(
            DB::table($name)->where($status, 'a')->whereNull('deleted_at')->count(),
            intval(DB::selectOne($plans['count'])->c)
        );
    }

    /**
     * ISS00064 (MariaDB 10.11.19, 1,000,000 rows, 2026-12-12): with three conditions (status, owner, amount) the page
     * was still an index_merge (intersect) of the index of deleted_at alone and (column_<status>, deleted_at, id),
     * 0.78 s. On MariaDB the ids of a page of a converted table ignore that index (StorageListIndexHint): EXPLAIN of
     * the page shows neither the index nor an intersection with it, the page has the same rows as without the hint,
     * and the count, the trash and MySQL are left as they are.
     */
    public function testThePageOfAConvertedTableDoesNotIntersectTheDeletedAtIndex(): void
    {
        $converted = $this->convertedWithStatus('hyb_hint_', 30);
        if ($converted === null) {
            $this->markTestSkipped('MySQL 8+ / MariaDB 10.5+ only');
        }
        [$table, $status] = $converted;
        $name = getDBTableName($table);
        $amount = PhysicalNaming::stagingColumn(CustomColumn::getEloquent('amount', $table));
        $grammar = DB::connection()->getQueryGrammar();
        $wrapped = $grammar->wrapTable($name);
        $copy = [];
        foreach (Schema::getColumns($name) as $c) {
            if ($c['name'] !== 'id' && empty($c['generation'])) {
                $copy[] = $grammar->wrap((string)$c['name']);
            }
        }
        $list = implode(', ', $copy);
        for ($i = 0; $i < 5; $i++) {
            DB::statement("INSERT INTO $wrapped ($list) SELECT $list FROM $wrapped");
        }
        DB::table($name)->whereRaw('MOD(id, 7) = 0')->update(['deleted_at' => now()]);
        $this->assertSame('analyzed', StorageStatistics::refresh($table, 'test'));
        \Exceedone\Exment\Services\Storage\StorageListIndexHint::forget();
        $deletedAt = \Exceedone\Exment\Services\Storage\StorageListIndexHint::deletedAtIndex($name);
        $mariadb = PhysicalSchemaManager::driverFamily() === 'mariadb';

        // three conditions, as the measured filter
        $filter = function ($query) use ($status, $amount) {
            return $query->where($status, 'a')->where($amount, '>', 3)->where($amount, '<', 28);
        };
        $queries = function (callable $run): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $run();
            } finally {
                DB::disableQueryLog();
            }
            return array_map(function ($q) {
                return strval($q['query']);
            }, DB::getQueryLog());
        };
        $page = null;
        $log = $queries(function () use ($table, $filter, &$page) {
            $page = $filter(CustomTable::getEloquent($table->id)->getValueQuery())->paginate(20);
        });
        $inner = null;
        $counts = [];
        foreach ($log as $sql) {
            if (preg_match('/join \((select .+?)\) s on/is', $sql, $m)) {
                $inner = $m[1];
            } elseif (stripos($sql, 'count(') !== false) {
                $counts[] = $sql;
            }
        }
        $this->assertNotNull($inner, implode("\n", $log));
        foreach ($counts as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('ignore index', $sql, 'the count is left to the optimizer');
        }
        $expected = array_map('intval', $filter(DB::table($name))->whereNull('deleted_at')->orderBy('id')->limit(20)->pluck('id')->all());
        $this->assertSame($expected, array_map(function ($item): int {
            return intval(data_get($item, 'id'));
        }, (array)$page->items()), 'the same rows');
        $this->assertSame($filter(DB::table($name))->whereNull('deleted_at')->count(), $page->total());

        if (!$mariadb || $deletedAt === null) {
            $this->assertStringNotContainsStringIgnoringCase('ignore index', $inner, 'MySQL: the page as before');
        } else {
            $this->assertStringContainsStringIgnoringCase("ignore index ($deletedAt)", $inner);
            $rows = array_map(function ($r) {
                return array_change_key_case((array)$r, CASE_LOWER);
            }, DB::select('EXPLAIN ' . $inner));
            foreach ($rows as $plan) {
                $message = (string)json_encode($plan);
                $this->assertStringNotContainsString($deletedAt, (string)($plan['key'] ?? ''), $message);
                $this->assertStringNotContainsString($deletedAt, (string)($plan['possible_keys'] ?? ''), $message);
                $this->assertStringNotContainsString($deletedAt, (string)($plan['extra'] ?? ''), $message);
            }
        }

        // the trash keeps the index of deleted_at
        $log = $queries(function () use ($table, $filter) {
            $model = CustomTable::getEloquent($table->id)->getValueModel();
            $this->assertNotNull($model);
            $filter($model->onlyTrashed())->paginate(20);
        });
        foreach ($log as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('ignore index', $sql, 'the trash');
        }

        // when it applies
        $hint = \Exceedone\Exment\Services\Storage\StorageListIndexHint::class;
        $this->assertFalse($hint::readsLiveRowsWithAFilter(DB::table($name)->whereNull("$name.deleted_at"), $name), 'no filter: the page reads the primary key anyway');
        $this->assertTrue($hint::readsLiveRowsWithAFilter(DB::table($name)->whereNull("$name.deleted_at")->where($status, 'a'), $name));
        $this->assertTrue($hint::readsLiveRowsWithAFilter(DB::table($name)->where(function ($q) use ($status) {
            $q->where($status, 'a')->orWhere($status, 'b');
        })->whereNull('deleted_at'), $name));
        $this->assertFalse($hint::readsLiveRowsWithAFilter(DB::table($name)->where($status, 'a'), $name), 'deleted rows too');
        $this->assertFalse($hint::readsLiveRowsWithAFilter(DB::table($name)->whereNotNull('deleted_at')->where($status, 'a'), $name), 'the trash');
        $this->assertFalse($hint::readsLiveRowsWithAFilter(DB::table($name)->whereNull('deleted_at')->where(function ($q) use ($status) {
            $q->where($status, 'a')->orWhereNotNull('deleted_at');
        }), $name), 'another condition on deleted_at');
        $this->assertFalse($hint::readsLiveRowsWithAFilter(DB::table($name)->whereNull('deleted_at')->whereRaw('deleted_at < now()'), $name));
    }

    /**
     * ISS00064 (the 1,000,000-row measurement of 2026-12-11): MariaDB had no histogram of the status column. The
     * refresh names the generated index column of a select column (its filter reads it, D-6), gives the session a
     * histogram_size when it is 0 (MariaDB makes no histogram then) and puts it back, judges the result rows of
     * ANALYZE (a failure is a row, not an error), and exment:storage-reindex prints what was collected. Where the user
     * of the app may read mysql.column_stats (the CI grants it), the histogram itself is checked. MySQL: one ANALYZE
     * TABLE, as before.
     */
    public function testTheHistogramsOfTheGeneratedIndexColumnsAreCollectedAndShown(): void
    {
        $table = $this->newTable('hyb_hist_' . substr(md5((string)microtime(true)), 0, 8), [
            ['status', ColumnType::SELECT, ['index_enabled' => '1', 'select_item' => "a\nb\nc"]],
            ['amount', ColumnType::INTEGER, ['index_enabled' => '1']],
        ]);
        $table = CustomTable::getEloquent($table->table_name);
        for ($i = 0; $i < 30; $i++) {
            $table->getValueModel()->setValue(['status' => ['a', 'b', 'c'][$i % 3], 'amount' => (string)$i])->save();
        }
        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($table->table_name);
        $status = PhysicalNaming::virtualColumn(CustomColumn::getEloquent('status', $table));
        $family = PhysicalSchemaManager::driverFamily();

        $indexer = app(StorageAutoIndexer::class);
        for ($i = 0; $i < 10; $i++) {
            $result = $indexer->runOnce($table);
            if ($result['outcome'] !== 'created' || $result['remaining'] === 0) {
                break;
            }
        }

        $size = null;
        if ($family === 'mariadb') {
            $size = intval(DB::selectOne('SELECT @@SESSION.histogram_size AS v')->v);
            // a server (or MariaDB before 10.4) with histogram_size 0 collects no histogram
            DB::statement('SET SESSION histogram_size = 0');
        }
        try {
            $report = StorageStatistics::refreshReport($table, 'test');
            $this->assertSame('analyzed', $report['outcome'], (string)json_encode($report));
            $this->assertSame($report, StorageStatistics::lastReport($table));
            if ($family !== 'mariadb') {
                $this->assertSame([], $report['session']);
                $this->assertSame([['kind' => 'table', 'columns' => [], 'ok' => true, 'collected' => false, 'error' => null, 'messages' => []]], $report['statements'], 'one ANALYZE TABLE / UPDATE STATISTICS, as before');
            } else {
                $this->assertSame(['SET SESSION histogram_size = ' . StorageStatistics::DEFAULT_HISTOGRAM_SIZE], $report['session']);
                $this->assertSame(0, intval(DB::selectOne('SELECT @@SESSION.histogram_size AS v')->v), 'the session gets its value back');
                $generated = null;
                foreach ($report['statements'] as $s) {
                    $this->assertTrue($s['ok'], (string)json_encode($s));
                    if ($s['kind'] === 'generated') {
                        $generated = $s;
                    }
                }
                $this->assertNotNull($generated, (string)json_encode($report));
                $this->assertContains($status, $generated['columns'], 'the generated index column of the select column');
                $this->assertTrue($generated['collected'], 'MariaDB reported the engine-independent statistics collected');

                $collected = StorageStatistics::collected($table);
                if ($collected !== null) {
                    $this->assertTrue($collected[$status]['histogram'] ?? false, 'a histogram of ' . $status . ' although the session had histogram_size 0: ' . json_encode($collected));
                }
            }
        } finally {
            if ($size !== null) {
                DB::statement('SET SESSION histogram_size = ' . $size);
            }
        }

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('exment:storage-reindex', ['table' => $table->table_name]));
        $output = \Illuminate\Support\Facades\Artisan::output();
        if ($family === 'mariadb') {
            $this->assertMatchesRegularExpression('/ANALYZE generated columns [^\n]*' . preg_quote($status, '/') . '[^\n]*: ok, histograms collected/', $output);
            $this->assertStringContainsString('server: version=', $output);
            if (StorageStatistics::collected($table) !== null) {
                $this->assertMatchesRegularExpression('/status: ' . preg_quote($status, '/') . ' \(index [^)]+\) histogram yes/', $output);
            } else {
                $this->assertStringContainsString('mysql.column_stats is not readable', $output);
            }
        } else {
            $this->assertStringContainsString('ANALYZE the table and its indexes: ok', $output);
        }
    }
}
