<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\TemplateImportExport\TemplateExporter;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The columns of the view of all the data and of the form come once:
 * - the first column of a new table, indexed and added to the default view;
 * - a template exported from this site and imported with its table renamed (its forms and views
 *   have the suuids of the forms and views of the first table).
 *
 * Makes tables (no transaction): they are deleted at the end.
 */
class DefaultViewColumnsOnceTest extends FeatureTestBase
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

    protected function addColumn(string $table, string $name, bool $indexed): void
    {
        $this->post(admin_url("column/$table"), [
            'column_name' => $name,
            'column_view_name' => $name,
            'column_type' => 'text',
            'options' => ['index_enabled' => $indexed ? '1' : '0'],
            'add_custom_form_flg' => '1',
            'add_custom_view_flg' => '1',
        ]);
        $this->fresh();
    }

    /**
     * The custom columns of the views of the table, by view: column names in order.
     *
     * @return array<int, string[]>
     */
    protected function viewColumns(string $tableName): array
    {
        $table = CustomTable::where('table_name', $tableName)->firstOrFail();
        $names = CustomColumn::where('custom_table_id', $table->id)->pluck('column_name', 'id');
        $out = [];
        foreach (CustomView::where('custom_table_id', $table->id)->get() as $view) {
            $out[$view->id] = \DB::table('custom_view_columns')
                ->where('custom_view_id', $view->id)
                ->where('view_column_type', ConditionType::COLUMN)
                ->orderBy('order')->orderBy('id')
                ->pluck('view_column_target_id')
                ->map(function ($id) use ($names) {
                    return strval($names[$id] ?? ('other:' . $id));
                })->all();
        }
        return $out;
    }

    /**
     * @return array<int, string[]>
     */
    protected function formColumns(string $tableName): array
    {
        $table = CustomTable::where('table_name', $tableName)->firstOrFail();
        $names = CustomColumn::where('custom_table_id', $table->id)->pluck('column_name', 'id');
        $out = [];
        foreach (CustomForm::where('custom_table_id', $table->id)->get() as $form) {
            $out[$form->id] = \DB::table('custom_form_columns')
                ->join('custom_form_blocks', 'custom_form_blocks.id', '=', 'custom_form_columns.custom_form_block_id')
                ->where('custom_form_blocks.custom_form_id', $form->id)
                ->where('form_column_type', ConditionType::COLUMN)
                ->orderBy('custom_form_columns.id')
                ->pluck('form_column_target_id')
                ->map(function ($id) use ($names) {
                    return strval($names[$id] ?? ('other:' . $id));
                })->all();
        }
        return $out;
    }

    public function testTheFirstIndexedColumnComesOnce(): void
    {
        $name = $this->makeTable('dvc_');
        $this->addColumn($name, 'item_name', true);
        $this->addColumn($name, 'quantity', false);

        $this->assertSame([['item_name', 'quantity']], array_values($this->viewColumns($name)));
        $this->assertSame([['item_name', 'quantity']], array_values($this->formColumns($name)));

        // opening the list changes nothing
        $this->get(admin_url("data/$name"))->assertOk();
        $this->fresh();
        $this->assertSame([['item_name', 'quantity']], array_values($this->viewColumns($name)));
    }

    public function testATemplateWithItsTableRenamedDoesNotTakeOverTheForms(): void
    {
        $source = $this->makeTable('dvs_');
        $this->addColumn($source, 'name', true);
        $this->addColumn($source, 'memo', false);
        $sourceViews = $this->viewColumns($source);
        $sourceForms = $this->formColumns($source);
        $this->assertSame([['name', 'memo']], array_values($sourceViews));

        // a menu of the table names its view by suuid
        $response = TemplateExporter::exportTemplate('dvt_' . $source, 'dvt', '', null, [
            'export_target' => ['table', 'menu'],
            'target_tables' => [$source],
        ]);
        $config = json_decode(strval(file_get_contents('zip://' . $response->getFile()->getPathname() . '#config.json')), true);
        @unlink($response->getFile()->getPathname());
        $this->assertIsArray($config);

        // imported twice, with the table renamed each time (the suuids stay the ones of the source)
        foreach (['dvr_', 'dvq_'] as $prefix) {
            $renamed = $prefix . substr(md5(uniqid('', true)), 0, 8);
            $this->tables[] = $renamed;
            $json = json_decode(str_replace($source, $renamed, strval(json_encode($config))), true);
            (new TemplateImporter())->import($json);
            $this->fresh();

            $this->assertSame([['name', 'memo']], array_values($this->viewColumns($renamed)), 'The imported view has its columns once.');
            $this->assertSame([['name', 'memo']], array_values($this->formColumns($renamed)), 'The imported form has its columns once.');
            // the source keeps its own form and view, as they were
            $this->assertSame($sourceViews, $this->viewColumns($source));
            $this->assertSame($sourceForms, $this->formColumns($source));

            $renamedTable = CustomTable::getEloquent($renamed);
            $view = CustomView::where('custom_table_id', $renamedTable->id)->where('view_kind_type', ViewKindType::ALLDATA)->firstOrFail();
            $this->assertNotContains($view->suuid, CustomView::where('custom_table_id', CustomTable::getEloquent($source)->id)->pluck('suuid')->all());
        }

        // importing it again onto the same tables (the suuids are theirs) still finds their own
        (new TemplateImporter())->import($config);
        $this->fresh();
        $this->assertSame($sourceViews, $this->viewColumns($source));
        $this->assertSame($sourceForms, $this->formColumns($source));
    }

    public function testTheMigrationRemovesTheSecondOfTheSameColumn(): void
    {
        $name = $this->makeTable('dvm_');
        $this->addColumn($name, 'item_name', true);
        $table = CustomTable::getEloquent($name);
        $view = CustomView::where('custom_table_id', $table->id)->where('view_kind_type', ViewKindType::ALLDATA)->firstOrFail();
        $row = (array) \DB::table('custom_view_columns')->where('custom_view_id', $view->id)->where('view_column_type', ConditionType::COLUMN)->first();
        unset($row['id']);
        // as an earlier version made it: the same column twice; and one with a name of its own stays
        \DB::table('custom_view_columns')->insert(array_merge($row, ['suuid' => short_uuid(), 'order' => 90]));
        \DB::table('custom_view_columns')->insert(array_merge($row, ['suuid' => short_uuid(), 'order' => 91, 'view_column_name' => 'Named']));
        $this->assertSame(['item_name', 'item_name', 'item_name'], array_values($this->viewColumns($name))[0]);

        $migration = require exment_package_path('database/migrations/2027_03_15_000002_remove_duplicate_alldata_view_columns.php');
        $migration->up();
        $this->assertSame(['item_name', 'item_name'], array_values($this->viewColumns($name))[0]);
        $this->assertSame(1, \DB::table('custom_view_columns')->where('custom_view_id', $view->id)->where('view_column_name', 'Named')->count());
        // again: nothing more
        $migration->up();
        $this->assertSame(['item_name', 'item_name'], array_values($this->viewColumns($name))[0]);
    }
}
