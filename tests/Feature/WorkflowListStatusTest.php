<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\DataItems\Grid\DefaultGrid;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\WorkflowType;
use Exceedone\Exment\Grid\Tools\GridMyWorkflowTasks;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowTable;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The list of a table with a workflow tells which data waits for whom:
 * - the status of the workflow is a column of the list, right after the first column of the table, when the list is the view of all the data
 *   still as Exment made it (made after the workflow started, or the workflow starts later);
 * - a button "waiting for me" leads to the same list with the filter "work users" on.
 * Lists somebody saved and lists made before are not changed; a table without a workflow has
 * neither.
 *
 * Makes tables and workflows (no transaction): they are deleted at the end. No setting is changed.
 */
class WorkflowListStatusTest extends FeatureTestBase
{
    /** @var string[] */
    protected $tables = [];

    /** @var int[] */
    protected $workflows = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        foreach ($this->workflows as $id) {
            $workflow = Workflow::withTrashed()->find($id);
            if (isset($workflow)) {
                $workflow->forceDelete();
            }
        }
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

    protected function addColumn(string $table, string $name): void
    {
        $this->post(admin_url("column/$table"), [
            'column_name' => $name,
            'column_view_name' => 'Label ' . $name,
            'column_type' => 'text',
            'options' => ['index_enabled' => '1'],
            'add_custom_form_flg' => '1',
            'add_custom_view_flg' => '0',
        ]);
        $this->fresh();
        $this->assertNotNull(CustomColumn::getEloquent($name, $table), "the column $name was made");
    }

    /**
     * A workflow that is set up, started on the table today.
     */
    protected function startWorkflow(string $tableName): void
    {
        $table = CustomTable::where('table_name', $tableName)->firstOrFail();
        $workflow = new Workflow();
        $workflow->workflow_type = WorkflowType::TABLE;
        $workflow->workflow_view_name = 'wls ' . $tableName;
        $workflow->start_status_name = 'Draft';
        $workflow->setting_completed_flg = true;
        $workflow->save();
        $this->workflows[] = intval($workflow->id);

        $workflowTable = new WorkflowTable();
        $workflowTable->workflow_id = $workflow->id;
        $workflowTable->custom_table_id = $table->id;
        $workflowTable->active_flg = true;
        $workflowTable->save();
        $this->fresh();
    }

    protected function allDataView(string $tableName): ?CustomView
    {
        $table = CustomTable::where('table_name', $tableName)->firstOrFail();
        return CustomView::where('custom_table_id', $table->id)->where('view_kind_type', ViewKindType::ALLDATA)->first();
    }

