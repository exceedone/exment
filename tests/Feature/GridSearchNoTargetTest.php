<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Grid\Tools\GridSearchNoTarget;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A word searched in the box of the data list on a table that has no column to search
 * (no column with "search index" and "freeword search target" both on) says so next to the
 * box (Grid\Tools\GridSearchNoTarget), with a link to the column settings for a user who may
 * change them. Nothing is written when no word was searched or when the table has a column
 * to search.
 *
 * The column settings a test changes are rolled back.
 */
class GridSearchNoTargetTest extends FeatureTestBase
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

    protected function table(): CustomTable
    {
        System::clearRequestSession();
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertNotNull($table);
        return $table;
    }

    /**
     * "Freeword search target" off on every column of the table. Straight in the table of the
     * columns: no event, no DDL (the index columns stay).
     */
    protected function turnFreewordSearchOff(): void
    {
        $table_id = $this->table()->id;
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
        $this->assertCount(0, $this->table()->getFreewordSearchColumns());
        $this->assertFalse(GridSearchNoTarget::hasTarget($this->table()));
    }

    /**
     * @param array<string, mixed> $query
     * @return TestResponse<Response>
     */
    protected function openList(array $query = []): TestResponse
    {
        $url = admin_url('data/' . static::TABLE);
        return $this->get(empty($query) ? $url : $url . '?' . http_build_query($query))->assertOk();
    }

    protected function message(): string
    {
        return exmtrans('custom_value.search_no_target', [
            'index' => exmtrans('custom_column.options.index_enabled'),
            'freeword' => exmtrans('custom_column.options.freeword_search'),
        ]);
    }

    public function testNothingIsWrittenWhenTheTableHasAColumnToSearch(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertGreaterThan(0, count($this->table()->getFreewordSearchColumns()));

        $this->openList(['query' => 'index'])
            ->assertDontSee('exm-search-no-target', false);
    }

    public function testNothingIsWrittenWhenNoWordWasSearched(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->turnFreewordSearchOff();

        $this->openList()
            ->assertDontSee('exm-search-no-target', false);
    }

    public function testAWordOnATableWithNoColumnToSearchSaysSoWithALinkForAnAdministrator(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->turnFreewordSearchOff();
        $this->assertTrue(boolval($this->table()->hasPermission(Permission::CUSTOM_TABLE)));

        $this->openList(['query' => 'index'])
            ->assertSee('exm-search-no-target', false)
            ->assertSee($this->message())
            ->assertSee('class="exm-search-no-target-setting" href="' . e(admin_urls('column', static::TABLE)) . '"', false)
            ->assertSee(exmtrans('custom_value.search_no_target_setting'));
    }

    public function testAUserWhoMayNotChangeTheTableGetsNoLink(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->turnFreewordSearchOff();
        $this->assertFalse(boolval($this->table()->hasPermission(Permission::CUSTOM_TABLE)));

        $this->openList(['query' => 'index'])
            ->assertSee('exm-search-no-target', false)
            ->assertSee($this->message())
            ->assertDontSee('exm-search-no-target-setting', false);
    }

    public function testTheSearchOfTheDocumentsCountsAsSomethingToSearch(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->turnFreewordSearchOff();

        config(['exment.search_document' => true]);
        $this->assertTrue(GridSearchNoTarget::hasTarget($this->table()));
    }
}
