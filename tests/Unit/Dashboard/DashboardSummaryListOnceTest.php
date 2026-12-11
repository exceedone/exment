<?php

namespace Exceedone\Exment\Tests\Unit\Dashboard;

use Exceedone\Exment\DashboardBoxItems\ListItem;
use Exceedone\Exment\Enums\DashboardBoxType;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\Unit\Dashboard\Support\DashboardBoxFixtures;
use Exceedone\Exment\Tests\Unit\Security\SecurityRegressionTestCase;
use Illuminate\Support\Facades\DB;

/**
 * A list box of a summary view runs its GROUP BY once (ISS03038): the page and the count of the
 * groups come from one read, as on the list page of the view (ExtendedBuilder::paginateGroupsOnce()).
 * The box gave paginate() a count of its own, so the GROUP BY ran twice - once inside
 * "select count(*) from (...)", once for the page - each a read of every row of the table.
 * The box draws the same.
 *
 * Uses the test data (all_columns_table_fortest); the views made here are rolled back.
 */
class DashboardSummaryListOnceTest extends SecurityRegressionTestCase
{
    use DashboardBoxFixtures;

    public function test_a_list_box_of_a_summary_view_groups_once(): void
    {
        $this->asAdmin();
        $table = $this->table();
        $date = $this->column('date');
        $integer = $this->column('integer');

        // grouped by the month of a date, as the box of the report
        [$viewId, $columnId] = $this->aggregateView($table->id, $date->id, $integer->id);
        DB::table('custom_view_columns')->where('id', $columnId)->update(['options' => json_encode(['view_group_condition' => 'ym'])]);
        System::clearRequestSession();

        $options = ['target_table_id' => $table->id, 'target_view_id' => $viewId, 'pager_count' => 1];
        [$html, $queries] = $this->render(new ListItem($this->box(DashboardBoxType::LIST, $options)));
        // the way it was: the count given to paginate()
        [$before, $beforeQueries] = $this->render(new class ($this->box(DashboardBoxType::LIST, $options)) extends ListItem {
            protected static function isGrouped($query): bool
            {
                return false;
            }
        });

        $db = strtolower(getDBTableName($table));
        $grouped = function (array $queries) use ($db): array {
            return array_values(array_filter($queries, function ($sql) use ($db) {
                $sql = str_replace(['`', '"', '[', ']'], '', strtolower($sql));
                return str_contains($sql, $db) && str_contains($sql, 'group by');
            }));
        };

        $this->assertCount(1, $grouped($queries), implode("\n", $grouped($queries)));
        $this->assertStringNotContainsString('aggregate_table', strtolower($grouped($queries)[0]), 'no count of the groups');
        $this->assertCount(2, $grouped($beforeQueries), 'before: the count and the page');
        $this->assertSame($before, $html, 'the box draws the same (its rows and its page links)');
    }
}
