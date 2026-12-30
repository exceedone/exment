<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FilterSearchType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\Linkage;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A user or organization box on a form, when the user or organization table has more rows than
 * a box loads (exment.select_table_limit_count): the box asks admin/webapi/data/{user|organization}/select
 * as the user types. A user who may enter the record but may not open the list of the users gets
 * the same rows the page lists when there are few, with the id and the label only.
 *
 * user2 is in the general role group: edit on custom_value_edit_all and pivot_table_user_org,
 * view only on custom_value_view, and nothing on the user and organization tables. Those two tables
 * let every user open them on a new site ("all users may access"); the tests turn that off.
 * Every request is sent as ajax: a refused page exits otherwise.
 */
class SelectUserAjaxForInputTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        System::clearRequestSession();
        // the boxes ask the server
        config(['exment.select_table_limit_count' => 0]);
        $this->closeUsersAndOrganizations();
    }

    /**
     * Only the role groups open the user and organization tables. Straight in the table of the
     * tables (rolled back): no event.
     */
    protected function closeUsersAndOrganizations(): void
    {
        foreach ([SystemTableName::USER, SystemTableName::ORGANIZATION] as $name) {
            $this->setAllUserFlags($name, '0');
        }
    }

    /**
     * The "all users may ..." options of a table, straight in the table of the tables (rolled back).
     */
    protected function setAllUserFlags(string $name, string $value): void
    {
        $row = DB::table('custom_tables')->where('table_name', $name)->first(['id', 'options']);
        $this->assertNotNull($row);
        $options = json_decode(strval($row->options), true);
        $options = is_array($options) ? $options : [];
        foreach (['all_user_editable_flg', 'all_user_viewable_flg', 'all_user_accessable_flg'] as $key) {
            $options[$key] = $key === 'all_user_viewable_flg' ? $value : '0';
        }
        DB::table('custom_tables')->where('id', $row->id)->update(['options' => json_encode($options)]);
        System::clearCache();
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    /**
     * Every request gets new controllers and an empty request cache, as in production.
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

    protected function table(string $name): CustomTable
    {
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    protected function column(string $table, string $column): CustomColumn
    {
        $custom_column = CustomColumn::getEloquent($column, $table);
        $this->assertInstanceOf(CustomColumn::class, $custom_column);
        return $custom_column;
    }

    /**
     * @param string $target user or organization
     * @param array<string, mixed> $query
     * @return TestResponse<Response>
     */
    protected function select(string $target, array $query): TestResponse
    {
        System::clearRequestSession();
        return $this->get(admin_url('webapi/data/' . $target . '/select') . '?' . http_build_query($query), ['X-Requested-With' => 'XMLHttpRequest']);
    }

    /**
     * Every row of every page of a search: id => text.
     *
     * @param string $target
     * @param array<string, mixed> $query
     * @return array<int|string, mixed>
     */
    protected function selectAll(string $target, array $query): array
    {
        $rows = [];
        for ($page = 1; $page <= 50; $page++) {
            $response = $this->select($target, array_merge($query, ['page' => $page]))->assertOk();
            // nothing but the id and the label
            $this->assertStringNotContainsString('@', (string) $response->getContent());
            $data = $response->json('data');
            $this->assertIsArray($data);
            foreach ($data as $row) {
                $this->assertSame(['id', 'text'], array_keys($row));
                $this->assertArrayNotHasKey($row['id'], $rows, 'a row on two pages');
                $rows[$row['id']] = $row['text'];
            }
            if (is_null($response->json('next_page_url'))) {
                return $rows;
            }
        }
        $this->fail('too many pages');
    }

    /**
     * The rows the page lists in the box when there are few (SelectTable -> CustomTable::getSelectOptions()),
     * kept to the labels a search for $q finds.
     *
     * @param CustomColumn $column
     * @param string $q
     * @param \Closure|null $filterCallback
     * @return array<int|string, mixed>
     */
    protected function pageRows(CustomColumn $column, string $q, ?\Closure $filterCallback = null): array
    {
        System::clearRequestSession();
        $options = $column->select_target_table->getSelectOptions([
            'custom_column' => $column,
            'display_table' => $column->custom_table_cache,
            'filterCallback' => $filterCallback,
            'target_view' => CustomView::getEloquent($column->getOption('select_target_view')),
            'all' => $column->isGetAllUserOrganization(),
            'notAjax' => true,
        ]);
        $all = System::filter_search_type() == FilterSearchType::ALL;

        return $options->filter(function ($label) use ($q, $all) {
            $pos = mb_stripos((string) $label, $q);
            return $all ? $pos !== false : $pos === 0;
        })->toArray();
    }

    protected function assertUser2CannotOpenUsersAndOrganizations(): void
    {
        $this->assertNotTrue($this->table(SystemTableName::USER)->enableAccess());
        $this->assertNotTrue($this->table(SystemTableName::ORGANIZATION)->enableAccess());
    }

    public function testTheBoxOfAUserColumnGetsTheRowsOfThePage(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertUser2CannotOpenUsersAndOrganizations();
        $column = $this->column(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'user');
        // over the limit, the box asks the server
        $this->assertNotNull($this->table(SystemTableName::USER)->getOptionAjaxPath(['custom_column' => $column, 'display_table' => $column->custom_table_cache]));

        $expected = $this->pageRows($column, 'user');
        $this->assertNotEmpty($expected);
        $rows = $this->selectAll('user', ['column_id' => $column->id, 'q' => 'user']);
        $this->assertEquals($expected, $rows);
    }

    public function testAColumnWithAViewGetsTheRowsOfThePage(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $column = $this->column(TestDefine::TESTDATA_TABLE_NAME_PIVOT_TABLE_USER_ORG, 'user_view');
        $this->assertNotNull($column->getOption('select_target_view'));

        $this->assertEquals($this->pageRows($column, 'user'), $this->selectAll('user', ['column_id' => $column->id, 'q' => 'user']));
        // a view sent by the request is not used: the column's own one
        $this->assertEquals($this->pageRows($column, 'user'), $this->selectAll('user', ['column_id' => $column->id, 'q' => 'user', 'expand' => ['target_view_id' => 0]]));
    }

    public function testTheBoxOfAnOrganizationColumnGetsTheRowsOfThePage(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $column = $this->column(TestDefine::TESTDATA_TABLE_NAME_PIVOT_TABLE_USER_ORG, 'organization');

        foreach (['dev', 'company'] as $q) {
            $this->assertEquals($this->pageRows($column, $q), $this->selectAll('organization', ['column_id' => $column->id, 'q' => $q]));
        }
    }

    /**
     * The relation box (users of an organization) and its parent.
     *
     * @return array{0: CustomColumn, 1: CustomColumn, 2: Linkage}
     */
    protected function relationColumns(): array
    {
        $parent = $this->column(TestDefine::TESTDATA_TABLE_NAME_PIVOT_TABLE_USER_ORG, 'organization');
        $column = $this->column(TestDefine::TESTDATA_TABLE_NAME_PIVOT_TABLE_USER_ORG, 'user_relation_filter');
        $linkage = Linkage::getLinkage($parent, $column);
        $this->assertNotNull($linkage);
        return [$parent, $column, $linkage];
    }

    /**
     * @param CustomColumn $parent
     * @param CustomColumn $column
     * @param string $org
     * @return array<int|string, mixed>
     */
    protected function selectWithParent(CustomColumn $parent, CustomColumn $column, string $org): array
    {
        return $this->selectAll('user', ['column_id' => $column->id, 'q' => 'user', 'expand' => [
            'column_id' => $column->id,
            'linkage_column_id' => $parent->id,
            'linkage_value_id' => $org,
        ]]);
    }

    /**
     * A user who may not open the organizations: the parent does not narrow the box (the page's
     * relation call is refused to them), so the answer tells nothing of who is in which organization.
     */
    public function testAParentTableTheUserCannotOpenDoesNotNarrow(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertUser2CannotOpenUsersAndOrganizations();
        [$parent, $column, $linkage] = $this->relationColumns();
        $org = TestDefine::TESTDATA_ORGANIZATION_DEV;

        $all = $this->pageRows($column, 'user');
        $members = $this->pageRows($column, 'user', function (&$query) use ($linkage, $org) {
            $linkage->setQueryFilter($query, $org);
        });
        $this->assertNotEmpty($all);
        // the test data has users outside the organization: the two answers differ
        $this->assertNotEquals($members, $all);

        $this->assertEquals($all, $this->selectWithParent($parent, $column, $org));
    }

    /**
     * A user who may open the organizations: the parent narrows the box to its members.
     */
    public function testAParentTableTheUserCanOpenNarrows(): void
    {
        $this->setAllUserFlags(SystemTableName::ORGANIZATION, '1');
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertTrue($this->table(SystemTableName::ORGANIZATION)->enableAccess());
        $this->assertNotTrue($this->table(SystemTableName::USER)->enableAccess());
        [$parent, $column, $linkage] = $this->relationColumns();
        $org = TestDefine::TESTDATA_ORGANIZATION_DEV;
        $this->assertTrue($this->table(SystemTableName::ORGANIZATION)->getValueQuery()->where('id', $org)->exists());

        $all = $this->pageRows($column, 'user');
        $members = $this->pageRows($column, 'user', function (&$query) use ($linkage, $org) {
            $linkage->setQueryFilter($query, $org);
        });
        $this->assertNotEquals($members, $all);

        $this->assertEquals($members, $this->selectWithParent($parent, $column, $org));
    }

    public function testAUserWhoMayNotEditTheTableIsRefused(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        // view only
        $view = $this->column(TestDefine::TESTDATA_TABLE_NAME_VIEW, 'user');
        $this->select('user', ['column_id' => $view->id, 'q' => 'user'])->assertStatus(403);
        // no permission
        $none = $this->column(TestDefine::TESTDATA_TABLE_NO_PERMISSION, 'user');
        $this->select('user', ['column_id' => $none->id, 'q' => 'user'])->assertStatus(403);
    }

    public function testOtherRequestsKeepTheOldCheck(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $user = $this->column(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'user');
        $text = $this->column(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'text');
        $organization = $this->column(TestDefine::TESTDATA_TABLE_NAME_PIVOT_TABLE_USER_ORG, 'organization');

        // no column
        $this->select('user', ['q' => 'user'])->assertStatus(403);
        // a column of another type
        $this->select('user', ['column_id' => $text->id, 'q' => 'user'])->assertStatus(403);
        // a user column, for the table of the organizations
        $this->select('organization', ['column_id' => $user->id, 'q' => 'dev'])->assertStatus(403);
        // an organization column, for the table of the users
        $this->select('user', ['column_id' => $organization->id, 'q' => 'user'])->assertStatus(403);
        // two columns that do not agree
        $this->select('user', ['column_id' => $user->id, 'q' => 'user', 'expand' => ['column_id' => $text->id]])->assertStatus(403);
        // a column by its name
        $this->select('user', ['column_id' => 'user', 'q' => 'user'])->assertStatus(403);
    }

    public function testTheSearchLooksAtTheLabelOnly(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $column = $this->column(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'user');
        $this->assertNotEmpty($this->pageRows($column, 'user'));

        // the e-mail addresses end with foobar.test; the labels do not have it
        System::filter_search_type(FilterSearchType::ALL);
        System::clearCache();
        $this->assertSame([], $this->selectAll('user', ['column_id' => $column->id, 'q' => 'foobar.test']));
        $this->select('user', ['column_id' => $column->id])->assertStatus(400);
    }

    public function testAUserWhoMayOpenTheUsersGetsTheOldAnswer(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $response = $this->select('user', ['q' => 'user'])->assertOk();
        $data = $response->json('data');
        $this->assertIsArray($data);
        $this->assertNotEmpty($data);
    }
}
