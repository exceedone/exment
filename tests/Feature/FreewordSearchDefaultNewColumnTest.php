<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\CustomColumnController;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * A new column of a type found by words (text, auto number, email, URL) is offered "freeword
 * search target" on, on the column page; the other types and every existing column are as before.
 *
 * - the switch the page takes when the type of a new column is chosen: on for those types, off
 *   for numbers, dates, choices and long text; the type options of the page are unchanged
 * - a column made with what the page offers is found by the search box of the list and by the
 *   box that selects a row of the table
 * - an existing column shows and keeps what it has, also when it has no value for the switch
 * - a column saved without the page (templates, imports) gets nothing
 *
 * Makes a table (no transaction: the index is a column of the table): it is deleted at the end.
 */
class FreewordSearchDefaultNewColumnTest extends FeatureTestBase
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
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        System::clearCache();
        System::clearRequestSession();
    }

    protected function makeTable(): string
    {
        $name = 'fwd_' . substr(md5(uniqid('', true)), 0, 8);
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

    /**
     * The value of the switch "freeword search target" in a piece of the column page.
     */
    protected function switchValue(string $html): ?string
    {
        if (preg_match('/name="options\[freeword_search\]" value="([^"]*)"/u', $html, $match) !== 1) {
            return null;
        }
        return $match[1];
    }

    /**
     * What the column page takes from the server when a type is chosen.
     *
     * @return array{body: string, script: string}
     */
    protected function typeHtml(string $table, string $type, string $formType, ?int $id = null): array
    {
        $this->fresh();
        $url = is_null($id) ? admin_url("column/$table/columnTypeHtml") : admin_url("column/$table/$id/columnTypeHtml");
        $json = $this->get($url . '?' . http_build_query(['val' => $type, 'form_type' => $formType, 'form_uniqueName' => 'fwd']))
            ->assertOk()->json();
        $this->assertIsArray($json);
        return ['body' => strval($json['body'] ?? ''), 'script' => strval($json['script'] ?? '')];
    }

    public function testTheSwitchOfANewColumnIsOfferedOnForTheTypesFoundByWords(): void
    {
        $table = $this->makeTable();
        foreach (['text', 'auto_number', 'email', 'url'] as $type) {
            $html = $this->typeHtml($table, $type, CustomColumnController::FORM_TYPE_FREEWORD)['body'];
            $this->assertStringContainsString('form_freeword_search_response', $html, $type);
            $this->assertSame('1', $this->switchValue($html), $type);
        }
    }

    public function testTheSwitchOfANewColumnIsOfferedOffForTheOtherTypes(): void
    {
        $table = $this->makeTable();
        foreach (['integer', 'decimal', 'currency', 'date', 'datetime', 'time', 'select', 'select_valtext', 'yesno', 'textarea', 'editor'] as $type) {
            $html = $this->typeHtml($table, $type, CustomColumnController::FORM_TYPE_FREEWORD)['body'];
            $this->assertStringContainsString('form_freeword_search_response', $html, $type);
            $this->assertSame('0', $this->switchValue($html), $type);
        }
    }

    public function testTheTypeOptionsOfThePageAreUnchanged(): void
    {
        $table = $this->makeTable();
        $html = $this->typeHtml($table, 'text', 'option')['body'];
        $this->assertStringContainsString('form_dynamic_options_response', $html);
        $this->assertStringNotContainsString('form_freeword_search_response', $html);
        $this->assertNull($this->switchValue($html));
    }

    public function testThePageOfANewColumnHasTheSwitchOffUntilATypeIsChosen(): void
    {
        $table = $this->makeTable();
        $this->fresh();
        $html = strval($this->get(admin_url("column/$table/create"))->assertOk()->getContent());
        $this->assertStringContainsString('<div class="form_freeword_search">', $html);
        $this->assertStringContainsString('.form_freeword_search_response', html_entity_decode($html));
        $this->assertSame('0', $this->switchValue($html));
    }

    public function testAColumnMadeWithWhatThePageOffersIsFoundByTheSearches(): void
    {
        $table = $this->makeTable();
        $offered = $this->switchValue($this->typeHtml($table, 'text', CustomColumnController::FORM_TYPE_FREEWORD)['body']);
        $this->assertSame('1', $offered);

        // the administrator turns the search index on and leaves the other switch as offered
        $this->post(admin_url("column/$table"), [
            'column_name' => 'code',
            'column_view_name' => 'code',
            'column_type' => 'text',
            'options' => ['index_enabled' => '1', 'freeword_search' => $offered],
        ]);
        $column = $this->column($table, 'code');
        $this->assertTrue(boolval($column->index_enabled));
        $this->assertTrue(boolval($column->getOption('freeword_search')));

        $this->fresh();
        $custom_table = CustomTable::where('table_name', $table)->firstOrFail();
        $ids = [];
        foreach (['C0250000', 'X0999999'] as $code) {
            $row = $custom_table->getValueModel();
            $row->setValue('code', $code);
            $row->save();
            $ids[$code] = intval($row->id);
        }

        // the search box of the list
        $this->fresh();
        $html = strval($this->get(admin_url("data/$table") . '?query=C0250000')->assertOk()->getContent());
        preg_match_all('#data-id="(\d+)"#', $html, $match);
        $listed = array_values(array_unique(array_map('intval', $match[1])));
        $this->assertSame([$ids['C0250000']], $listed);

        // the box that selects a row of the table (typing "C025")
        $this->fresh();
        $json = $this->get(admin_urls('webapi', 'data', $table, 'select') . '?q=C025')->assertOk()->json();
        $this->assertIsArray($json);
        $found = [];
        foreach ((array)($json['data'] ?? []) as $item) {
            $found[] = intval(is_array($item) ? ($item['id'] ?? 0) : 0);
        }
        $this->assertSame([$ids['C0250000']], $found);
    }

    public function testANumberColumnMadeWithWhatThePageOffersIsNotATarget(): void
    {
        $table = $this->makeTable();
        $offered = $this->switchValue($this->typeHtml($table, 'integer', CustomColumnController::FORM_TYPE_FREEWORD)['body']);
        $this->post(admin_url("column/$table"), [
            'column_name' => 'amount',
            'column_view_name' => 'amount',
            'column_type' => 'integer',
            'options' => ['index_enabled' => '1', 'freeword_search' => $offered],
        ]);
        $column = $this->column($table, 'amount');
        $this->assertTrue(boolval($column->index_enabled));
        $this->assertFalse(boolval($column->getOption('freeword_search')));
    }

    public function testAnExistingColumnShowsAndKeepsWhatItHas(): void
    {
        $table = $this->makeTable();
        // made with the index, the other switch turned off by the administrator
        $this->post(admin_url("column/$table"), [
            'column_name' => 'title',
            'column_view_name' => 'title',
            'column_type' => 'text',
            'options' => ['index_enabled' => '1', 'freeword_search' => '0'],
        ]);
        $column = $this->column($table, 'title');
        $this->assertFalse(boolval($column->getOption('freeword_search')));

        // a column of before: the index on, no value at all for the other switch (no model events)
        DB::table('custom_columns')->where('id', $column->id)->update(['options' => json_encode(['index_enabled' => '1'])]);

        $this->fresh();
        $html = strval($this->get(admin_url("column/$table/{$column->id}/edit"))->assertOk()->getContent());
        $this->assertSame('0', $this->switchValue($html), 'the page of an existing column offers nothing');

        // asked for an existing column, the server offers nothing either
        $html = $this->typeHtml($table, 'text', CustomColumnController::FORM_TYPE_FREEWORD, intval($column->id))['body'];
        $this->assertSame('0', $this->switchValue($html));

        // saved as the page shows it
        $this->put(admin_url("column/$table/{$column->id}"), [
            'column_view_name' => 'title2',
            'column_type' => 'text',
            'options' => ['index_enabled' => '1', 'freeword_search' => '0'],
        ]);
        $column = $this->column($table, 'title');
        $this->assertSame('title2', $column->column_view_name);
        $this->assertTrue(boolval($column->index_enabled));
        $this->assertFalse(boolval($column->getOption('freeword_search')));
    }

    public function testAColumnSavedWithoutThePageGetsNothing(): void
    {
        // the path of the templates, the packs and the imports: they say what they want themselves
        $table = $this->makeTable();
        $custom_table = CustomTable::where('table_name', $table)->firstOrFail();
        $column = new CustomColumn();
        $column->custom_table_id = $custom_table->id;
        $column->column_name = 'note';
        $column->column_view_name = 'note';
        $column->column_type = 'text';
        $column->options = ['index_enabled' => '1'];
        $column->save();

        $column = $this->column($table, 'note');
        $this->assertTrue(boolval($column->index_enabled));
        $this->assertFalse(boolval($column->getOption('freeword_search')));
    }
}