    /**
     * The columns of the view of all the data in order: the name of a column of the table,
     * "workflow" for a column of the workflow, "system" for a system column.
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
            } elseif ($row->view_column_type == ConditionType::WORKFLOW) {
                $out[] = 'workflow';
            } else {
                $out[] = 'system';
            }
        }
        return $out;
    }

    public function testAListMadeAfterTheWorkflowStartedHasTheStatus(): void
    {
        $name = $this->makeTable('wla_');
        $this->addColumn($name, 'c1');
        $this->addColumn($name, 'c2');
        $this->addColumn($name, 'c3');
        $this->startWorkflow($name);
        $this->assertNull($this->allDataView($name), 'No view is made before the list is opened.');

        $this->get(admin_url("data/$name"))->assertOk()
            ->assertSee(exmtrans('common.workflow_status'))
            ->assertSee('exm-my-workflow-tasks', false);
        $this->fresh();
        $this->assertSame(['system', 'c1', 'workflow', 'c2', 'c3', 'system', 'system'], $this->viewColumns($name));
    }

    public function testAWorkflowStartedLaterAddsTheStatusToAListStillAsExmentMadeIt(): void
    {
        $name = $this->makeTable('wlb_');
        $this->addColumn($name, 'c1');
        $this->addColumn($name, 'c2');
        $this->addColumn($name, 'c3');
        $this->get(admin_url("data/$name"))->assertOk()->assertDontSee('exm-my-workflow-tasks', false);
        $this->fresh();
        $this->assertSame(['system', 'c1', 'c2', 'c3', 'system', 'system'], $this->viewColumns($name));

        $this->startWorkflow($name);
        $this->assertSame(['system', 'c1', 'workflow', 'c2', 'c3', 'system', 'system'], $this->viewColumns($name));

        // saved again (the dates of the workflow changed, for example): once only
        foreach (WorkflowTable::where('custom_table_id', CustomTable::getEloquent($name)->id)->get() as $workflowTable) {
            $workflowTable->active_start_date = null;
            $workflowTable->active_flg = true;
            $workflowTable->save();
        }
        $this->fresh();
        $this->assertSame(['system', 'c1', 'workflow', 'c2', 'c3', 'system', 'system'], $this->viewColumns($name));

        $this->get(admin_url("data/$name"))->assertOk()
            ->assertSee(exmtrans('common.workflow_status'))
            ->assertSee(exmtrans('workflow.my_tasks.label'));
    }

    public function testAListSavedByAPersonIsLeftAlone(): void
    {
        $name = $this->makeTable('wlc_');
        $this->addColumn($name, 'c1');
        $this->addColumn($name, 'c2');
        $this->addColumn($name, 'c3');
        $this->get(admin_url("data/$name"))->assertOk();
        $this->fresh();
        $view = $this->allDataView($name);
        $this->assertNotNull($view);
        // saved on the view page
        $this->patch(admin_url("view/$name/{$view->id}"), ['view_view_name' => 'Saved by a person'])
            ->assertRedirect(admin_url("view/$name"))->assertSessionHasNoErrors();
        $this->fresh();

        $this->assertUnchangedWhenTheWorkflowStarts($name);
    }

    public function testAListMadeBeforeIsLeftAlone(): void
    {
        $name = $this->makeTable('wld_');
        $this->addColumn($name, 'c1');
        $this->addColumn($name, 'c2');
        $this->addColumn($name, 'c3');
        $this->get(admin_url("data/$name"))->assertOk();
        $this->fresh();
        $view = $this->allDataView($name);
        $this->assertNotNull($view);
        // as a version before made it: no mark
        $options = is_array($view->options) ? $view->options : [];
        unset($options[CustomView::OPTION_AUTO_COLUMNS]);
        \DB::table('custom_views')->where('id', $view->id)->update(['options' => json_encode($options)]);
        $this->fresh();

        $this->assertUnchangedWhenTheWorkflowStarts($name);
    }

    protected function assertUnchangedWhenTheWorkflowStarts(string $name): void
    {
        $this->startWorkflow($name);
        $this->assertSame(['system', 'c1', 'c2', 'c3', 'system', 'system'], $this->viewColumns($name));
        // the button is there all the same: it is the filter the panel has already
        $this->get(admin_url("data/$name"))->assertOk()->assertSee('exm-my-workflow-tasks', false);
        $this->fresh();
        $this->assertSame(['system', 'c1', 'c2', 'c3', 'system', 'system'], $this->viewColumns($name));
    }

    public function testTheButtonLeadsToTheDataWaitingForTheUserOnly(): void
    {
        // a table of the test data with a workflow, as a user who is not an administrator
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_DEV1_USERC));
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $view = CustomView::getAllData($table);
        $this->assertTrue(GridMyWorkflowTasks::available($table, $view));

        $tool = new GridMyWorkflowTasks($table, $view);
        $this->assertFalse($tool->isOn());
        $url = $tool->url(true);
        $this->assertStringContainsString('workflow_work_users', $url);
        $this->assertStringContainsString('execute_filter=1', $url);

        // the rows of that list: the user is a work user of each
        parse_str(strval(parse_url($url, PHP_URL_QUERY)), $query);
        request()->merge($query);
        $grid = (new DefaultGrid($table, $view))->grid();
        $grid->getFilter()->disableIdFilter(false);
        $grid->paginate(100);
        $me = \Exment::user()->base_user->id;
        foreach ($grid->applyFilter(false) as $row) {
            $ids = [];
            foreach ($row->workflow_work_users as $user) {
                $ids[] = $user->id;
            }
            $this->assertContains($me, $ids, 'row ' . $row->id);
        }

        // the page with the filter on: the button is highlighted and leads back
        $this->get($url)->assertOk()->assertSee('aria-pressed="true"', false);
    }

    public function testATableWithoutAWorkflowHasNeither(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        $this->assertNull(Workflow::getWorkflowByTable($table));
        $this->assertFalse(GridMyWorkflowTasks::available($table, CustomView::getAllData($table)));
        $this->get(admin_url('data/' . $table->table_name))->assertOk()->assertDontSee('exm-my-workflow-tasks', false);
    }

    public function testTheRequestPackListsHaveTheStatus(): void
    {
        if (!CustomTable::getEloquent('request_ringi')) {
            (new \Exceedone\Exment\Services\TemplateImportExport\TemplateImporter())->importTemplate([json_encode(['template_type' => 'local', 'template_name' => 'request_pack'])]);
            $this->fresh();
        }
        $table = CustomTable::getEloquent('request_ringi');
        $this->assertInstanceOf(CustomTable::class, $table);
        $this->assertNotNull(Workflow::getWorkflowByTable($table));
        $view = CustomView::getAllData($table);
        $this->assertTrue($view->custom_view_columns()->where('view_column_type', ConditionType::WORKFLOW)->exists(), 'The list of the requests has the status of the workflow.');
    }

    /**
     * Every table of the request pack that the workflow covers: the status is right after the first
     * column of the table (each table has its own columns in its own list).
     */
    public function testTheRequestPackListsHaveTheStatusAfterTheirFirstColumn(): void
    {
        if (!CustomTable::getEloquent('request_ringi')) {
            (new \Exceedone\Exment\Services\TemplateImportExport\TemplateImporter())->importTemplate([json_encode(['template_type' => 'local', 'template_name' => 'request_pack'])]);
            $this->fresh();
        }
        foreach (['request_ringi', 'request_expense', 'request_trip', 'request_payment', 'request_leave'] as $name) {
            $table = CustomTable::getEloquent($name);
            $this->assertInstanceOf(CustomTable::class, $table, $name);
            CustomView::getAllData($table);
            $this->fresh();
            $columns = $this->viewColumns($name);
            $own = CustomColumn::where('custom_table_id', $table->id)->pluck('column_name')->all();
            $this->assertSame('system', $columns[0], $name);
            $this->assertContains($columns[1], $own, "$name: a column of its own table comes first");
            $this->assertSame('workflow', $columns[2], "$name: then the status");
            $this->assertCount(1, array_keys($columns, 'workflow'), "$name: the status once");
            foreach ($columns as $column) {
                $this->assertStringStartsNotWith('other:', $column, "$name: no column of another table");
            }
        }
    }
}
