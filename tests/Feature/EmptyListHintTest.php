<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A data list with no row says what to do next (Grid\EmptyListHint):
 * "no data yet" and the "New" button for a user who may create, the sentence alone for a
 * user who may only read, "nothing matches" and "clear the conditions" under a search or a
 * filter, and nothing on a list with rows.
 *
 * The rows a test deletes are rolled back.
 */
class EmptyListHintTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** user2 may edit all the data of this table */
    protected const TABLE_EDIT = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;
    /** user2 may only read the data of this table */
    protected const TABLE_VIEW = TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        System::clearRequestSession();
        parent::tearDown();
    }

    /**
     * A new PHP process serves every request in production; here every request gets new
     * controllers (they read the table from the request when they are made) and an empty
     * request cache.
     *
     * @param string $method
     * @param string $uri
     * @param array<mixed> $parameters
     * @param array<mixed> $cookies
     * @param array<mixed> $files
     * @param array<mixed> $server
     * @param string|null $content
     * @return TestResponse<Response>
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        System::clearRequestSession();
        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    protected function login(string $id): void
    {
        $this->be(LoginUser::findOrFail($id));
        System::clearRequestSession();
    }

    protected function table(string $table_name): CustomTable
    {
        System::clearRequestSession();
        $table = CustomTable::getEloquent($table_name);
        $this->assertNotNull($table, $table_name);
        return $table;
    }

    /**
     * The key of the request of the filter of the column odd_even (a text column with an index):
     * the name of its index column, as ItemTrait::setAdminFilter() names the filter.
     */
    protected function filterKey(string $table_name): string
    {
        $column = CustomColumn::getEloquent('odd_even', $this->table($table_name));
        $this->assertNotNull($column);
        return strval($column->getIndexColumnName());
    }

    protected function deleteAllRows(string $table_name): void
    {
        \DB::table(getDBTableName($this->table($table_name)))->delete();
    }

    /**
     * The list on the "all data" view (a view with no condition of its own).
     *
     * @param string $table_name
     * @param array<string, mixed> $query
     * @return TestResponse<Response>
     */
    protected function openList(string $table_name, array $query = []): TestResponse
    {
        $view = CustomView::getAllData($this->table($table_name));
        $query = array_merge(['view' => $view->suuid], $query);
        return $this->get(admin_url('data/' . $table_name) . '?' . http_build_query($query))->assertOk();
    }

    public function testAnEmptyListOffersNewToAUserWhoMayCreate(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertTrue($this->table(static::TABLE_EDIT)->enableCreate(true) === true, 'user2 may create in ' . static::TABLE_EDIT);
        $this->deleteAllRows(static::TABLE_EDIT);

        $this->openList(static::TABLE_EDIT)
            ->assertSee('exm-empty-list', false)
            ->assertSee(exmtrans('custom_value.empty_list.no_data'))
            ->assertSee(exmtrans('custom_value.empty_list.create_guide', ['new' => trans('admin.new')]))
            ->assertSee('href="' . e(admin_url('data/' . static::TABLE_EDIT . '/create')) . '" class="btn btn-sm btn-success exm-empty-list-create"', false)
            ->assertDontSee('exm-empty-list-clear', false)
            ->assertDontSee(exmtrans('custom_value.empty_list.no_match'));
    }

    public function testAnEmptyListHasNoNewForAUserWhoMayOnlyRead(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertFalse($this->table(static::TABLE_VIEW)->enableCreate(true) === true, 'user2 may not create in ' . static::TABLE_VIEW);
        $this->deleteAllRows(static::TABLE_VIEW);

        $this->openList(static::TABLE_VIEW)
            ->assertSee('exm-empty-list', false)
            ->assertSee(exmtrans('custom_value.empty_list.no_data'))
            ->assertDontSee('exm-empty-list-create', false)
            ->assertDontSee(exmtrans('custom_value.empty_list.create_guide', ['new' => trans('admin.new')]))
            ->assertDontSee('exm-empty-list-clear', false);
    }

    public function testAFreeWordThatMatchesNothingOffersToClearIt(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);

        $response = $this->openList(static::TABLE_EDIT, ['query' => 'no-such-word-zzz-s14', 'per_page' => '10']);
        $response->assertSee('exm-empty-list', false)
            ->assertSee(exmtrans('custom_value.empty_list.no_match'))
            ->assertSee(exmtrans('custom_value.empty_list.clear_filter'))
            ->assertDontSee(exmtrans('custom_value.empty_list.no_data'))
            // a search that found nothing is not the place to add data
            ->assertDontSee('exm-empty-list-create', false);

        // the link: the same list (the view, the rows per page) without the word
        $this->assertSame(1, preg_match('/<a href="([^"]*)" class="btn btn-sm btn-default exm-empty-list-clear"/', strval($response->getContent()), $m));
        $url = html_entity_decode($m[1] ?? '');
        $this->assertStringStartsWith(admin_url('data/' . static::TABLE_EDIT) . '?', $url);
        $query = [];
        parse_str(strval(parse_url($url, PHP_URL_QUERY)), $query);
        $this->assertArrayNotHasKey('query', $query);
        $this->assertArrayHasKey('view', $query);
        $this->assertSame('10', $query['per_page'] ?? null);
    }

    public function testAFilterThatMatchesNothingOffersToClearIt(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);

        $key = $this->filterKey(static::TABLE_EDIT);
        $response = $this->openList(static::TABLE_EDIT, ['execute_filter' => '1', $key => 'no-such-value-zzz-s14']);
        $response->assertSee('exm-empty-list', false)
            ->assertSee(exmtrans('custom_value.empty_list.no_match'))
            ->assertDontSee(exmtrans('custom_value.empty_list.no_data'))
            ->assertDontSee('exm-empty-list-create', false);

        $this->assertSame(1, preg_match('/<a href="([^"]*)" class="btn btn-sm btn-default exm-empty-list-clear"/', strval($response->getContent()), $m));
        $query = [];
        parse_str(strval(parse_url(html_entity_decode($m[1] ?? ''), PHP_URL_QUERY)), $query);
        $this->assertArrayNotHasKey($key, $query);
        $this->assertArrayNotHasKey('execute_filter', $query);
        $this->assertArrayHasKey('view', $query);
    }

    public function testAListWithRowsHasNoHint(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->openList(static::TABLE_EDIT)->assertDontSee('exm-empty-list', false);

        // a filter that matches rows: none either
        $this->openList(static::TABLE_EDIT, ['execute_filter' => '1', $this->filterKey(static::TABLE_EDIT) => 'odd'])
            ->assertDontSee('exm-empty-list', false);

        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->openList(static::TABLE_VIEW)->assertDontSee('exm-empty-list', false);
    }
}
