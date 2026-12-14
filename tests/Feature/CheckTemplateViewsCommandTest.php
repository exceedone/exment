<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\SafetyCheck\SafetyCheckDefine;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * exment:check-template-views: the forms and views an import of a template took over before
 * 7.3.6 / 8.0.0 (made here in the data, as that import wrote them).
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
        // a table made a system table by a test can be deleted again
        DB::table('custom_tables')->whereIn('table_name', $this->tables)->update(['system_flg' => 0]);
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
        $table = CustomTable::where('table_name', $name)->firstOrFail();
        foreach (['name' => true, 'memo' => false] as $column => $indexed) {
            if ($formAndView) {
                $this->post(admin_url("column/$name"), [
                    'column_name' => $column,
                    'column_view_name' => $column,
                    'column_type' => 'text',
                    'options' => ['index_enabled' => $indexed ? '1' : '0'],
                    'add_custom_form_flg' => '1',
                    'add_custom_view_flg' => '1',
                ]);
            } else {
                // as a table made by the import: no form and no view of its own (it takes them over)
                CustomColumn::create([
                    'custom_table_id' => $table->id,
                    'column_name' => $column,
                    'column_view_name' => $column,
                    'column_type' => 'text',
                    'options' => [],
                ]);
            }
            $this->fresh();
        }
        $this->assertGreaterThan(0, $this->columnId($table, 'name'));
        $this->assertGreaterThan(0, $this->columnId($table, 'memo'));
        if ($formAndView) {
            CustomView::getAllData($table);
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
        // and the system tables as an install makes them: some have no form or no view of all
        // the data by design (document, comment, base_info, line_flex_template, safety_check_*...)
        $tables = array_values(array_unique(array_merge($tables, $this->systemTableNames())));
        $forms = DB::table('custom_forms')->count();
        $views = DB::table('custom_views')->count();

        [$code, $output] = $this->runCheck(['--table' => implode(',', $tables)]);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('No problems found.', $output);

        [$code, $output] = $this->runCheck(['--table' => implode(',', $tables), '--fix' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertEquals($before, $this->snapshot(), 'Nothing to repair: nothing is changed.');
        $this->assertSame($forms, DB::table('custom_forms')->count(), 'No form is made.');
        $this->assertSame($views, DB::table('custom_views')->count(), 'No view is made.');

        // and on all the tables of the site (other tests may leave tables of their own): no
        // system table is reported
        [$code, $output] = $this->runCheck([]);
        $this->assertSame([], array_values(array_intersect($this->systemTableNames(), $this->reported($output))), $output);
    }

    /**
     * The tables reported without a form or a view of all the data.
     *
     * @return string[]
     */
    protected function reported(string $output): array
    {
        $out = [];
        $table = null;
        foreach (preg_split('/\r\n|\n|\r/u', $output) ?: [] as $line) {
            if (preg_match('/^table (\S+) \(#\d+\)$/u', $line, $match) === 1) {
                $table = $match[1];
                continue;
            }
            if (isset($table) && preg_match('/^  (repaired: )?no (form|view of all the data)\b/u', $line) === 1) {
                $out[$table] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * The system tables of the site (system_flg, or a table of Exment's own).
     *
     * @return string[]
     */
    protected function systemTableNames(): array
    {
        $names = array_merge(array_values(SystemTableName::toArray()), [SafetyCheckDefine::TABLE_EVENT, SafetyCheckDefine::TABLE_ANSWER]);
        $out = DB::table('custom_tables')
            ->where(function ($query) use ($names) {
                $query->where('system_flg', 1)->orWhereIn('table_name', $names);
            })
            ->orderBy('id')->pluck('table_name')->map(function ($name) {
                return strval($name);
            })->all();
        $this->assertContains(SystemTableName::USER, $out);
        $this->assertContains(SystemTableName::DOCUMENT, $out);
        return $out;
    }

    public function testATableWhoseFormWasDeletedIsReportedAndGivenOne(): void
    {
        // a table of the site with columns, whose form was deleted (no form or view of another
        // table holds its columns): reported all the same, and --fix makes the default form
        $table = $this->makeTable('ctvd_', true);
        $formIds = DB::table('custom_forms')->where('custom_table_id', $table->id)->pluck('id')->all();
        $this->assertCount(1, $formIds);
        $blockIds = DB::table('custom_form_blocks')->whereIn('custom_form_id', $formIds)->pluck('id')->all();
        DB::table('custom_form_columns')->whereIn('custom_form_block_id', $blockIds)->delete();
        DB::table('custom_form_blocks')->whereIn('id', $blockIds)->delete();
        DB::table('custom_forms')->whereIn('id', $formIds)->delete();
        $this->fresh();
        $before = $this->snapshot();

        [$code, $output] = $this->runCheck(['--table' => $table->table_name]);
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('no form (--fix makes the default form', $output);
        $this->assertStringNotContainsString('no view of all the data', $output);
        $this->assertStringNotContainsString('seems to be', $output);
        $this->assertEquals($before, $this->snapshot(), 'The dry run changes nothing.');

        [$code, $output] = $this->runCheck(['--table' => $table->table_name, '--fix' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('repaired: no form: made the default form', $output);
        $forms = DB::table('custom_forms')->where('custom_table_id', $table->id)->get();
        $this->assertCount(1, $forms);
        $this->assertSame([$this->columnId($table, 'name'), $this->columnId($table, 'memo')], $this->formColumns(intval($forms->first()->id)));

        [$code, $output] = $this->runCheck(['--table' => $table->table_name]);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('No problems found.', $output);
    }

    public function testThreeImportsReportAndRepairTheFirstAndTheSecondTable(): void
    {
        // the same template imported three times under other names: the form and the view of
        // the first table went to the second, then to the third; the third import changed what
        // the second had written for its table into its own, so nothing points at the second
        // table any more (the rows of the first one are still there)
        $d = $this->damage();
        /** @var CustomTable $first */
        $first = $d['first'];
        /** @var CustomTable $second */
        $second = $d['second'];
        $third = $this->makeTable('ctve_', false);
        $map = [];
        foreach (['name', 'memo'] as $name) {
            $map[$this->columnId($second, $name)] = $this->columnId($third, $name);
        }

        DB::table('custom_forms')->where('id', $d['form'])->update(['custom_table_id' => $third->id]);
        DB::table('custom_form_blocks')->where('custom_form_id', $d['form'])->where('form_block_target_table_id', $second->id)
            ->update(['form_block_target_table_id' => $third->id]);
        foreach ($map as $from => $to) {
            DB::table('custom_form_columns')->where('custom_form_block_id', $d['newBlock'])->where('form_column_target_id', $from)
                ->update(['form_column_target_id' => $to]);
        }
        DB::table('custom_views')->where('id', $d['view'])->update(['custom_table_id' => $third->id]);
        foreach (['custom_view_columns', 'custom_view_filters', 'custom_view_sorts'] as $child) {
            foreach ($map as $from => $to) {
                DB::table($child)->where('custom_view_id', $d['view'])->where('view_column_type', ConditionType::COLUMN)->where('view_column_target_id', $from)
                    ->update(['view_column_target_id' => $to]);
            }
            DB::table($child)->where('custom_view_id', $d['view'])->where('view_column_table_id', $second->id)
                ->update(['view_column_table_id' => $third->id]);
        }
        $this->fresh();
        foreach ([$first, $second] as $table) {
            $this->assertSame(0, DB::table('custom_forms')->where('custom_table_id', $table->id)->count());
            $this->assertSame(0, DB::table('custom_views')->where('custom_table_id', $table->id)->count());
        }
        $tables = implode(',', [$first->table_name, $second->table_name, $third->table_name]);
        $before = $this->snapshot();

        [$code, $output] = $this->runCheck(['--table' => $tables]);
        $this->assertSame(1, $code, $output);
        $reported = $this->reported($output);
        sort($reported);
        $expected = [$first->table_name, $second->table_name];
        sort($expected);
        $this->assertSame($expected, $reported, $output);
        // where the form and view of the first table seem to be
        $this->assertStringContainsString("no form (its form seems to be form #{$d['form']} ", $output);
        $this->assertStringContainsString("no view of all the data (its view seems to be view #{$d['view']} ", $output);
        $this->assertStringContainsString("of table {$third->table_name} (#{$third->id})", $output);
        $this->assertEquals($before, $this->snapshot(), 'The dry run changes nothing.');

        [$code, $output] = $this->runCheck(['--table' => $tables, '--fix' => true]);
        $this->assertSame(1, $code, $output); // the taken-over form and view need a person
        foreach ([$first, $second] as $table) {
            $forms = DB::table('custom_forms')->where('custom_table_id', $table->id)->get();
            $this->assertCount(1, $forms, $table->table_name);
            $this->assertSame([$this->columnId($table, 'name'), $this->columnId($table, 'memo')], $this->formColumns(intval($forms->first()->id)));
            $this->assertSame(1, DB::table('custom_views')->where('custom_table_id', $table->id)->where('view_kind_type', ViewKindType::ALLDATA)->count(), $table->table_name);
        }
        // the third table keeps the taken-over form and view, with its own columns once
        $this->assertSame(strval($third->id), strval(DB::table('custom_forms')->where('id', $d['form'])->value('custom_table_id')));
        $this->assertSame([$this->columnId($third, 'name'), $this->columnId($third, 'memo')], $this->formColumns($d['form']));

        [$code, $output] = $this->runCheck(['--table' => $tables]);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('No problems found.', $output);
    }

    public function testASystemTableIsNotGivenAFormOrAView(): void
    {
        // the take-over, on a system table: no form or view is made for it
        $d = $this->damage();
        DB::table('custom_tables')->where('id', $d['first']->id)->update(['system_flg' => 1]);
        $this->fresh();
        $before = $this->snapshot();

        [$code, $output] = $this->runCheck(['--table' => $d['first']->table_name]);
        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString('no form', $output);

        [$code, $output] = $this->runCheck(['--table' => $d['first']->table_name, '--fix' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertEquals($before, $this->snapshot(), 'Nothing is made for a system table.');
    }

    public function testTheTakenOverTableIsFoundWhenOnlyItIsChecked(): void
    {
        // the form and view holding its columns are of the other table, which is not checked
        $d = $this->damage();

        [$code, $output] = $this->runCheck(['--table' => $d['first']->table_name]);
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('no form', $output);
        $this->assertStringContainsString('no view of all the data', $output);
    }

    public function testAnUnknownTableIsAnError(): void
    {
        [$code, $output] = $this->runCheck(['--table' => 'ctv_no_such_table']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('no such table', $output);
    }
}
