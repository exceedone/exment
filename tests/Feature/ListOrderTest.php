<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\ListOrder;
use Exceedone\Exment\Tests\DatabaseTransactions;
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
        $sqls = [];
        DB::listen(function ($query) use (&$sqls, $db) {
            if (str_contains($query->sql, $db) && str_contains($query->sql, 'limit')) {
                $sqls[] = $query->sql;
            }
        });
        $this->get(admin_url('data/' . $table->table_name) . '?' . http_build_query(['_sort' => ['column' => 'created_at', 'type' => -1]]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->assertNotEmpty($sqls);
        $sql = str_replace('`', '', $sqls[0]);
        // the id in the direction of the sort: MySQL can then read an index of the column backwards
        $this->assertStringContainsString('order by created_at desc, ' . $db . '.id desc', $sql);
        $this->assertStringNotContainsString($db . '.id asc', $sql);

        // ascending: the id ascending
        $sqls = [];
        $this->get(admin_url('data/' . $table->table_name) . '?' . http_build_query(['_sort' => ['column' => 'created_at', 'type' => 1]]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->assertNotEmpty($sqls);
        $this->assertStringContainsString('order by created_at asc, ' . $db . '.id asc', str_replace('`', '', $sqls[0]));
    }

    public function testTheSettingIsOnThePageOfTheSystem(): void
    {
        $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertSee('grid_default_order', false)
            ->assertSee(exmtrans('system.grid_default_order_options.desc'));
    }
}
