<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A box that selects a row of another table and asks the server as the user types finds
 * nothing when the other table has no column to search. A user who may change that table gets
 * a line under the box (ColumnItems\CustomColumns\SelectTable::getAppendHelpText()); nothing is
 * added when the table has a column to search, when the box loads its rows itself, or for a
 * user who may not change the table.
 *
 * The form is the form of custom_value_edit_all, whose column "user" selects a user.
 * The column settings a test changes are rolled back.
 */
class SelectSearchNoTargetTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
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

    protected function userTable(): CustomTable
    {
        System::clearRequestSession();
        $table = CustomTable::getEloquent(SystemTableName::USER);
        $this->assertNotNull($table);
        return $table;
    }

    /**
     * "Freeword search target" off on every column of the table of the users. Straight in the
     * table of the columns: no event, no DDL (the index columns stay).
     */
    protected function turnFreewordSearchOff(): void
    {
        $table_id = $this->userTable()->id;
        foreach (DB::table('custom_columns')->where('custom_table_id', $table_id)->get(['id', 'options']) as $row) {
            $options = json_decode(strval($row->options), true);
            if (!is_array($options) || !array_key_exists('freeword_search', $options)) {
                continue;
            }
            $options['freeword_search'] = '0';
            DB::table('custom_columns')->where('id', $row->id)->update(['options' => json_encode($options)]);
        }
        System::clearCache();
        System::clearRequestSession();
        $this->assertCount(0, $this->userTable()->getFreewordSearchColumns());
    }

    /** The box asks the server as the user types: more rows than a box loads. */
    protected function boxesAskTheServer(): void
    {
        config(['exment.select_table_limit_count' => 0]);
    }

    /**
     * @return TestResponse<Response>
     */
    protected function openCreateForm(): TestResponse
    {
        return $this->get(admin_url('data/' . static::TABLE . '/create'))->assertOk();
    }

    public function testALineUnderTheBoxWhenTheTargetTableHasNoColumnToSearch(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->turnFreewordSearchOff();
        $this->boxesAskTheServer();

        $this->openCreateForm()
            ->assertSee('exm-select-search-no-target', false)
            ->assertSee('href="' . e(admin_urls('column', SystemTableName::USER)) . '"', false);
    }

    public function testNoLineWhenTheTargetTableHasAColumnToSearch(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertGreaterThan(0, count($this->userTable()->getFreewordSearchColumns()));
        $this->boxesAskTheServer();

        $this->openCreateForm()
            ->assertDontSee('exm-select-search-no-target', false);
    }

    public function testNoLineWhenTheBoxLoadsItsRowsItself(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->turnFreewordSearchOff();
        config(['exment.select_table_limit_count' => 100000]);

        $this->openCreateForm()
            ->assertDontSee('exm-select-search-no-target', false);
    }

    public function testNoLineForAUserWhoMayNotChangeTheTargetTable(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->turnFreewordSearchOff();
        $this->boxesAskTheServer();

        $this->openCreateForm()
            ->assertDontSee('exm-select-search-no-target', false);
    }
}
