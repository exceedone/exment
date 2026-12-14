<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\ListOrder;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\Support\DriverSql;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The order of a list of data nobody sorted (ISS02977): a new row was not on page 1 of the
 * default view (it had no ORDER BY). Now it is sorted by id, newest first unless the system
 * setting says oldest first, and every page of the data is sorted by id last.
 */
class ListOrderTest extends FeatureTestBase
{
    use DatabaseTransactions;
    use DriverSql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    protected function table(): CustomTable
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->assertNotNull($table);
        // more rows than one page, so the place of a new row shows
        $this->assertGreaterThan(20, $table->getValueModel()->count());
        return $table;
    }

    /**
     * A new row, then page 1 of the list of the default view (no sort): the ids on the page.
     *
     * @return array{0: int, 1: array<int, int>, 2: string} the new id, the ids of page 1, the page
     */
    protected function newRowAndPageOne(CustomTable $table): array
    {
        $row = $table->getValueModel();
        $row->setValue('text', 'iss2977 ' . uniqid());
        $row->save();
        System::clearRequestSession();
        $html = strval($this->get(admin_url('data/' . $table->table_name), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent());
        preg_match_all('#data-id="(\d+)"#', $html, $match);
        $ids = array_values(array_unique(array_map('intval', $match[1])));
        return [intval($row->id), $ids, $html];
    }

    public function testNewestFirstByDefault(): void
    {
        System::grid_default_order(null);
        System::clearCache();
        $this->assertSame(ListOrder::NEWEST, ListOrder::direction());
        $table = $this->table();

        [$id, $ids] = $this->newRowAndPageOne($table);
        $this->assertSame($id, $ids[0]);
        $sorted = $ids;
        rsort($sorted);
        $this->assertSame($sorted, $ids);
    }

    public function testOldestFirstWhenTheSettingSaysSo(): void
    {
        System::grid_default_order(ListOrder::OLDEST);
        System::clearCache();
        $this->assertSame(ListOrder::OLDEST, ListOrder::direction());
        $table = $this->table();

        [$id, $ids] = $this->newRowAndPageOne($table);
        $this->assertNotContains($id, $ids);
        $this->assertSame(intval($table->getValueModel()->query()->min('id')), $ids[0]);
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids);
    }

    public function testASortOfTheHeaderWinsAndTheIdComesLast(): void
    {
        $table = $this->table();
        $db = getDBTableName($table);
        // an object, not an array by reference: PHPStan reads such an array as always empty
        /** @var \ArrayObject<int, string> $sqls */
        $sqls = new \ArrayObject();
        DB::listen(function ($query) use ($sqls, $db) {
            if (str_contains($query->sql, $db) && str_contains($query->sql, static::sqlServer() ? ' top ' : 'limit')) {
                $sqls->append($query->sql);
            }
        });
        $this->get(admin_url('data/' . $table->table_name) . '?' . http_build_query(['_sort' => ['column' => 'created_at', 'type' => -1]]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->assertGreaterThan(0, $sqls->count());
        $sql = str_replace(['`', '[', ']'], '', strval($sqls[0]));
        // the id in the direction of the sort: MySQL can then read an index of the column backwards
        $this->assertStringContainsString('order by created_at desc, ' . $db . '.id desc', $sql);
        $this->assertStringNotContainsString($db . '.id asc', $sql);

        // ascending: the id ascending
        $sqls->exchangeArray([]);
        $this->get(admin_url('data/' . $table->table_name) . '?' . http_build_query(['_sort' => ['column' => 'created_at', 'type' => 1]]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->assertGreaterThan(0, $sqls->count());
        $this->assertStringContainsString('order by created_at asc, ' . $db . '.id asc', str_replace(['`', '[', ']'], '', strval($sqls[0])));
    }

    public function testTheSettingIsOnThePageOfTheSystem(): void
    {
        $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertSee('grid_default_order', false)
            ->assertSee(exmtrans('system.grid_default_order_options.desc'));
    }
    /**
     * The SQL of the page of the list (with "limit") of a request.
     */
    protected function pageSql(string $url): string
    {
        $db = getDBTableName($this->table());
        $sqls = [];
        DB::listen(function ($query) use (&$sqls, $db) {
            if (str_contains($query->sql, $db) && str_contains($query->sql, static::sqlServer() ? ' top ' : 'limit')) {
                $sqls[] = $query->sql;
            }
        });
        System::clearRequestSession();
        $this->get($url, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->assertNotEmpty($sqls);
        return str_replace(['`', '[', ']'], '', $sqls[0]);
    }

    /** An indexed column of the table (its sorts go through orderByRaw). */
    protected function indexedColumn(CustomTable $table): \Exceedone\Exment\Model\CustomColumn
    {
        $column = $table->custom_columns->first(fn ($c) => $c->index_enabled);
        $this->assertNotNull($column);
        return $column;
    }

    /**
     * A view of the table with the column (and its sort, when $sort is given).
     */
    protected function viewWith(CustomTable $table, \Exceedone\Exment\Model\CustomColumn $column, ?int $sort): \Exceedone\Exment\Model\CustomView
    {
        $view = \Exceedone\Exment\Model\CustomView::create([
            'custom_table_id' => $table->id, 'view_view_name' => 'sort desc ' . uniqid(),
            'view_type' => \Exceedone\Exment\Enums\ViewType::SYSTEM, 'view_kind_type' => \Exceedone\Exment\Enums\ViewKindType::DEFAULT, 'options' => [],
        ]);
        $viewColumn = new \Exceedone\Exment\Model\CustomViewColumn();
        $viewColumn->custom_view_id = $view->id;
        $viewColumn->view_column_type = \Exceedone\Exment\Enums\ConditionType::COLUMN;
        $viewColumn->view_column_table_id = $table->id;
        $viewColumn->view_column_target_id = $column->id;
        $viewColumn->order = 1;
        $viewColumn->save();
        if (!is_null($sort)) {
            $viewSort = new \Exceedone\Exment\Model\CustomViewSort();
            $viewSort->custom_view_id = $view->id;
            $viewSort->view_column_type = \Exceedone\Exment\Enums\ConditionType::COLUMN;
            $viewSort->view_column_table_id = $table->id;
            $viewSort->view_column_target_id = $column->id;
            $viewSort->sort = $sort;
            $viewSort->priority = 1;
            $viewSort->save();
        }
        System::clearCache();
        return $view;
    }

    public function testTheSortOfAViewPutsTheIdInItsDirection(): void
    {
        $table = $this->table();
        $db = getDBTableName($table);
        $view = $this->viewWith($table, $this->indexedColumn($table), -1);

        // the sort of the view is an orderByRaw("... desc"): the id goes desc after it
        $sql = $this->pageSql(admin_url('data/' . $table->table_name) . '?view=' . $view->suuid);
        $this->assertMatchesRegularExpression('/ desc, ' . preg_quote($db . '.id', '/') . ' desc/', $sql);
        $this->assertStringNotContainsString($db . '.id asc', $sql);
    }

    public function testTheSortOfAHeaderOfAViewColumnPutsTheIdInItsDirection(): void
    {
        $table = $this->table();
        $db = getDBTableName($table);
        $column = $this->indexedColumn($table);
        // a view with the column and no sort: its header has DefaultGrid's sortCallback, which sorts
        // through orderByCustomViewColumn() (orderByRaw), not the plain orderBy() of the grid
        $view = $this->viewWith($table, $column, null);
        $this->assertSame([$column->id], $view->custom_view_columns()->pluck('view_column_target_id')->map(fn ($id) => intval($id))->all(), 'the column is a column of the view');
        // the name the header of the column sends (DefaultGrid: sortName = the item's getSortName())
        $sortName = \Exceedone\Exment\ColumnItems\CustomItem::getItem($column)->getSortName();
        foreach ([-1 => 'desc', 1 => 'asc'] as $type => $direction) {
            $sql = $this->pageSql(admin_url('data/' . $table->table_name) . '?' . http_build_query(['view' => $view->suuid, '_sort' => ['column' => $sortName, 'type' => $type]]));
            $this->assertMatchesRegularExpression('/ ' . $direction . ', ' . preg_quote($db . '.id', '/') . ' ' . $direction . '/', $sql, $direction);
        }
    }

    /**
     * The sorts by id in each ORDER BY of the SQL (quotes taken off before).
     *
     * @return array<int, int> for each ORDER BY: how many times the id of the table is in it
     */
    protected static function idSortsPerOrderBy(string $sql, string $db): array
    {
        preg_match_all('/order by (.*?)(?= limit| offset| fetch|\)|$)/i', $sql, $match);
        $counts = [];
        foreach ($match[1] as $clause) {
            $counts[] = intval(preg_match_all('/(^|[\s,])(' . preg_quote($db, '/') . '\.)?id( (asc|desc))?(?=,|\s|$)/i', $clause));
        }
        return $counts;
    }

    /**
     * A view sorted by the id (a system column): the id once in ORDER BY, not once more after it.
     * SQL Server refused the list ("A column has been specified more than once in the order by
     * list"); the dashboard box of a list and the list of the data read the page the same way.
     */
    public function testTheSortOfAViewByIdIsNotRepeated(): void
    {
        $table = $this->table();
        $db = getDBTableName($table);
        $view = $this->viewWith($table, $this->indexedColumn($table), null);
        $viewSort = new \Exceedone\Exment\Model\CustomViewSort();
        $viewSort->custom_view_id = $view->id;
        $viewSort->view_column_type = \Exceedone\Exment\Enums\ConditionType::SYSTEM;
        $viewSort->view_column_table_id = $table->id;
        $viewSort->view_column_target_id = array_get(\Exceedone\Exment\Enums\SystemColumn::getOption(['name' => 'id']), 'id');
        $viewSort->sort = -1;
        $viewSort->priority = 1;
        $viewSort->save();
        System::clearCache();

        $sql = $this->pageSql(admin_url('data/' . $table->table_name) . '?view=' . $view->suuid);
        $counts = static::idSortsPerOrderBy($sql, $db);
        $this->assertNotEmpty($counts, $sql);
        foreach ($counts as $count) {
            $this->assertSame(1, $count, $sql);
        }
        $this->assertStringContainsString('order by ' . $db . '.id desc', $sql);
        $this->assertStringNotContainsString($db . '.id asc', $sql);
    }

    /**
     * The sort by id the page adds (ExtendedBuilder::orderByIdLast()) is left out when the query is
     * sorted by the id already: qualified or not, quoted for MySQL or SQL Server, in either
     * direction, raw or not. Any other sort still gets the id after it, as before.
     */
    public function testTheIdIsAddedOnlyWhenTheQueryIsNotSortedByIt(): void
    {
        $table = $this->table();
        $db = getDBTableName($table);
        $addId = function ($query) use ($db): array {
            $method = new \ReflectionMethod($query, 'orderByIdLast');
            $method->invoke($query, $db);
            return (array)$query->getQuery()->orders;
        };

        $sorted = [
            fn ($q) => $q->orderByRaw("[{$db}].[id] desc"),
            fn ($q) => $q->orderByRaw("`{$db}`.`id` asc"),
            fn ($q) => $q->orderByRaw('"' . $db . '"."id" DESC'),
            fn ($q) => $q->orderByRaw('[id] desc'),
            fn ($q) => $q->orderByRaw("{$db}.created_at desc, {$db}.id desc"),
            fn ($q) => $q->orderBy('id', 'desc'),
            fn ($q) => $q->orderBy("{$db}.id"),
            fn ($q) => $q->orderBy(new \Illuminate\Database\Query\Expression("[{$db}].[id]"), 'desc'),
        ];
        foreach ($sorted as $index => $sort) {
            $query = $table->getValueModel()::query();
            $sort($query);
            $before = (array)$query->getQuery()->orders;
            $this->assertSame($before, $addId($query), "case {$index}: the id is not added again");
            $this->assertTrue(\Exceedone\Exment\Database\Eloquent\ExtendedBuilder::sortsById($query, $db), "case {$index}");
        }

        // not the id: the id comes last, in the direction of the last sort
        $notId = [
            [fn ($q) => $q->orderByRaw("[{$db}].[idx] desc"), 'desc'],
            [fn ($q) => $q->orderByRaw("{$db}.parent_id asc"), 'asc'],
            [fn ($q) => $q->orderBy('created_at', 'desc'), 'desc'],
            [fn ($q) => $q, 'asc'],
        ];
        foreach ($notId as $index => [$sort, $direction]) {
            $query = $table->getValueModel()::query();
            $sort($query);
            $this->assertFalse(\Exceedone\Exment\Database\Eloquent\ExtendedBuilder::sortsById($query, $db), "case {$index}");
            $orders = $addId($query);
            $last = end($orders);
            $this->assertSame("{$db}.id", array_get($last, 'column'), "case {$index}");
            $this->assertSame($direction, array_get($last, 'direction'), "case {$index}");
        }
    }
}
