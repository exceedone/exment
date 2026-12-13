<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * Freeword search uses the search index (#2755):
 * - a column saved with the index off has freeword search off, also when the screen sends it on
 *   (the screen hides the switch when the index is off but still sends its value);
 * - the list of the columns shows freeword search only when the index is on.
 *
 * Makes a table (no transaction: the index is a column of the table): it is deleted at the end.
 */
class CustomColumnFreewordIndexTest extends FeatureTestBase
{
    /** @var string|null */
    protected $tableName;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        if (isset($this->tableName)) {
            $table = CustomTable::where('table_name', $this->tableName)->first();
            if (isset($table)) {
                $table->delete();
            }
        }
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function fresh(): void
    {
        System::clearCache();
        System::clearRequestSession();
    }

    protected function makeTable(): string
    {
        $name = 'fwi_' . substr(md5(uniqid('', true)), 0, 8);
        $this->tableName = $name;
        $this->post(admin_url('table'), ['table_name' => $name, 'table_view_name' => $name, 'options' => []]);
        $this->fresh();
        $this->assertNotNull(CustomTable::where('table_name', $name)->first());
        return $name;
    }

    protected function column(string $table, string $name): CustomColumn
    {
        $this->fresh();
        $custom_table = CustomTable::where('table_name', $table)->firstOrFail();
        return CustomColumn::where('custom_table_id', $custom_table->id)->where('column_name', $name)->firstOrFail();
    }

    public function testTurningTheIndexOffTurnsFreewordSearchOff(): void
    {
        $table = $this->makeTable();
        $this->post(admin_url("column/$table"), [
            'column_name' => 'title',
            'column_view_name' => 'title',
            'column_type' => 'text',
            'options' => ['index_enabled' => '1', 'freeword_search' => '1'],
        ]);
        $column = $this->column($table, 'title');
        $this->assertTrue(boolval($column->index_enabled));
        $this->assertTrue(boolval($column->getOption('freeword_search')));

        // the index off: the hidden switch of freeword search is still sent on
        $this->put(admin_url("column/$table/{$column->id}"), [
            'column_view_name' => 'title',
            'column_type' => 'text',
            'options' => ['index_enabled' => '0', 'freeword_search' => '1'],
        ]);
        $column = $this->column($table, 'title');
        $this->assertFalse(boolval($column->index_enabled));
        $this->assertFalse(boolval($column->getOption('freeword_search')));
    }

    public function testANewColumnWithoutTheIndexHasNoFreewordSearch(): void
    {
        $table = $this->makeTable();
        $this->post(admin_url("column/$table"), [
            'column_name' => 'memo',
            'column_view_name' => 'memo',
            'column_type' => 'text',
            'options' => ['index_enabled' => '0', 'freeword_search' => '1'],
        ]);
        $this->assertFalse(boolval($this->column($table, 'memo')->getOption('freeword_search')));
    }

    public function testSavingTheModelWithoutTheIndexTurnsFreewordSearchOff(): void
    {
        // the path of the API, the templates and the imports
        $table = $this->makeTable();
        $custom_table = CustomTable::where('table_name', $table)->firstOrFail();
        $column = new CustomColumn();
        $column->custom_table_id = $custom_table->id;
        $column->column_name = 'note';
        $column->column_view_name = 'note';
        $column->column_type = 'text';
        $column->options = ['index_enabled' => '0', 'freeword_search' => '1'];
        $column->save();

        $this->assertFalse(boolval($this->column($table, 'note')->getOption('freeword_search')));
    }

    public function testTheListShowsFreewordSearchOnlyWithTheIndex(): void
    {
        $table = $this->makeTable();
        $this->post(admin_url("column/$table"), [
            'column_name' => 'plain',
            'column_view_name' => 'plain',
            'column_type' => 'text',
            'options' => ['index_enabled' => '0'],
        ]);
        $column = $this->column($table, 'plain');

        $marks = function () use ($table): int {
            $this->fresh();
            $html = $this->get(admin_url("column/$table"))->assertOk()->getContent();
            return substr_count((string)$html, 'fa fa-check');
        };
        $none = $marks();

        // a column saved before the fix: freeword search on, the index off (no model events)
        $setOptions = function (array $options) use ($column): void {
            DB::table('custom_columns')->where('id', $column->id)->update(['options' => json_encode($options)]);
        };
        $setOptions(['index_enabled' => '0', 'freeword_search' => '1']);
        $this->assertSame($none, $marks());

        // the index on: both are shown
        $setOptions(['index_enabled' => '1', 'freeword_search' => '1']);
        $this->assertSame($none + 2, $marks());
    }
}
