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
 * views of the table filter, summarize and group by (ISS00064 H-14). A view sort counts only for a column Exment
 * sorts by (CustomItem::sortable(): the index setting on), which is planned through the setting anyway: a sort on
 * any other column is never applied (ColumnItem::setQuerySort), so it plans no index. ISOLATED test database
 * only; NOT transactional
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

    /** @return array<int, string> */
    private function indexNames(string $db): array
    {
        return array_map(function ($i) {
            return (string)$i['name'];
        }, Schema::getIndexes($db));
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
        // the text columns as before 8.0 GA: on the JSON shadow (with exment.storage_text_on_pcol on they are indexed
        // too: StorageTextOnTypedColumnTest)
        config(['exment.storage_text_on_pcol' => false]);
        config(['exment.storage_auto_index_budget' => 40]);
        $table = $this->newTable('hyb_idx_' . substr(md5((string)microtime(true)), 0, 8), [
            ['sorted', ColumnType::INTEGER, []],        // a view sorts by it, but it is not sortable: never applied
            ['sortedidx', ColumnType::INTEGER, ['index_enabled' => '1']], // a view sorts by it, and it is sortable
            ['searched', ColumnType::INTEGER, ['index_enabled' => '1']], // the index setting is on
            ['unused', ColumnType::INTEGER, []],        // nothing uses it
            ['filtered', ColumnType::DATE, []],         // a view filters by it
            ['summed', ColumnType::DECIMAL, []],        // an aggregate view summarizes it
            ['grouped', ColumnType::INTEGER, []],       // an aggregate view groups by it
            ['text', ColumnType::TEXT, []],             // a view filters by it, but a string (D-6)
        ]);
        $col = function (string $name) use ($table): CustomColumn {
            return CustomColumn::getEloquent($name, CustomTable::getEloquent($table->table_name));
        };

        $list = $this->makeView($table, ViewKindType::DEFAULT);
        DB::table('custom_view_sorts')->insert(['custom_view_id' => $list, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $col('sorted')->id, 'sort' => 1, 'priority' => 1]);
        DB::table('custom_view_sorts')->insert(['custom_view_id' => $list, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $col('sortedidx')->id, 'sort' => 1, 'priority' => 2]);
        DB::table('custom_view_filters')->insert(['custom_view_id' => $list, 'view_column_type' => 0, 'view_column_table_id' => $table->id, 'view_column_target_id' => $col('text')->id, 'view_filter_condition' => 1]);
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

        $this->assertArrayNotHasKey('sorted', $plan, 'a view sort on a column without the index setting is never applied: no index');
        $this->assertSame(['candidate', 'setting', ['sort']], [$plan['sortedidx']['status'], $plan['sortedidx']['source'], $plan['sortedidx']['used_by']], 'a sortable sorted column: through its setting, the sort kept for the shape');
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
     * A view sort on a column without the index setting is never applied, so that column gets none, with or
     * without a budget; the columns a view only filters by stay behind the budget.
     */
    public function testWithoutABudgetTheColumnsOfTheIndexSettingStillGetTheirIndexes(): void
    {
        $this->assertNull(config('exment.storage_auto_index_budget'), 'the default: no budget');
        $table = $this->newTable('hyb_own_' . substr(md5((string)microtime(true)), 0, 8), [
            ['filtered', ColumnType::INTEGER, []], // only a view filters by it
            ['sorted', ColumnType::INTEGER, []],   // only a view sorts by it, but it is not sortable: no index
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
        $names = $this->indexNames($db);
        $expected = [PhysicalNaming::stagingIndex($col('searched')), PhysicalNaming::stagingIndex($col('day'))];
        $this->assertSame($expected, $created, 'the indexes of the setting only');
        foreach ($expected as $name) {
            $this->assertContains($name, $names);
        }
        $this->assertNotContains(PhysicalNaming::stagingIndex($col('filtered')), $names, 'no budget: no index for a column a view only filters by');

        // with a budget the filtered column gets its index too
        config(['exment.storage_auto_index_budget' => 40]);
        $result = $indexer->runOnce($table);
        $this->assertSame(['created', PhysicalNaming::stagingIndex($col('filtered'))], [$result['outcome'], $result['index_name']]);
        $result = $indexer->runOnce($table);
        $this->assertSame(['skipped', 'nothing_to_create'], [$result['outcome'], $result['reason']], 'not even with a budget for the unsortable sorted column');
        $this->assertNotContains(PhysicalNaming::stagingIndex($col('sorted')), $this->indexNames($db));
    }

    /** A view sort on a column without the index setting plans nothing, even with a budget: Exment skips that sort. */
    public function testASortOnAnUnsortableColumnPlansNoIndex(): void
    {
        config(['exment.storage_auto_index_budget' => 40]);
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
        $this->assertSame([], $plan['candidates']);
        $result = app(StorageAutoIndexer::class)->runOnce($table);
        $this->assertSame(['skipped', 'nothing_to_create'], [$result['outcome'], $result['reason']]);
    }
}
