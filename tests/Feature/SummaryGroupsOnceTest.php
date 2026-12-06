<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * A summary view reads its groups once (ISS00064): the page and the count of the groups from one
 * GROUP BY, not a count of the groups and then the page (both read every row). More groups than
 * exment.summary_fetch_all_max: as before.
 */
class SummaryGroupsOnceTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    /**
     * Run $call and count the statements with a GROUP BY on the table.
     *
     * @return array{0: mixed, 1: string[]}
     */
    protected function groupedQueries(string $db, \Closure $call): array
    {
        $sqls = [];
        DB::listen(function ($query) use (&$sqls, $db) {
            $sql = str_replace('`', '', strtolower($query->sql));
            if (str_contains($sql, $db) && str_contains($sql, 'group by')) {
                $sqls[] = $sql;
            }
        });
        $result = $call();
        return [$result, $sqls];
    }

    public function testAGroupedPageReadsItsGroupsOnce(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $db = strtolower(getDBTableName($table));
        $query = fn () => $table->getValueModel()->query()->selectRaw('created_user_id, count(*) as c')->groupBy('created_user_id')->orderBy('created_user_id');
        $groups = count($query()->get()->all());
        $this->assertGreaterThan(1, $groups, 'the test data has rows of more than one user');

        // once: no "count(*) ... from (...)"
        [$page, $sqls] = $this->groupedQueries($db, fn () => $query()->paginate(1, ['*'], 'page', 2));
        $this->assertCount(1, $sqls, implode("\n", $sqls));
        $this->assertStringNotContainsString('aggregate', $sqls[0]);
        $this->assertSame($groups, $page->total());
        $this->assertCount(1, $page->items());
        $this->assertSame($query()->get()->values()[1]->created_user_id, $page->items()[0]->created_user_id, 'the second group on page 2');

        // more groups than the setting: the read of up to max + 1 groups, then counted and the
        // page, as before (a summary of that many groups is rare; the setting can be raised)
        config(['exment.summary_fetch_all_max' => 1]);
        [$page, $sqls] = $this->groupedQueries($db, fn () => $query()->paginate(1, ['*'], 'page', 2));
        $this->assertCount(3, $sqls);
        $this->assertStringContainsString('limit 2', $sqls[0]);
        $this->assertStringContainsString('aggregate', $sqls[1]);
        $this->assertSame($groups, $page->total());
        $this->assertSame($query()->get()->values()[1]->created_user_id, $page->items()[0]->created_user_id);
    }

    public function testASummaryViewReadsItsGroupsOnce(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $this->assertNotNull($table);
        $view = CustomView::query()->where('custom_table_id', $table->id)->where('view_kind_type', \Exceedone\Exment\Enums\ViewKindType::AGGREGATE)->first();
        $this->assertNotNull($view, 'the test data has a summary view');
        $db = strtolower(getDBTableName($table));
        [$response, $sqls] = $this->groupedQueries($db, fn () => $this->get(admin_url('data/' . $table->table_name) . '?view=' . $view->suuid, ['X-Requested-With' => 'XMLHttpRequest']));
        $response->assertOk();
        $this->assertCount(1, $sqls, implode("\n", $sqls));
    }
}
