<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * exment:check-template-views: the forms and views an import of a template took over before
 * 7.3.6 / 7.4.0 (made here in the data, as that import wrote them).
 *
 * Makes tables (no transaction): they are deleted at the end.
 */
class CheckTemplateViewsCommandTest extends FeatureTestBase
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
        $this->fresh();
        parent::tearDown();
    }

    protected function fresh(): void
    {
        System::clearCache();
        System::clearRequestSession();
    }

    protected function makeTable(string $prefix, bool $formAndView): CustomTable
    {
        $name = $prefix . substr(md5(uniqid('', true)), 0, 8);
        $this->tables[] = $name;
        $this->post(admin_url('table'), ['table_name' => $name, 'table_view_name' => $name, 'options' => []]);
        $this->fresh();
        foreach (['name' => true, 'memo' => false] as $column => $indexed) {
            $this->post(admin_url("column/$name"), [
                'column_name' => $column,
                'column_view_name' => $column,
                'column_type' => 'text',
                'options' => ['index_enabled' => $indexed ? '1' : '0'],
                'add_custom_form_flg' => '1',
                'add_custom_view_flg' => '1',
            ]);
            $this->fresh();
        }
        $table = CustomTable::where('table_name', $name)->firstOrFail();
        $this->assertGreaterThan(0, $this->columnId($table, 'name'));
        $this->assertGreaterThan(0, $this->columnId($table, 'memo'));
        CustomView::getAllData($table);
        if (!$formAndView) {
            // as a table made by the import: its form and view are the ones it took over
            $forms = DB::table('custom_forms')->where('custom_table_id', $table->id)->pluck('id')->all();
            $blocks = DB::table('custom_form_blocks')->whereIn('custom_form_id', $forms)->pluck('id')->all();
            DB::table('custom_form_columns')->whereIn('custom_form_block_id', $blocks)->delete();
            DB::table('custom_form_blocks')->whereIn('id', $blocks)->delete();
            DB::table('custom_form_priorities')->whereIn('custom_form_id', $forms)->delete();
            DB::table('custom_forms')->whereIn('id', $forms)->delete();
            $views = DB::table('custom_views')->where('custom_table_id', $table->id)->pluck('id')->all();
            foreach (['custom_view_columns', 'custom_view_filters', 'custom_view_sorts', 'custom_view_summaries', 'custom_view_grid_filters'] as $child) {
                DB::table($child)->whereIn('custom_view_id', $views)->delete();
            }
            DB::table('custom_views')->whereIn('id', $views)->delete();
        }
        $this->fresh();
        return $table;
    }

    protected function columnId(CustomTable $table, string $name): int
    {
        return intval(CustomColumn::where('custom_table_id', $table->id)->where('column_name', $name)->value('id'));
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array{0: int, 1: string}
     */
    protected function runCheck(array $parameters): array
    {
        $code = Artisan::call('exment:check-template-views', $parameters);
        $output = Artisan::output();
        $this->fresh();
        return [$code, $output];
    }

    /**
     * Copy a row of a table with other values; the id of the copy.
     *
     * @param array<string, mixed> $values
     */
    protected function copyRow(string $table, int $id, array $values): int
    {
        $row = (array) DB::table($table)->where('id', $id)->first();
        unset($row['id']);
        if (array_key_exists('suuid', $row)) {
            $row['suuid'] = short_uuid();
        }
        return intval(DB::table($table)->insertGetId(array_merge($row, $values)));
    }

    /**
     * Table $first with its form and view of all the data, and table $second as an import of the
     * same template under another name left it on 7.3.5: the form and the view of $first moved to
     * $second, with the columns of $second added (the form ones twice: imported twice), and the
     * ones of $first still in them.
     *
     * @return array<string, mixed>
     */
    protected function damage(): array
    {
        $first = $this->makeTable('ctva_', true);
        $second = $this->makeTable('ctvb_', false);
        $this->assertSame(0, DB::table('custom_forms')->where('custom_table_id', $second->id)->count());
        $this->assertSame(0, DB::table('custom_views')->where('custom_table_id', $second->id)->count());

        $form = DB::table('custom_forms')->where('custom_table_id', $first->id)->first();
        $view = DB::table('custom_views')->where('custom_table_id', $first->id)->where('view_kind_type', ViewKindType::ALLDATA)->first();
        $this->assertNotNull($form);
        $this->assertNotNull($view);
        $this->assertSame(1, DB::table('custom_forms')->where('custom_table_id', $first->id)->count());

        // the form: moved; a block for the second table, its columns twice
        DB::table('custom_forms')->where('id', $form->id)->update(['custom_table_id' => $second->id]);
        $oldBlock = DB::table('custom_form_blocks')->where('custom_form_id', $form->id)->first();
        $this->assertNotNull($oldBlock);
        $newBlock = $this->copyRow('custom_form_blocks', intval($oldBlock->id), ['form_block_target_table_id' => $second->id]);
        $oldColumn = DB::table('custom_form_columns')->where('custom_form_block_id', $oldBlock->id)->where('form_column_type', FormColumnType::COLUMN)->first();
        $this->assertNotNull($oldColumn);
        foreach ([1, 2] as $time) {
            foreach (['name', 'memo'] as $name) {
                $this->copyRow('custom_form_columns', intval($oldColumn->id), [
                    'custom_form_block_id' => $newBlock,
                    'form_column_target_id' => $this->columnId($second, $name),
                ]);
            }
        }

        // the view: moved; the system columns and the columns of the second table added
        DB::table('custom_views')->where('id', $view->id)->update(['custom_table_id' => $second->id]);
        $rows = DB::table('custom_view_columns')->where('custom_view_id', $view->id)->orderBy('id')->get();
        $viewColumnNames = [];
        foreach ($rows as $row) {
            $values = ['view_column_table_id' => $second->id];
            if (intval($row->view_column_type) === intval(ConditionType::COLUMN)) {
                $name = CustomColumn::where('id', $row->view_column_target_id)->value('column_name');
                $viewColumnNames[] = strval($name);
                $values['view_column_target_id'] = $this->columnId($second, strval($name));
            }
            $this->copyRow('custom_view_columns', intval($row->id), $values);
        }
        // a filter and a sort of the first table, and a filter of the second table twice
        $now = now();
        DB::table('custom_view_filters')->insert([
            'suuid' => short_uuid(), 'custom_view_id' => $view->id, 'view_column_type' => ConditionType::COLUMN,
            'view_column_table_id' => $first->id, 'view_column_target_id' => $this->columnId($first, 'memo'),
            'view_filter_condition' => 1, 'view_filter_condition_value_text' => 'x', 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ([1, 2] as $time) {
            DB::table('custom_view_filters')->insert([
                'suuid' => short_uuid(), 'custom_view_id' => $view->id, 'view_column_type' => ConditionType::COLUMN,
                'view_column_table_id' => $second->id, 'view_column_target_id' => $this->columnId($second, 'memo'),
                'view_filter_condition' => 1, 'view_filter_condition_value_text' => 'x', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        DB::table('custom_view_sorts')->insert([
            'suuid' => short_uuid(), 'custom_view_id' => $view->id, 'view_column_type' => ConditionType::COLUMN,
            'view_column_table_id' => $first->id, 'view_column_target_id' => $this->columnId($first, 'name'),
            'sort' => 1, 'priority' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->fresh();

        return [
            'first' => $first,
            'second' => $second,
            'form' => intval($form->id),
            'view' => intval($view->id),
            'oldBlock' => intval($oldBlock->id),
            'newBlock' => $newBlock,
            'viewColumnNames' => $viewColumnNames,
        ];
    }

    /**
     * The rows that the command could change.
     *
     * @return array<string, mixed>
     */
    protected function snapshot(): array
    {
        $out = [];
        foreach (['custom_forms', 'custom_form_blocks', 'custom_form_columns', 'custom_views', 'custom_view_columns', 'custom_view_filters', 'custom_view_sorts'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(function ($row) {
                return (array) $row;
            })->all();
        }
        return $out;
    }

    /**
     * @return int[]
     */
    protected function formColumns(int $formId): array
    {
        return DB::table('custom_form_columns')
            ->join('custom_form_blocks', 'custom_form_blocks.id', '=', 'custom_form_columns.custom_form_block_id')
            ->where('custom_form_blocks.custom_form_id', $formId)
            ->where('form_column_type', FormColumnType::COLUMN)
            ->orderBy('custom_form_columns.id')
            ->pluck('form_column_target_id')->map(function ($id) {
                return intval($id);
            })->all();
    }

    public function testTheDryRunReportsTheDamageAndChangesNothing(): void
    {
        $d = $this->damage();
        $tables = $d['first']->table_name . ',' . $d['second']->table_name;
        $before = $this->snapshot();

        [$code, $output] = $this->runCheck(['--table' => $tables]);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString("block #{$d['oldBlock']} is for table {$d['first']->table_name}", $output);
        $this->assertStringContainsString('the same column more than once', $output);
        $this->assertStringContainsString('custom_view_columns', $output);
        $this->assertStringContainsString('point at another table', $output);
        $this->assertStringContainsString('repeat an earlier row exactly', $output);
        $this->assertStringContainsString('no form', $output);
        $this->assertStringContainsString('no view of all the data', $output);
        $this->assertStringContainsString("needs a person: form #{$d['form']}", $output);
        $this->assertStringContainsString("needs a person: view #{$d['view']}", $output);
        $this->assertStringNotContainsString('repaired:', $output);

        $this->assertEquals($before, $this->snapshot(), 'The dry run changes nothing.');
    }

    public function testFixRepairsTheSafePartsAndLeavesTheTakenOverOnes(): void
    {
        $d = $this->damage();
        /** @var CustomTable $first */
        $first = $d['first'];
        /** @var CustomTable $second */
        $second = $d['second'];
        $tables = $first->table_name . ',' . $second->table_name;

        [$code, $output] = $this->runCheck(['--table' => $tables, '--fix' => true]);
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('repaired:', $output);
        $this->assertStringContainsString("needs a person: form #{$d['form']}", $output);
        $this->assertStringContainsString("needs a person: view #{$d['view']}", $output);

        // the taken-over form and view stay with the second table, with its columns once
        $this->assertSame(strval($second->id), strval(DB::table('custom_forms')->where('id', $d['form'])->value('custom_table_id')));
        $this->assertSame(strval($second->id), strval(DB::table('custom_views')->where('id', $d['view'])->value('custom_table_id')));
        $this->assertSame([], DB::table('custom_form_blocks')->where('id', $d['oldBlock'])->pluck('id')->all());
        $this->assertSame([$this->columnId($second, 'name'), $this->columnId($second, 'memo')], $this->formColumns($d['form']));

        $viewColumns = DB::table('custom_view_columns')->where('custom_view_id', $d['view'])->get();
        foreach ($viewColumns as $row) {
            $this->assertSame(strval($second->id), strval($row->view_column_table_id));
        }
        $this->assertContains('name', $d['viewColumnNames']);
        $this->assertSame(
            array_map(function ($name) use ($second) {
                return $this->columnId($second, $name);
            }, $d['viewColumnNames']),
            $viewColumns->where('view_column_type', ConditionType::COLUMN)->pluck('view_column_target_id')->map(function ($id) {
                return intval($id);
            })->values()->all()
        );
        $filters = DB::table('custom_view_filters')->where('custom_view_id', $d['view'])->get();
        $this->assertCount(1, $filters);
        $this->assertSame(strval($second->id), strval($filters->first()->view_column_table_id));
        $this->assertSame(0, DB::table('custom_view_sorts')->where('custom_view_id', $d['view'])->count());

        // the first table has a form with its columns and a view of all the data again
        $forms = DB::table('custom_forms')->where('custom_table_id', $first->id)->get();
        $this->assertCount(1, $forms);
        $this->assertSame([$this->columnId($first, 'name'), $this->columnId($first, 'memo')], $this->formColumns(intval($forms->first()->id)));
        $this->assertSame(1, DB::table('custom_views')->where('custom_table_id', $first->id)->where('view_kind_type', ViewKindType::ALLDATA)->count());

        // nothing is left to repair
        [$code, $output] = $this->runCheck(['--table' => $tables]);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('No problems found.', $output);
    }

    public function testACleanSiteReportsNothing(): void
    {
        $table = $this->makeTable('ctvc_', true);
        $before = $this->snapshot();

        // tables with relations (1:n, n:n), select columns, users and organizations: their views
        // show columns of the related tables
        $tables = [
            $table->table_name,
            TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE,
            TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE,
            TestDefine::TESTDATA_TABLE_NAME_PIVOT_TABLE,
            TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE_MANY_TO_MANY,
            TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE_MANY_TO_MANY,
            TestDefine::TESTDATA_TABLE_NAME_PIVOT_TABLE_MANY_TO_MANY,
            TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE_SELECT,
            TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE_SELECT,
            TestDefine::TESTDATA_TABLE_NAME_PIVOT_TABLE_SELECT,
            TestDefine::TESTDATA_TABLE_NAME_PIVOT_TABLE_USER_ORG,
            TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST,
            TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL,
        ];
        [$code, $output] = $this->runCheck(['--table' => implode(',', $tables)]);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('No problems found.', $output);

        [$code, $output] = $this->runCheck(['--table' => implode(',', $tables), '--fix' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertEquals($before, $this->snapshot(), 'Nothing to repair: nothing is changed.');
    }

    public function testAnUnknownTableIsAnError(): void
    {
        [$code, $output] = $this->runCheck(['--table' => 'ctv_no_such_table']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('no such table', $output);
    }
}
