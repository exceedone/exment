<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\SummaryCondition;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The automatic indexes of a table that reads physical are chosen from the index setting AND from what the
 * views of the table sort, filter, summarize and group by (ISS00064 H-14): a column nobody turned the search
 * index on for is still the one a list is sorted by. ISOLATED test database only; NOT transactional
 * (creates tables, runs DDL).
 */
class StorageAutoIndexViewsTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    private function makeView(CustomTable $table, string $kind): int
    {
        return DB::table('custom_views')->insertGetId([
            'suuid' => short_uuid(), 'custom_table_id' => $table->id, 'view_view_name' => 'h14', 'view_type' => ViewType::SYSTEM, 'view_kind_type' => $kind, 'options' => '{}',
        ]);
    }

    /** the secondary indexes of the value table: what the budget counts (the primary key is not one) */
    private function secondaryIndexes(CustomTable $table): int
    {
        return count(array_filter(Schema::getIndexes(getDBTableName($table)), function ($index) {
            return empty($index['primary']);
        }));
    }

    /** @return array<string, mixed> candidate entries by column name */
    private function candidates(CustomTable $table): array
    {
        $plan = app(StorageAutoIndexer::class)->plan($table);
        $out = [];
        foreach ($plan['candidates'] as $c) {
            $out[$c['column']] = $c;
        }
        return $out;
    }

    public function testViewsDecideTheCandidatesAndTheBudgetStillBoundsThem(): void
    {
        config(['exment.storage_auto_index_budget' => 40]);
        $table = $this->newTable('hyb_idx_' . substr(md5((string)microtime(true)), 0, 8), [
            ['sorted', ColumnType::INTEGER, []],        // a view sorts by it
            ['searched', ColumnType::INTEGER, ['index_enabled' => '1']], // the index setting is on
            ['unused', ColumnType::INTEGER, []],        // nothing uses it
            ['filtered', ColumnType::DATE, []],         // a view filters by it
            ['summed', ColumnType::DECIMAL, []],        // an aggregate view summarizes it
            ['grouped', ColumnType::INTEGER, []],       // an aggregate view groups by it
            ['text', ColumnType::TEXT, []],             // used, but a string (D-6)
        ]);
        $col = function (string $name) use ($table): CustomColumn {
            return CustomColumn::getEloquent($name, CustomTable::getEloquent($table->table_name));
        };

        $list = $this->makeView($table, ViewKindType::DEFAULT);
        DB::table('custom_view_sorts')->insert(['custom_view_id' => $list, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $col('sorted')->id, 'sort' => 1, 'priority' => 1]);
        DB::table('custom_view_sorts')->insert(['custom_view_id' => $list, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $col('text')->id, 'sort' => 1, 'priority' => 2]);
        DB::table('custom_view_filters')->insert(['custom_view_id' => $list, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $col('filtered')->id, 'view_filter_condition' => 1]);
        // a column of a list view is only displayed: not a reason for an index
        DB::table('custom_view_columns')->insert(['suuid' => short_uuid(), 'custom_view_id' => $list, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $col('unused')->id, 'order' => 1, 'options' => '{}']);
        $aggregate = $this->makeView($table, ViewKindType::AGGREGATE);
        DB::table('custom_view_columns')->insert(['suuid' => short_uuid(), 'custom_view_id' => $aggregate, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $col('grouped')->id, 'order' => 1, 'options' => '{}']);
        DB::table('custom_view_summaries')->insert(['suuid' => short_uuid(), 'custom_view_id' => $aggregate, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $col('summed')->id, 'view_summary_condition' => SummaryCondition::SUM, 'options' => '{}']);
        System::clearCache();

        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($table->table_name);
        $plan = $this->candidates($table);

        $this->assertSame('candidate', $plan['sorted']['status']);
        $this->assertSame(['sort'], $plan['sorted']['used_by']);
        $this->assertSame('sort', $plan['sorted']['source'], 'a sorted column is indexed like the search index');
        $this->assertSame('candidate', $plan['searched']['status']);
        $this->assertSame('setting', $plan['searched']['source']);
        $this->assertSame('view', $plan['filtered']['source']);
        $this->assertSame('candidate', $plan['filtered']['status']);
        $this->assertSame(['filter'], $plan['filtered']['used_by']);
        $this->assertSame('candidate', $plan['summed']['status']);
        $this->assertSame(['summary'], $plan['summed']['used_by']);
        $this->assertSame('candidate', $plan['grouped']['status']);
        $this->assertSame(['group'], $plan['grouped']['used_by']);
        $this->assertSame('excluded_not_routed', $plan['text']['status'], 'a string stays on the JSON shadow (D-6)');
        $this->assertArrayNotHasKey('unused', $plan, 'a column that is only displayed is not a candidate');

        // the budget still bounds them: one index is made per call, until the budget is spent
        $indexer = app(StorageAutoIndexer::class);
        $before = $this->secondaryIndexes($table);
        $result = $indexer->runOnce($table);
        $this->assertSame('created', $result['outcome']);
        $this->assertSame($before + 1, $this->secondaryIndexes($table));

        config(['exment.storage_auto_index_budget' => $before + 1]);
        $result = $indexer->runOnce($table);
        $this->assertNotSame('created', $result['outcome'], 'the budget is spent');
        $this->assertSame($before + 1, $this->secondaryIndexes($table));
        $this->assertNotNull(PhysicalNaming::stagingColumn($col('sorted')));
    }

    /**
     * ISS00064 H-21: no budget is configured (the default), and the converted table must still have the indexes
     * the user turned on: a selective filter on a 1,000,000-row table went from 0.009 s to 1.4 s without them.
     * The columns a view sorts by get theirs too (2026-12-10: a sort of 1,000,000 rows without one took 2-4 s);
     * the columns a view only filters by stay behind the budget.
     */
    public function testWithoutABudgetTheColumnsOfTheIndexSettingStillGetTheirIndexes(): void
    {
        $this->assertNull(config('exment.storage_auto_index_budget'), 'the default: no budget');
        $table = $this->newTable('hyb_own_' . substr(md5((string)microtime(true)), 0, 8), [
            ['filtered', ColumnType::INTEGER, []], // only a view filters by it
            ['sorted', ColumnType::INTEGER, []],   // only a view sorts by it (before the others: made after them)
            ['searched', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['day', ColumnType::DATE, ['index_enabled' => '1']],
        ]);
        $col = function (string $name) use ($table): CustomColumn {
            return CustomColumn::getEloquent($name, CustomTable::getEloquent($table->table_name));
        };
        $list = $this->makeView($table, ViewKindType::DEFAULT);
        DB::table('custom_view_sorts')->insert(['custom_view_id' => $list, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $col('sorted')->id, 'sort' => 1, 'priority' => 1]);
        DB::table('custom_view_filters')->insert(['custom_view_id' => $list, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $col('filtered')->id, 'view_filter_condition' => 1]);
        System::clearCache();

        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($table->table_name);
        $db = getDBTableName($table);
        $indexer = app(StorageAutoIndexer::class);

        $plan = $indexer->plan($table);
        $this->assertTrue($plan['enabled'], 'the columns of the index setting are enough to enable it');
        $this->assertNull($plan['budget']);

        $created = [];
        for ($i = 0; $i < 5; $i++) {
            $result = $indexer->runOnce($table);
            if ($result['outcome'] !== 'created') {
                $this->assertSame(['skipped', 'nothing_to_create'], [$result['outcome'], $result['reason']], 'the filtered column waits for a budget');
                break;
            }
            $created[] = $result['index_name'];
        }
        $names = array_map(function ($i) {
            return (string)$i['name'];
        }, Schema::getIndexes($db));
        $expected = [PhysicalNaming::stagingIndex($col('searched')), PhysicalNaming::stagingIndex($col('day')), PhysicalNaming::stagingIndex($col('sorted'))];
        $this->assertSame($expected, $created, 'the indexes of the setting, then the sorted column');
        foreach ($expected as $name) {
            $this->assertContains($name, $names);
        }
        $this->assertNotContains(PhysicalNaming::stagingIndex($col('filtered')), $names, 'no budget: no index for a column a view only filters by');

        // with a budget the filtered column gets its index too
        config(['exment.storage_auto_index_budget' => 40]);
        $result = $indexer->runOnce($table);
        $this->assertSame(['created', PhysicalNaming::stagingIndex($col('filtered'))], [$result['outcome'], $result['index_name']]);
    }

    /** exment.storage_auto_index_sort_columns = false: a sorted column waits for a budget, as before 2026-12-10. */
    public function testTheSortedColumnsCanWaitForABudget(): void
    {
        config(['exment.storage_auto_index_sort_columns' => false]);
        $table = $this->newTable('hyb_srt_' . substr(md5((string)microtime(true)), 0, 8), [
            ['sorted', ColumnType::INTEGER, []],
        ]);
        $sorted = CustomColumn::getEloquent('sorted', CustomTable::getEloquent($table->table_name));
        $list = $this->makeView($table, ViewKindType::DEFAULT);
        DB::table('custom_view_sorts')->insert(['custom_view_id' => $list, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $sorted->id, 'sort' => 1, 'priority' => 1]);
        System::clearCache();
        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($table->table_name);
        $plan = app(StorageAutoIndexer::class)->plan($table);
        $this->assertFalse($plan['enabled']);
        $this->assertSame('view', $plan['candidates'][0]['source']);
        $result = app(StorageAutoIndexer::class)->runOnce($table);
        $this->assertSame(['skipped', 'nothing_to_create'], [$result['outcome'], $result['reason']]);
    }
}
