<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\CustomColumnController;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\TemplateImportExport\TemplateExporter;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The list of a new table shows columns of the table:
 * - no column has the search index: the view of all the data is made with the first columns of the
 *   table (not with the ID and the dates only);
 * - the column page offers "add to the default view" switched on while the list still has the
 *   columns Exment gave it and shows only a few.
 * Nothing else changes: a table with an indexed column, a view made before (no mark), a view a
 * person saved, a view of a template.
 *
 * Makes tables (no transaction): they are deleted at the end. No setting is changed.
 */
class DefaultViewFirstColumnsTest extends FeatureTestBase
{
    /** @var string[] */
    protected $tables = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->tables) as $name) {
            $table = CustomTable::where('table_name', $name)->first();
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

    protected function makeTable(string $prefix): string
    {
        $name = $prefix . substr(md5(uniqid('', true)), 0, 8);
        $this->tables[] = $name;
        $this->post(admin_url('table'), ['table_name' => $name, 'table_view_name' => $name, 'options' => []]);
        $this->fresh();
        $this->assertNotNull(CustomTable::where('table_name', $name)->first());
        return $name;
    }

    protected function addColumn(string $table, string $name, bool $indexed = false, bool $toView = false, string $type = 'text'): void
    {
        $this->post(admin_url("column/$table"), [
            'column_name' => $name,
            'column_view_name' => 'Label ' . $name,
            'column_type' => $type,
            'options' => ['index_enabled' => $indexed ? '1' : '0'],
            'add_custom_form_flg' => '1',
            'add_custom_view_flg' => $toView ? '1' : '0',
        ]);
        $this->fresh();
        $this->assertNotNull(CustomColumn::getEloquent($name, $table), "the column $name was made");
    }

    protected function allDataView(string $tableName): ?CustomView
    {
        $table = CustomTable::where('table_name', $tableName)->firstOrFail();
        return CustomView::where('custom_table_id', $table->id)->where('view_kind_type', ViewKindType::ALLDATA)->first();
    }

    /**
     * The columns of the view of all the data in order: the name of a column of the table, or
     * "system" for a system column.
     *
     * @return string[]
     */
    protected function viewColumns(string $tableName): array
    {
        $table = CustomTable::where('table_name', $tableName)->firstOrFail();
        $names = CustomColumn::where('custom_table_id', $table->id)->pluck('column_name', 'id');
        $view = $this->allDataView($tableName);
        $this->assertNotNull($view);
        $out = [];
        $rows = \DB::table('custom_view_columns')->where('custom_view_id', $view->id)->orderBy('order')->orderBy('id')->get();
        foreach ($rows as $row) {
            if ($row->view_column_type == ConditionType::COLUMN) {
                $out[] = strval($names[$row->view_column_target_id] ?? ('other:' . $row->view_column_target_id));
            } else {
                $out[] = 'system';
            }
        }
        return $out;
    }

    public function testANewListShowsTheFirstColumnsWhenNoColumnHasTheIndex(): void
    {
        $name = $this->makeTable('dfc_');
        // 8 columns, none indexed, none added to the view by hand; the second one is a long text
        foreach (['c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'c7', 'c8'] as $column) {
            $this->addColumn($name, $column, false, false, $column == 'c2' ? 'textarea' : 'text');
        }
        $this->assertNull($this->allDataView($name), 'No view is made before the list is opened.');

        $this->get(admin_url("data/$name"))->assertOk()->assertSee('Label c1')->assertSee('Label c7');
        $this->fresh();

        // the ID, the first 6 columns that are not long, the dates
        $this->assertSame(['system', 'c1', 'c3', 'c4', 'c5', 'c6', 'c7', 'system', 'system'], $this->viewColumns($name));
        $view = $this->allDataView($name);
        $this->assertNotNull($view);
        $this->assertTrue($view->hasAutoColumns());

        // opening it again changes nothing
        $this->get(admin_url("data/$name"))->assertOk();
        $this->fresh();
        $this->assertSame(['system', 'c1', 'c3', 'c4', 'c5', 'c6', 'c7', 'system', 'system'], $this->viewColumns($name));
    }

    public function testATableWithAnIndexedColumnIsAsBefore(): void
    {
        $name = $this->makeTable('dfi_');
        $this->addColumn($name, 'a1');
        $this->addColumn($name, 'b1', true);
        $this->addColumn($name, 'c1');

        $this->get(admin_url("data/$name"))->assertOk();
        $this->fresh();
        $this->assertSame(['system', 'b1', 'system', 'system'], $this->viewColumns($name));
    }

    public function testTheColumnPageOffersTheSwitchOnlyForAListStillAsExmentMadeIt(): void
    {
        $name = $this->makeTable('dfs_');
        // no view yet, no column yet
        $this->assertTrue(CustomView::addsNewColumnByDefault($name));

        // the list opened after the first column (a table without a column has no list)
        $this->addColumn($name, 'c1');
        $this->assertTrue(CustomView::addsNewColumnByDefault($name));
        $this->get(admin_url("data/$name"))->assertOk();
        $this->fresh();
        $this->assertSame(['system', 'c1', 'system', 'system'], $this->viewColumns($name));
        $this->assertTrue(CustomView::addsNewColumnByDefault($name));

        // the columns added with the switch on come to the list, before the dates
        foreach (['c2', 'c3', 'c4', 'c5'] as $column) {
            $this->addColumn($name, $column, false, true);
            $this->assertTrue(CustomView::addsNewColumnByDefault($name));
        }
        $this->addColumn($name, 'c6', false, true);
        $this->assertSame(['system', 'c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'system', 'system'], $this->viewColumns($name));
        // 6 columns are shown: the next one is off again, as before
        $this->assertFalse(CustomView::addsNewColumnByDefault($name));
    }

    /**
     * The value of the switch "add to the default view" in a piece of the column page.
     */
    protected function addViewSwitchValue(string $html): ?string
    {
        if (preg_match('/name="add_custom_view_flg" value="([^"]*)"/u', $html, $match) !== 1) {
            return null;
        }
        return $match[1];
    }

    public function testALongTextOrFileColumnIsNotOfferedOnForTheList(): void
    {
        $name = $this->makeTable('dft_');
        // a new table without a column: off for a long text or a file too
        foreach (['textarea', 'editor', 'file', 'image'] as $type) {
            $this->assertFalse(CustomView::addsNewColumnByDefault($name, $type), "$type, no column yet");
        }
        $this->assertTrue(CustomView::addsNewColumnByDefault($name, 'text'));
        $this->addColumn($name, 'c1');
        // the list still as Exment made it, with few columns: on for a type that fits a list
        foreach (['text', 'integer', 'date', 'select', 'yesno'] as $type) {
            $this->assertTrue(CustomView::addsNewColumnByDefault($name, $type), $type);
        }
        // off for long text, editor, file and image
        foreach (['textarea', 'editor', 'file', 'image'] as $type) {
            $this->assertFalse(CustomView::addsNewColumnByDefault($name, $type), $type);
        }

        // what the column page takes from the server when the type is chosen
        foreach (['text' => '1', 'textarea' => '0', 'editor' => '0', 'file' => '0', 'image' => '0'] as $type => $expected) {
            $this->fresh();
            $json = $this->get(admin_url("column/$name/columnTypeHtml") . '?' . http_build_query([
                'val' => $type,
                'form_type' => CustomColumnController::FORM_TYPE_ADD_VIEW,
                'form_uniqueName' => 'dft',
            ]))->assertOk()->json();
            $html = strval($json['body'] ?? '');
            $this->assertStringContainsString('form_add_custom_view_response', $html, $type);
            $this->assertSame($expected, $this->addViewSwitchValue($html), $type);
        }

        // the page of a new column has the area the type replaces
        $this->fresh();
        $page = strval($this->get(admin_url("column/$name/create"))->assertOk()->getContent());
        $this->assertStringContainsString('<div class="form_add_custom_view">', $page);
        $this->assertStringContainsString('.form_add_custom_view_response', html_entity_decode($page));
    }

    public function testAViewSavedByAPersonIsLeftAlone(): void
    {
        $name = $this->makeTable('dfp_');
        $this->addColumn($name, 'c0');
        $this->get(admin_url("data/$name"))->assertOk();
        $this->fresh();
        $view = $this->allDataView($name);
        $this->assertNotNull($view);
        $this->assertTrue($view->hasAutoColumns());

        // saved on the view page (here: only its name), with one column of the table
        $this->patch(admin_url("view/$name/{$view->id}"), ['view_view_name' => 'Saved by a person'])
            ->assertRedirect(admin_url("view/$name"))->assertSessionHasNoErrors();
        $this->fresh();
        $view = $this->allDataView($name);
        $this->assertNotNull($view);
        $this->assertFalse($view->hasAutoColumns());
        $this->assertFalse(CustomView::addsNewColumnByDefault($name));

        // opening the list again adds nothing
        $this->get(admin_url("data/$name"))->assertOk();
        $this->fresh();
        $this->assertSame(['system', 'c0', 'system', 'system'], $this->viewColumns($name));
    }

    public function testAViewMadeBeforeIsLeftAlone(): void
    {
        $name = $this->makeTable('dfo_');
        $this->addColumn($name, 'c0');
        $this->get(admin_url("data/$name"))->assertOk();
        $this->fresh();
        $view = $this->allDataView($name);
        $this->assertNotNull($view);
        // as a version before made it: no mark, and (a state some old sites have) no column at all
        $options = is_array($view->options) ? $view->options : [];
        unset($options[CustomView::OPTION_AUTO_COLUMNS]);
        \DB::table('custom_views')->where('id', $view->id)->update(['options' => json_encode($options)]);
        \DB::table('custom_view_columns')->where('custom_view_id', $view->id)->delete();
        $this->fresh();
        $this->assertFalse(CustomView::addsNewColumnByDefault($name));

        $this->addColumn($name, 'c1');
        $this->get(admin_url("data/$name"))->assertOk();
        $this->fresh();
        // filled as before: the ID and the dates (no column has the index)
        $this->assertSame(['system', 'system', 'system'], $this->viewColumns($name));
    }

    public function testATemplateDoesNotCarryTheMark(): void
    {
        $name = $this->makeTable('dft_');
        $this->addColumn($name, 'c1');
        $this->get(admin_url("data/$name"))->assertOk();
        $this->fresh();
        $view = $this->allDataView($name);
        $this->assertNotNull($view);
        $this->assertTrue($view->hasAutoColumns());

        $response = TemplateExporter::exportTemplate('dftt_' . $name, 'dftt', '', null, [
            'export_target' => ['table'],
            'target_tables' => [$name],
        ]);
        $config = json_decode(strval(file_get_contents('zip://' . $response->getFile()->getPathname() . '#config.json')), true);
        @unlink($response->getFile()->getPathname());
        $this->assertIsArray($config);
        $views = array_get($config, 'custom_views', []);
        $this->assertNotEmpty($views);
        foreach ($views as $exported) {
            $this->assertArrayNotHasKey(CustomView::OPTION_AUTO_COLUMNS, (array) array_get($exported, 'options', []));
        }
    }
}
