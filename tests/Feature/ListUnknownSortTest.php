<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewColumn;
use Exceedone\Exment\Model\CustomViewSort;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * A list of data asked to sort by something that is not a column of the list
 * (`_sort[column]=ckey_...`, the key of a header cell): the list is shown in
 * the order it has without a sort, not stopped by an SQL error
 * ("Unknown column 'ckey_...'"). A sort by a column of the list or of the
 * table still sorts.
 */
class ListUnknownSortTest extends FeatureTestBase
{
    use DatabaseTransactions;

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
        return $table;
    }

    /**
     * Every SQL of the request on the table, and the one that reads the page.
     *
     * @param array<string, mixed> $query
     * @return array{0: array<int, string>, 1: string} all the SQL, the SQL of the page (quotes taken off)
     */
    protected function listSql(CustomTable $table, array $query): array
    {
        $db = getDBTableName($table);
        /** @var \ArrayObject<int, string> $sqls */
        $sqls = new \ArrayObject();
        DB::listen(function ($q) use ($sqls, $db) {
            if (str_contains($q->sql, $db)) {
                $sqls->append($q->sql);
            }
        });
        System::clearRequestSession();
        $this->get(admin_url('data/' . $table->table_name) . '?' . http_build_query($query), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk();
        $all = $sqls->getArrayCopy();
        $page = '';
        foreach ($all as $sql) {
            if (preg_match('/ limit | top /i', $sql . ' ')) {
                $page = str_replace(['`', '[', ']', '"'], '', $sql);
                break;
            }
        }
        $this->assertNotSame('', $page, 'the page was read');
        return [$all, $page];
    }

    protected function indexedColumn(CustomTable $table): CustomColumn
    {
        $column = $table->custom_columns->first(fn ($c) => $c->index_enabled);
        $this->assertNotNull($column);
        return $column;
    }

    /**
     * A view with one column, sorted by it when $sort is given.
     *
     * @return array{0: CustomView, 1: CustomViewColumn}
     */
    protected function viewWithColumn(CustomTable $table, CustomColumn $column, ?int $sort): array
    {
        $view = CustomView::create([
            'custom_table_id' => $table->id, 'view_view_name' => 'unknown sort ' . uniqid(),
            'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::DEFAULT, 'options' => [],
        ]);
        $viewColumn = new CustomViewColumn();
        $viewColumn->custom_view_id = $view->id;
        $viewColumn->view_column_type = ConditionType::COLUMN;
        $viewColumn->view_column_table_id = $table->id;
        $viewColumn->view_column_target_id = $column->id;
        $viewColumn->order = 1;
        $viewColumn->save();
        if (!is_null($sort)) {
            $viewSort = new CustomViewSort();
            $viewSort->custom_view_id = $view->id;
            $viewSort->view_column_type = ConditionType::COLUMN;
            $viewSort->view_column_table_id = $table->id;
            $viewSort->view_column_target_id = $column->id;
            $viewSort->sort = $sort;
            $viewSort->priority = 1;
            $viewSort->save();
        }
        System::clearCache();
        return [$view, $viewColumn->fresh() ?? $viewColumn];
    }

    /**
     * @param array<int, string> $sqls
     */
    protected function assertNoSqlHas(array $sqls, string $text): void
    {
        foreach ($sqls as $sql) {
            $this->assertStringNotContainsString($text, $sql);
        }
    }

    public function testTheKeyOfAHeaderCellIsNotASort(): void
    {
        $table = $this->table();
        $db = getDBTableName($table);
        [$view, $viewColumn] = $this->viewWithColumn($table, $this->indexedColumn($table), null);
        $ckey = Define::COLUMN_ITEM_UNIQUE_PREFIX . $viewColumn->suuid;

        foreach ([1, -1] as $type) {
            [$all, $page] = $this->listSql($table, ['view' => $view->suuid, '_sort' => ['column' => $ckey, 'type' => $type]]);
            $this->assertNoSqlHas($all, 'ckey_');
            // the order of a list nobody sorted: by id
            $this->assertMatchesRegularExpression('/order by ' . preg_quote($db . '.id', '/') . ' (asc|desc)/', $page);
        }
    }

    public function testAnyOtherUnknownNameIsNotASort(): void
    {
        $table = $this->table();
        $db = getDBTableName($table);
        foreach (['ckey_x', 'no_such_column', 'id desc, (select 1)', 'other_table.id', $db . '.no_such_column', 'no_such_column->x'] as $name) {
            [$all, $page] = $this->listSql($table, ['_sort' => ['column' => $name, 'type' => 1]]);
            $this->assertNoSqlHas($all, 'no_such_column');
            $this->assertNoSqlHas($all, 'ckey_x');
            $this->assertNoSqlHas($all, '(select 1)');
            $this->assertMatchesRegularExpression('/order by ' . preg_quote($db . '.id', '/') . ' (asc|desc)/', $page, $name);
        }
    }

    public function testAnUnknownSortKeepsTheSortOfTheView(): void
    {
        $table = $this->table();
        $db = getDBTableName($table);
        $column = $this->indexedColumn($table);
        [$view] = $this->viewWithColumn($table, $column, -1);

        [$all, $page] = $this->listSql($table, ['view' => $view->suuid, '_sort' => ['column' => 'ckey_x', 'type' => 1]]);
        $this->assertNoSqlHas($all, 'ckey_x');
        // the sort of the view (desc), then the id in its direction
        // the index column, or the typed column of a table that reads its typed columns
        $this->assertStringContainsString($column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_SORT), $page);
        $this->assertMatchesRegularExpression('/ desc, ' . preg_quote($db . '.id', '/') . ' desc/', $page);
        $this->assertStringNotContainsString($db . '.id asc', $page);
    }

    public function testAColumnOfTheListOrOfTheTableStillSorts(): void
    {
        $table = $this->table();
        $db = getDBTableName($table);
        $column = $this->indexedColumn($table);
        [$view] = $this->viewWithColumn($table, $column, null);

        // what the header of the column sends
        $sortName = \Exceedone\Exment\ColumnItems\CustomItem::getItem($column)->getSortName();
        foreach ([-1 => 'desc', 1 => 'asc'] as $type => $direction) {
            [, $page] = $this->listSql($table, ['view' => $view->suuid, '_sort' => ['column' => $sortName, 'type' => $type]]);
            $this->assertMatchesRegularExpression('/ ' . $direction . ', ' . preg_quote($db . '.id', '/') . ' ' . $direction . '/', $page, $direction);
        }

        // a column of the table, with or without the table
        foreach (['created_at', 'CREATED_AT'] as $name) {
            [, $page] = $this->listSql($table, ['_sort' => ['column' => $name, 'type' => -1]]);
            $this->assertMatchesRegularExpression('/order by (' . preg_quote($db, '/') . '\.)?created_at desc/i', $page, $name);
        }
    }
}
