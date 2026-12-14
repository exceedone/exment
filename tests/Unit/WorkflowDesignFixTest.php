<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Controllers\WorkflowController;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\WorkflowType;
use Exceedone\Exment\Enums\WorkflowWorkTargetType;
use Exceedone\Exment\Middleware\Initialize;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowAction;
use Exceedone\Exment\Model\WorkflowStatus;
use Exceedone\Exment\Model\WorkflowValue;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Admin;
use ExmentAdminCore\Admin\Form;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ViewErrorBag;

/**
 * The workflow designer (/admin/workflow/{id}/design) and the step 1 / step 2
 * screens it shares its tables with.
 *
 * Every test drives the controller the way the screen does - the designer's
 * JSON post, step 1's save hook, step 2's form - against the workflows
 * WorkflowTestDataSeeder creates:
 *   - workflow_common_company        completed setting, statuses middle / temp / end
 *   - workflow_common_no_complete    setting not completed, statuses waiting / completed
 *   - workflow_for_individual_table  completed setting; action3 sends status1 back to start
 */
class WorkflowDesignFixTest extends UnitTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    /**
     * Once the setting is completed, step 1 no longer lets a status be added,
     * deleted or moved, and the completed status follows from that order. The
     * designer must refuse the same, and still allow a rename.
     *
     * @return void
     */
    public function testCompletedSettingLocksTheStatusesInTheDesigner()
    {
        $workflow = $this->workflow('workflow_common_company');
        // A status no record uses, so that removing it is refused for the lock
        // and not because data sits in it.
        $spare = $this->createStatus($workflow, 'spare');

        $data = $this->designData($workflow);
        $this->assertTrue($data['activated'], 'The fixture must be a completed setting.');
        $base = $this->payloadOf($data);

        $payload = $base;
        $payload['statuses'][] = ['id' => null, 'key' => 'n1', 'name' => 'added', 'datalock' => 0, 'completed' => 0];
        $response = $this->postDesign($workflow, $payload);
        $this->assertSame(422, $response->getStatusCode(), 'Adding a status to a completed setting must be refused.');
        $this->assertFalse(
            WorkflowStatus::where('workflow_id', $workflow->id)->where('status_name', 'added')->exists(),
            'The refused status must not be stored.'
        );

        $payload = $base;
        $payload['statuses'] = array_values(array_filter($payload['statuses'], function ($status) use ($spare) {
            return strval($status['id']) !== strval($spare->id);
        }));
        $response = $this->postDesign($workflow, $payload);
        $this->assertSame(422, $response->getStatusCode(), 'Deleting a status of a completed setting must be refused.');
        $this->assertTrue(WorkflowStatus::where('id', $spare->id)->exists(), 'The status must still be there.');

        $payload = $base;
        $flipped = null;
        foreach ($payload['statuses'] as &$status) {
            if (!$status['completed']) {
                $status['completed'] = 1;
                $flipped = $status['id'];
                break;
            }
        }
        unset($status);
        $response = $this->postDesign($workflow, $payload);
        $this->assertSame(422, $response->getStatusCode(), 'Changing the completed status of a completed setting must be refused.');
        $this->assertFalse(boolval($this->findStatus($flipped)->completed_flg), 'The completed flag must not change.');

        // A rename stays allowed, as it is on step 1.
        $payload = $base;
        $payload['statuses'][0]['name'] = 'renamed';
        $response = $this->postDesign($workflow, $payload);
        $this->assertSame(200, $response->getStatusCode(), 'Renaming a status must still be allowed: ' . $response->getContent());
        $this->assertSame('renamed', $this->findStatus($payload['statuses'][0]['id'])->status_name);
    }

    /**
     * Before the setting is completed, step 1 marks exactly one status - the
     * last one - as completed and rewrites the flags on its next save. The
     * designer must not store more than one.
     *
     * @return void
     */
    public function testDesignerAllowsOnlyOneCompletedStatusBeforeTheSettingIsCompleted()
    {
        $workflow = $this->workflow('workflow_common_no_complete');
        $data = $this->designData($workflow);
        $this->assertFalse($data['activated'], 'The fixture must be a setting that is not completed.');

        $payload = $this->payloadOf($data);
        foreach ($payload['statuses'] as &$status) {
            $status['completed'] = 1;
        }
        unset($status);

        $response = $this->postDesign($workflow, $payload);
        $this->assertSame(422, $response->getStatusCode(), 'Two completed statuses must be refused.');
        $this->assertContains(
            exmtrans('workflow.design.message.completed_only_one'),
            (array)array_get(json_decode(strval($response->getContent()), true), 'errors'),
            'The refusal must say why.'
        );
        $this->assertSame(
            1,
            WorkflowStatus::where('workflow_id', $workflow->id)->where('completed_flg', 1)->count(),
            'Only the original completed status may stay completed.'
        );
    }

    /**
     * A completed setting may hold several completed statuses (a template can
     * ship them). Saving step 1 - only a rename is possible there by then -
     * must not turn all but the last back into unfinished statuses.
     *
     * @return void
     */
    public function testStepOneKeepsTheCompletedFlagsOfACompletedSetting()
    {
        $workflow = $this->workflow('workflow_common_company');
        $first = $workflow->workflow_statuses()->first();
        $first->completed_flg = 1;
        $first->save();

        $this->bootAdmin();
        $form = $this->callProtectedMethod(new WorkflowController(), 'statusForm', $workflow->id);
        $form->edit($workflow->id);
        $this->callProtectedMethod($form, 'callSavedInTransaction');

        $this->assertTrue(
            boolval($this->findStatus($first->id)->completed_flg),
            'Step 1 must keep a completed flag of a completed setting.'
        );
    }

    /**
     * Step 2 shows the action that leaves the start status in its first row:
     * that row has no delete button and its work target is fixed. Actions
     * come back in id order, and the designer can leave another action with
     * the lowest id, so the rows have to be put start-first.
     *
     * @return void
     */
    public function testStepTwoListsTheStartActionFirst()
    {
        $workflow = $this->workflow('workflow_for_individual_table');
        $this->redrawActionsBeforeTheSendBack($workflow);

        $this->bootAdmin();
        $form = $this->callProtectedMethod(new WorkflowController(), 'actionForm', $workflow->id);
        $form->edit($workflow->id);

        $first = $form->model()->workflow_actions->first();
        $this->assertSame('start', strval($first->status_from), 'The first row of step 2 must be an action from the start status.');
    }

    /**
     * The ignore_work box of step 2 must follow the row's own status_from.
     * The first row used to never draw it, and a missing box is stored as 0,
     * so an action from another status that ended up first lost its
     * ignore_work on every save of step 2.
     *
     * @return void
     */
    public function testStepTwoKeepsIgnoreWorkOfAnActionThatIsNotFromStart()
    {
        $workflow = $this->workflow('workflow_for_individual_table');
        $send_back = $this->redrawActionsBeforeTheSendBack($workflow);

        $rows = $this->stepTwoRows($workflow);
        $this->assertArrayHasKey(strval($send_back->id), $rows, 'The send-back action must be listed.');
        $row = $rows[strval($send_back->id)];
        $this->assertMatchesRegularExpression(
            '#name="workflow_actions\[' . $send_back->id . '\]\[ignore_work\]"[^>]*checked#',
            $row,
            'The send-back action must keep a checked ignore_work box.'
        );
    }

    /**
     * Only the first row - the start action that has to stay a work action -
     * goes without the ignore_work box. Another action from the start
     * status, such as applying on someone's behalf, has always offered it,
     * and a box that is not drawn is saved as 0, so hiding it there too
     * dropped that action's ignore_work on every save of step 2.
     *
     * @return void
     */
    public function testStepTwoKeepsIgnoreWorkOfASecondStartAction()
    {
        $workflow = $this->workflow('workflow_for_individual_table');
        $payload = $this->payloadOf($this->designData($workflow));
        $proxy = null;
        foreach ($payload['actions'] as $action) {
            if ($action['status_from'] === 'start') {
                $proxy = $action;
                break;
            }
        }
        $this->assertNotNull($proxy, 'The fixture must have a start action.');
        $proxy['id'] = null;
        $proxy['key'] = 'proxy';
        $proxy['name'] = 'proxy apply';
        $proxy['ignore_work'] = 1;
        foreach ($proxy['destinations'] as &$destination) {
            $destination['id'] = null;
        }
        unset($destination);
        $payload['actions'][] = $proxy;

        $response = $this->postDesign($workflow, $payload);
        $this->assertSame(200, $response->getStatusCode(), 'Adding a second start action must save: ' . $response->getContent());
        $second = WorkflowAction::where('workflow_id', $workflow->id)->where('action_name', 'proxy apply')->firstOrFail();
        $this->assertTrue(boolval($second->ignore_work), 'The second start action must be stored as ignore_work.');
        System::clearRequestSession();
        System::clearCache();

        $rows = $this->stepTwoRows($workflow);
        $first_id = (string)array_key_first($rows);
        $this->assertNotSame(strval($second->id), $first_id, 'The second start action must not be the first row.');
        $this->assertStringNotContainsString(
            '[ignore_work]',
            $rows[$first_id],
            'The first row must still go without an ignore_work box.'
        );
        $this->assertArrayHasKey(strval($second->id), $rows, 'The second start action must be listed.');
        $this->assertMatchesRegularExpression(
            '#name="workflow_actions\[' . $second->id . '\]\[ignore_work\]"[^>]*checked#',
            $rows[strval($second->id)],
            'The second start action must keep a checked ignore_work box.'
        );
    }

    /**
     * Step 2 offers only "set in advance" on the first action out of the
     * start status. The designer must refuse "get from the user's info"
     * there, name the action in the message, and still accept it on any
     * other action - including a start action added after the saved one,
     * wherever it sits in the payload.
     *
     * @return void
     */
    public function testDesignerAcceptsOnlySetInAdvanceOnTheFirstAction()
    {
        $boss = CustomColumn::getEloquent('boss', SystemTableName::USER);
        $this->assertNotNull($boss, 'The fixture user table must have the boss column.');
        $by_userinfo = function (array $action) use ($boss) {
            $action['work_target_type'] = WorkflowWorkTargetType::GET_BY_USERINFO;
            $action['targets'] = ['login_user_column' => [strval($boss->id)]];
            return $action;
        };
        $table_id = CustomTable::getEloquent('custom_value_edit')->id;

        $payload = $this->newTablePayload($table_id);
        $payload['actions'][0] = $by_userinfo($payload['actions'][0]);
        $response = $this->createDesign($payload);
        $this->assertSame(422, $response->getStatusCode(), 'The first action must not take its users from the user info.');
        $this->assertContains(
            exmtrans('workflow.design.message.first_start_fix_only')
                . ' (' . exmtrans('workflow.design.fmt_quote', ['name' => 'go']) . ')',
            json_decode((string)$response->getContent(), true)['errors'],
            'The message must name the first action.'
        );

        $payload = $this->newTablePayload($table_id);
        $payload['actions'][1] = $by_userinfo($payload['actions'][1]);
        $response = $this->createDesign($payload);
        $this->assertSame(200, $response->getStatusCode(), 'A later action may take its users from the user info: ' . $response->getContent());

        $workflow = $this->workflow('workflow_for_individual_table');
        $payload = $this->payloadOf($this->designData($workflow));
        $later = null;
        foreach ($payload['actions'] as $action) {
            if ($action['status_from'] === 'start') {
                $later = $action;
                break;
            }
        }
        $this->assertNotNull($later, 'The fixture must have a start action.');
        $later = $by_userinfo($later);
        $later['id'] = null;
        $later['key'] = 'later';
        $later['name'] = 'later way in';
        foreach ($later['destinations'] as &$destination) {
            $destination['id'] = null;
        }
        unset($destination);
        array_unshift($payload['actions'], $later);
        $response = $this->postDesign($workflow, $payload);
        $this->assertSame(200, $response->getStatusCode(), 'A start action added after the saved one is not the first: ' . $response->getContent());
    }

    /**
     * Creating a workflow from the designer must accept only a table step 1
     * offers - not a system table such as the user table.
     *
     * @return void
     */
    public function testDesignerCreateRefusesATableStepOneDoesNotOffer()
    {
        $before = Workflow::count();

        $payload = $this->newTablePayload(CustomTable::getEloquent(SystemTableName::USER)->id);
        $response = $this->createDesign($payload);
        $this->assertSame(422, $response->getStatusCode(), 'A workflow on the user table must be refused.');
        $this->assertSame($before, Workflow::count(), 'No workflow may be created.');

        $payload = $this->newTablePayload(CustomTable::getEloquent('custom_value_edit')->id);
        $response = $this->createDesign($payload);
        $this->assertSame(200, $response->getStatusCode(), 'A table step 1 offers must still work: ' . $response->getContent());
    }

    /**
     * "actions" is posted by a script, so it can be anything. Counting it
     * threw a TypeError for a string, a number or null - an HTTP 500 instead
     * of the validation error the rest of the payload gets. So did an object
     * with string keys (numbering an action as '#' . ($index + 1)) and an
     * action holding a list where a value belongs (strval()).
     *
     * @return void
     */
    public function testDesignerRefusesActionsThatAreNotAList()
    {
        $before = Workflow::count();
        $table_id = CustomTable::getEloquent('custom_value_edit')->id;

        $valid = $this->newTablePayload($table_id)['actions'];
        foreach (['not a list', 5, true, null, ['x' => ['name' => '']], ['x' => $valid[0], 'y' => $valid[1]]] as $actions) {
            $payload = $this->newTablePayload($table_id);
            $payload['actions'] = $actions;

            $response = $this->createDesign($payload);
            $this->assertSame(422, $response->getStatusCode(), 'actions = ' . var_export($actions, true) . ' must be refused: ' . $response->getContent());

            // said as "must be an array", not read as one action with no name
            $errors = (array)array_get(json_decode((string)$response->getContent(), true), 'errors', []);
            $this->assertSame(
                [trans('validation.array', ['attribute' => exmtrans('workflow.workflow_actions')])],
                array_values(array_filter($errors, function ($error) {
                    return strpos($error, exmtrans('workflow.workflow_actions')) !== false;
                })),
                'actions = ' . var_export($actions, true)
            );
        }

        // a list holding an action that is not shaped as the designer sends it:
        // a list where a value belongs ended in "Array to string conversion"
        $one = $valid[0];
        $malformed = [
            1 => [['abc']],
            2 => [[array_merge($one, ['name' => ['a']])]],
            3 => [[array_merge($one, ['status_from' => ['start']])]],
            4 => [[array_merge($one, ['work_target_type' => ['fix']])]],
            5 => [[array_merge($one, ['flow_next_type' => ['some']])]],
            6 => [[array_merge($one, ['destinations' => [['id' => null, 'status_to' => ['n1'], 'enabled' => 1]]])]],
            7 => [[$valid[0], array_merge($valid[1], ['targets' => ['system' => [['created_user']]]])], 2],
        ];
        foreach ($malformed as $case) {
            $actions = $case[0];
            $payload = $this->newTablePayload($table_id);
            $payload['actions'] = $actions;

            $response = $this->createDesign($payload);
            $this->assertSame(422, $response->getStatusCode(), 'actions = ' . var_export($actions, true) . ' must be refused: ' . $response->getContent());

            $errors = (array)array_get(json_decode((string)$response->getContent(), true), 'errors', []);
            $this->assertContains(
                trans('validation.array', ['attribute' => exmtrans('workflow.workflow_actions')]) . ' (#' . ($case[1] ?? 1) . ')',
                $errors,
                'actions = ' . var_export($actions, true)
            );
        }
        $this->assertSame($before, Workflow::count(), 'No workflow may be created.');

        // and the same payload with a real list still goes through
        $response = $this->createDesign($this->newTablePayload($table_id));
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
    }

    /**
     * The designer's boot data is printed into a script block. A name such as
     * "<!--<script>" must not be able to change how the browser reads it.
     *
     * @return void
     */
    public function testDesignerPageEscapesNamesInsideItsScript()
    {
        $workflow = $this->workflow('workflow_common_company');
        $status = $workflow->workflow_statuses()->first();
        $status->status_name = '<!--<script>';
        $status->save();

        $this->bootAdmin();
        $html = view('exment::workflow.design', ['design_data' => $this->designData($workflow)])->render();

        $this->assertStringNotContainsString('<!--<script>', $html, 'The name must not appear raw in the page.');
        // The form the boot data must carry it in, "<" and ">" as JSON hex escapes.
        $hex = trim(strval(json_encode('<!--<script>', JSON_HEX_TAG)), '"');
        $this->assertStringContainsString($hex, $html, 'The name must be hex-escaped in the boot data.');

        // The flow preview on step 2 prints the same names into its own script.
        System::clearRequestSession();
        System::clearCache();
        $preview = $this->callProtectedMethod(new WorkflowController(), 'getDesignerHtml', Workflow::find($workflow->id));
        $this->assertStringNotContainsString('<!--<script>', $preview, 'The step 2 preview must not print the name raw.');
        $this->assertStringContainsString($hex, $preview, 'The step 2 preview must hex-escape the name.');
    }

    /**
     * workflows.workflow_view_name holds 30 characters, so both the designer
     * and step 1 must refuse a longer name instead of failing the insert or
     * cutting the name.
     *
     * @return void
     */
    public function testWorkflowNameIsLimitedToThirtyCharacters()
    {
        $workflow = $this->workflow('workflow_common_no_complete');
        $payload = $this->payloadOf($this->designData($workflow));
        $payload['workflow_view_name'] = str_repeat('n', 31);

        $response = $this->postDesign($workflow, $payload);
        $this->assertSame(422, $response->getStatusCode(), 'The designer must refuse a 31 character name.');

        $this->bootAdmin();
        $form = $this->callProtectedMethod(new WorkflowController(), 'statusForm', $workflow->id);
        $messages = $form->validationMessages(['workflow_view_name' => str_repeat('n', 31)]);
        $this->assertNotFalse($messages, 'Step 1 must report errors.');
        $this->assertTrue($messages->has('workflow_view_name'), 'Step 1 must refuse a 31 character name.');
    }

    /**
     * A record can be moved into a status while the designer is deleting it.
     * The value written in that moment must make the delete fail as a
     * conflict, never be erased together with the status.
     *
     * The other transaction is simulated by writing the value right after the
     * designer's own in-use check inside its transaction, the window in which
     * a concurrent workflow action could land.
     *
     * @return void
     */
    public function testDeletingAStatusNeverErasesAValueWrittenAfterTheCheck()
    {
        $workflow = $this->workflow('workflow_common_no_complete');
        $spare = $this->createStatus($workflow, 'spare');

        $payload = $this->payloadOf($this->designData($workflow));
        $payload['statuses'] = array_values(array_filter($payload['statuses'], function ($status) use ($spare) {
            return strval($status['id']) !== strval($spare->id);
        }));

        $written = null;
        \DB::listen(function (QueryExecuted $query) use (&$written, $workflow, $spare) {
            if (isset($written) || \DB::transactionLevel() < 2) {
                return;
            }
            if (strpos($query->sql, 'workflow_values') === false || stripos($query->sql, 'distinct') === false) {
                return;
            }
            $written = false;
            $value = new WorkflowValue();
            $value->workflow_id = $workflow->id;
            $value->morph_type = 'custom_value_access_all';
            $value->morph_id = 1;
            $value->workflow_status_to_id = $spare->id;
            $value->action_executed_flg = 0;
            $value->latest_flg = 0;
            $value->save();
            $written = true;
        });

        $response = $this->postDesign($workflow, $payload);

        $this->assertTrue($written === true, 'The concurrent value must have been written during the save.');
        $this->assertSame(409, $response->getStatusCode(), 'The delete must be answered as a conflict.');
        $this->assertTrue(WorkflowStatus::where('id', $spare->id)->exists(), 'The status must not be deleted.');
    }

    /**
     * An action records are waiting on - its step has some of the approvals
     * it asks for - is not deleted. Those approvals are counted by
     * workflow_action_id, so drawing the action again would start them from
     * none and ask the people who approved again.
     *
     * @return void
     */
    public function testDesignerKeepsAnActionRecordsAreWaitingOn()
    {
        [$workflow, $actions, $status] = $this->newCommonWorkflow();
        $this->approvalOf($actions['done'], true, $status['n1']);

        $data = $this->designData($workflow);
        $this->assertSame(
            ['go' => false, 'done' => true],
            array_column($data['actions'], 'in_use', 'name'),
            'The designer must be told which action it cannot delete.'
        );

        $response = $this->postDesign($workflow, $this->withActionRedrawn($this->payloadOf($data), $actions['done']));

        $this->assertSame(422, $response->getStatusCode(), 'Deleting the action must be refused: ' . $response->getContent());
        $this->assertContains(
            exmtrans('workflow.design.message.action_in_use', ['name' => 'done']),
            (array)array_get(json_decode((string)$response->getContent(), true), 'errors', [])
        );
        $this->assertFalse(WorkflowAction::withTrashed()->where('id', $actions['done']->id)->firstOrFail()->trashed(), 'The action must not be deleted.');
    }

    /**
     * An action only the history names can be deleted, and the history still
     * shows its name.
     *
     * @return void
     */
    public function testDesignerDeletesAnActionOnlyTheHistoryNames()
    {
        [$workflow, $actions, $status] = $this->newCommonWorkflow();
        $value = $this->approvalOf($actions['done'], false, $status['n2']);

        $response = $this->postDesign($workflow, $this->withActionRedrawn($this->payloadOf($this->designData($workflow)), $actions['done']));

        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $this->assertTrue(WorkflowAction::withTrashed()->where('id', $actions['done']->id)->firstOrFail()->trashed(), 'The action is deleted.');

        System::clearRequestSession();
        System::clearCache();
        $value = WorkflowValue::where('id', $value->id)->firstOrFail();
        $this->assertSame('done', strval(optional($value->workflow_action)->action_name), 'The history must still name the action.');
        $this->assertSame('done', strval(optional($value->workflow_action_cache)->action_name), 'The board history must still name the action.');
    }

    /**
     * An approval given between the designer's check and its save keeps the
     * action too: the save asks again inside its transaction.
     *
     * The other transaction is simulated by writing the approval when the
     * save locks the workflows row, after the check made before it.
     *
     * @return void
     */
    public function testDesignerAsksAgainForAnApprovalGivenDuringTheSave()
    {
        [$workflow, $actions, $status] = $this->newCommonWorkflow();
        $payload = $this->withActionRedrawn($this->payloadOf($this->designData($workflow)), $actions['done']);

        $written = null;
        \DB::listen(function (QueryExecuted $query) use (&$written, $actions, $status) {
            if (isset($written) || \DB::transactionLevel() < 2) {
                return;
            }
            if (stripos($query->sql, 'workflows') === false || stripos($query->sql, 'for update') === false && stripos($query->sql, 'updlock') === false) {
                return;
            }
            $written = false;
            $this->approvalOf($actions['done'], true, $status['n1']);
            $written = true;
        });

        $response = $this->postDesign($workflow, $payload);

        $this->assertTrue($written === true, 'The approval must have been written during the save.');
        $this->assertSame(409, $response->getStatusCode(), 'The delete must be answered as a conflict: ' . $response->getContent());
        $this->assertFalse(WorkflowAction::withTrashed()->where('id', $actions['done']->id)->firstOrFail()->trashed(), 'The action must not be deleted.');
    }

    /**
     * Step 2 refuses the same delete as the designer.
     *
     * @return void
     */
    public function testStepTwoKeepsAnActionRecordsAreWaitingOn()
    {
        [$workflow, $actions, $status] = $this->newCommonWorkflow();

        $validate = function () use ($workflow, $actions, $status) {
            $rows = [];
            foreach ($actions as $name => $action) {
                $rows[] = [
                    'id' => $action->id,
                    'action_name' => $action->action_name,
                    'status_from' => $action->status_from,
                    'work_condition_select' => $name === 'go' ? $status['n1'] : $status['n2'],
                    'work_targets' => json_encode(['work_target_type' => 'fix', 'system' => ['created_user']]),
                    'flow_next_type' => 'some',
                    'flow_next_count' => 1,
                    'comment_type' => 'nullable',
                    Form::REMOVE_FLAG_NAME => $name === 'done' ? 1 : 0,
                ];
            }
            $request = Request::create(admin_urls('workflow', $workflow->id), 'PUT', ['workflow_actions' => $rows]);
            $this->app->instance('request', $request);
            Facade::clearResolvedInstance('request');

            $form = new Form(new Workflow());
            $form->setModel(Workflow::where('id', $workflow->id)->firstOrFail());
            return $this->callProtectedMethod(new WorkflowController(), 'validateData', $form);
        };

        $this->assertNull($validate(), 'An action nobody is waiting on can be deleted.');

        $this->approvalOf($actions['done'], true, $status['n1']);
        $result = $validate();

        $message = exmtrans('workflow.design.message.action_in_use', ['name' => 'done']);
        $this->assertInstanceOf(RedirectResponse::class, $result, 'Deleting the action must be refused.');
        $this->assertSame($message, session()->get('errors')->first('workflow_actions'));
        $this->assertStringContainsString(esc_html($message), \Exceedone\Exment\Tests\SessionBags::text(array_get(session()->get('error')->get('message'), 0)));
    }

    /**
     * The design mock is not used by any screen, and the publish step copies
     * the package's public folder to a place served without login.
     *
     * @return void
     */
    public function testDesignMockIsNotShipped()
    {
        $this->assertFileDoesNotExist(exment_package_path('public/vendor/exment/designs/workflow_designer.html'));
    }

    /**
     * Actions and workflows are found again by name on template import. One
     * action label used on two approval steps, and one workflow name used
     * twice, must still come in as separate records - each action with its own
     * authorities and branches.
     *
     * @return void
     */
    public function testTemplateImportKeepsSameNamedActionsAndWorkflowsApart()
    {
        $response = $this->createDesign($this->newTablePayload(CustomTable::getEloquent('custom_value_edit')->id));
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $source = $this->workflow('designer create test');

        $item = $source->exportTemplateDesignerLayout(Workflow::findOrFail((int)$source->id)->getTemplateExportItems());
        $this->assertSame($source->suuid, array_get($item, 'suuid'), 'The export must carry the suuid.');
        foreach ($item['workflow_actions'] as &$action) {
            $action['action_name'] = 'Approve';
        }
        unset($action);
        $item['workflow_view_name'] = 'template copy';

        foreach ([short_uuid(), short_uuid()] as $suuid) {
            $item['suuid'] = $suuid;
            (new TemplateImporter())->import(['workflows' => [$item]]);

            $copy = Workflow::where('suuid', $suuid)->firstOrFail();
            $s1 = WorkflowStatus::where('workflow_id', $copy->id)->where('status_name', 's1')->firstOrFail();
            $actions = WorkflowAction::where('workflow_id', $copy->id)->get();
            $this->assertSame(2, $actions->count(), 'Both actions labelled "Approve" must be imported.');
            $this->assertEqualsCanonicalizing(
                ['start', strval($s1->id)],
                $actions->pluck('status_from')->map(fn ($from) => strval($from))->all(),
                'Each action must keep the status it leaves.'
            );
            foreach ($actions as $action) {
                $this->assertSame(1, $action->workflow_authorities()->count(), 'An action must keep its own authority.');
                $this->assertSame(1, $action->workflow_condition_headers()->count(), 'An action must keep its own branch.');
            }
        }
        $this->assertSame(2, Workflow::where('workflow_view_name', 'template copy')->count(), 'Two workflows sharing a name must not be merged.');

        // A template written before the suuid was exported still updates the
        // workflow of the same name instead of adding another one.
        unset($item['suuid']);
        $item['workflow_view_name'] = 'designer create test';
        (new TemplateImporter())->import(['workflows' => [$item]]);
        $this->assertSame(1, Workflow::where('workflow_view_name', 'designer create test')->count());
    }

    /**
     * Batch D1: status_from is looked up by the importer as a column value. It must be bound as the string
     * the column stores ('start' or a status id): an integer parameter made SQL Server convert the stored
     * 'start' to int ("Conversion failed"). The start keyword, a status resolved by name and a status that
     * does not exist here keep their meaning.
     *
     * @return void
     */
    public function testTemplateImportBindsStatusFromAsTheStoredString()
    {
        $response = $this->createDesign($this->newTablePayload(CustomTable::getEloquent('custom_value_edit')->id));
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $workflow = $this->workflow('designer create test');
        $s1 = WorkflowStatus::where('workflow_id', $workflow->id)->where('status_name', 's1')->firstOrFail();
        $options = ['parent' => $workflow];

        $json = ['action_name' => 'x', 'status_from_name' => 's1'];
        WorkflowAction::importReplaceJson($json, $options);
        $this->assertSame(strval($s1->id), $json['status_from'], 'a resolved status is the id as a string');
        $this->assertArrayNotHasKey('status_from_name', $json);

        $json = ['action_name' => 'x', 'status_from_name' => 'start'];
        WorkflowAction::importReplaceJson($json, $options);
        $this->assertSame('start', $json['status_from'], 'the start keyword is kept');

        $json = ['action_name' => 'x', 'status_from_name' => 'no such status here'];
        WorkflowAction::importReplaceJson($json, $options);
        $this->assertArrayNotHasKey('status_from', $json, 'an unknown status stays unresolved (null on lookup), as before');
        $this->assertArrayNotHasKey('status_from_name', $json);

        // the lookup of existing actions - start and a numeric status in one workflow - succeeds on every driver
        // and binds strings
        foreach (['start', $s1->id] as $from) {
            $json = ['action_name' => 'x', 'status_from_name' => $from == 'start' ? 'start' : 's1'];
            WorkflowAction::importReplaceJson($json, $options);
            \DB::flushQueryLog();
            \DB::enableQueryLog();
            try {
                $found = WorkflowAction::firstOrNew(['workflow_id' => $workflow->id, 'status_from' => $json['status_from'], 'action_name' => 'x']);
            } finally {
                $log = \DB::getQueryLog();
                \DB::disableQueryLog();
            }
            $this->assertFalse($found->exists, 'no action named x exists - and the lookup did not fail');
            $this->assertNotEmpty($log);
            $this->assertContains(strval($json['status_from']), array_map('strval', array_merge(...array_column($log, 'bindings'))));
            $bound = array_merge(...array_column($log, 'bindings'));
            if (is_numeric($json['status_from'])) {
                $this->assertNotContains(intval($json['status_from']), array_filter($bound, 'is_int'), 'status_from is not bound as an integer');
            }
        }

        // template import of the real workflow still finds each action again (no duplicates on re-import)
        $item = $workflow->exportTemplateDesignerLayout(Workflow::findOrFail((int)$workflow->id)->getTemplateExportItems());
        $before = WorkflowAction::where('workflow_id', $workflow->id)->count();
        (new TemplateImporter())->import(['workflows' => [$item]]);
        $this->assertSame($before, WorkflowAction::where('workflow_id', $workflow->id)->count());
    }
    /**
     * A workflow the import cannot reproduce exactly comes in with every table
     * assignment inactive: a branch condition on a column missing here (an AND
     * branch left without conditions matches every record and can skip an
     * approval step), or names the import would merge.
     *
     * @return void
     */
    public function testTemplateImportSwitchesOffAWorkflowItCannotReproduce()
    {
        $table = CustomTable::getEloquent('custom_value_edit');
        $column = CustomColumn::where('custom_table_id', $table->id)->firstOrFail();
        $base = [
            'workflow_view_name' => 'no workflow has this name',
            'workflow_tables' => [['table_name' => $table->table_name, 'active_flg' => 1]],
            'workflow_statuses' => [['status_name' => 's1'], ['status_name' => 's2']],
            'workflow_actions' => [
                ['action_name' => 'Approve', 'status_from_name' => 'start', 'workflow_condition_headers' => [
                    ['status_to' => 's1', 'workflow_conditions' => [
                        ['condition_type' => ConditionType::COLUMN, 'target_column_ref' => $table->table_name . '.' . $column->column_name],
                    ]],
                    ['status_to' => 's2'],
                ]],
                ['action_name' => 'Approve', 'status_from_name' => 's1', 'workflow_condition_headers' => [['status_to' => 's2']]],
            ],
        ];
        $active = function (array $json) {
            Workflow::importReplaceJson($json);
            return array_get($json, 'workflow_tables.0.active_flg');
        };

        $this->assertSame(1, $active($base), 'A template reproduced exactly keeps its assignment active.');

        $json = $base;
        $json['workflow_actions'][0]['workflow_condition_headers'][0]['workflow_conditions'][0]['target_column_ref'] = $table->table_name . '.no_such_column';
        $this->assertSame(0, $active($json), 'A dropped branch condition must switch the workflow off.');

        $json = $base;
        $json['workflow_statuses'][1]['status_name'] = 's1';
        $this->assertSame(0, $active($json), 'Two statuses sharing a name must switch the workflow off.');

        $json = $base;
        $json['workflow_actions'][1]['status_from_name'] = 'start';
        $this->assertSame(0, $active($json), 'Two actions with one name leaving one status must switch the workflow off.');

        $json = $base;
        $json['workflow_actions'][0]['workflow_condition_headers'][1]['status_to'] = 's1';
        $this->assertSame(0, $active($json), 'Two branches of one action leading to one status must switch the workflow off.');

        // Without a suuid the workflow of the same name is matched, as before.
        $json = $base;
        Workflow::importReplaceJson($json);
        $this->assertNull($json['suuid']);
        $existing = $this->workflow('workflow_for_individual_table');
        $json = $base;
        $json['workflow_view_name'] = $existing->workflow_view_name;
        Workflow::importReplaceJson($json);
        $this->assertSame($existing->suuid, $json['suuid']);
    }

    /**
     * "statuses" is posted by a script too. A list where a value belongs
     * (name, id, key...) ended in "Array to string conversion" - an HTTP 500 -
     * and an object with string keys or a status that is not an object was
     * read on as if it were the designer's list.
     *
     * @return void
     */
    public function testDesignerRefusesStatusesThatAreNotShapedAsTheDesignerSendsThem()
    {
        $before = Workflow::count();
        $table_id = CustomTable::getEloquent('custom_value_edit')->id;
        $not_array = trans('validation.array', ['attribute' => exmtrans('workflow.workflow_statuses')]);

        $valid = $this->newTablePayload($table_id)['statuses'];
        $cases = [
            [['not a list'], $not_array . ' (#1)'],
            ['not a list', $not_array],
            [5, $not_array],
            [['x' => $valid[0], 'y' => $valid[1]], $not_array],
            [[$valid[0], array_merge($valid[1], ['name' => ['a']])], $not_array . ' (#2)'],
            [[array_merge($valid[0], ['id' => ['x']]), $valid[1]], $not_array . ' (#1)'],
            [[array_merge($valid[0], ['key' => ['k']]), $valid[1]], $not_array . ' (#1)'],
            [[array_merge($valid[0], ['completed' => ['1']]), $valid[1]], $not_array . ' (#1)'],
            [[array_merge($valid[0], ['datalock' => ['1']]), $valid[1]], $not_array . ' (#1)'],
        ];
        foreach ($cases as [$statuses, $error]) {
            $payload = $this->newTablePayload($table_id);
            $payload['statuses'] = $statuses;

            $response = $this->createDesign($payload);
            $this->assertSame(422, $response->getStatusCode(), 'statuses = ' . var_export($statuses, true) . ' must be refused: ' . $response->getContent());
            $this->assertContains($error, (array)array_get(json_decode((string)$response->getContent(), true), 'errors', []), 'statuses = ' . var_export($statuses, true));
        }
        $this->assertSame($before, Workflow::count(), 'No workflow may be created.');

        // no statuses at all is still the "required" error it was
        $payload = $this->newTablePayload($table_id);
        unset($payload['statuses']);
        $response = $this->createDesign($payload);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertContains(
            trans('validation.required', ['attribute' => exmtrans('workflow.workflow_statuses')]),
            (array)array_get(json_decode((string)$response->getContent(), true), 'errors', [])
        );

        // on a saved workflow the malformed list is the only thing reported: it
        // is not read as "every stored status is being removed"
        [$workflow, , $status] = $this->newCommonWorkflow();
        $payload = $this->payloadOf($this->designData($workflow));
        $payload['statuses'][0]['name'] = ['a'];
        $response = $this->postDesign($workflow, $payload);
        $this->assertSame(422, $response->getStatusCode(), (string)$response->getContent());
        $this->assertSame([$not_array . ' (#1)'], array_get(json_decode((string)$response->getContent(), true), 'errors'));
        $this->assertSame('s1', $this->findStatus($status['n1'])->status_name, 'Nothing may be saved.');
    }

    /**
     * The top-level fields are read with strval() - updated_at and
     * workflow_type before the payload is validated - and a list in their
     * place ended in "Array to string conversion", an HTTP 500.
     *
     * @return void
     */
    public function testDesignerRefusesTopLevelFieldsHoldingAList()
    {
        $before = Workflow::count();
        $table_id = CustomTable::getEloquent('custom_value_edit')->id;
        $labels = [
            'workflow_type' => exmtrans('workflow.workflow_type'),
            'workflow_view_name' => exmtrans('workflow.workflow_view_name'),
            'start_status_name' => exmtrans('workflow.start_status_name'),
            'updated_at' => exmtrans('common.updated_at'),
        ];

        foreach (['workflow_type', 'workflow_view_name', 'start_status_name'] as $field) {
            $payload = $this->newTablePayload($table_id);
            $payload[$field] = ['a'];
            $response = $this->createDesign($payload);
            $this->assertSame(422, $response->getStatusCode(), "create: $field = list must be refused: " . $response->getContent());
            $this->assertSame(
                [trans('validation.string', ['attribute' => $labels[$field]])],
                array_get(json_decode((string)$response->getContent(), true), 'errors'),
                "create: $field"
            );
        }
        $this->assertSame($before, Workflow::count(), 'No workflow may be created.');

        [$workflow, , $status] = $this->newCommonWorkflow();
        foreach (['workflow_view_name', 'start_status_name', 'updated_at'] as $field) {
            $payload = $this->payloadOf($this->designData($workflow));
            $payload[$field] = ['a'];
            $payload['statuses'][0]['name'] = 'renamed';
            $response = $this->postDesign($workflow, $payload);
            $this->assertSame(422, $response->getStatusCode(), "save: $field = list must be refused: " . $response->getContent());
            $this->assertSame(
                [trans('validation.string', ['attribute' => $labels[$field]])],
                array_get(json_decode((string)$response->getContent(), true), 'errors'),
                "save: $field"
            );
        }
        $this->assertSame('s1', $this->findStatus($status['n1'])->status_name, 'Nothing may be saved.');
    }

    /**
     * The designer sends back the workflow conditions it was given, and they
     * were stored as they came: a list where a value belongs failed the
     * insert (HTTP 500), and anything else - an unknown condition_type, no
     * condition_key, a condition that is not an object - was saved as a
     * condition that matches nothing. Conditions the designer was given still
     * go back and forth unchanged.
     *
     * @return void
     */
    public function testDesignerRefusesWorkflowConditionsItDidNotHandOut()
    {
        // a table workflow with a column condition, as step 2 sets one
        $table = CustomTable::getEloquent('custom_value_edit');
        $column = CustomColumn::getEloquent('text', $table);
        $response = $this->createDesign($this->newTablePayload($table->id));
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $data = json_decode((string)$response->getContent(), true)['data'];
        $actions = ['go' => WorkflowAction::where('id', $data['action_map']['m1'])->firstOrFail()];
        $workflow = Workflow::where('id', $actions['go']->workflow_id)->firstOrFail();

        $valid = [
            'condition_target' => strval($column->id),
            'condition_type' => ConditionType::COLUMN,
            'condition_key' => strval(FilterOption::EQ),
            'condition_value' => 'abc',
        ];
        $conditionsOf = function (WorkflowAction $action) {
            $header_ids = \DB::table('workflow_condition_headers')->where('workflow_action_id', $action->id)->pluck('id');
            return \DB::table('conditions')->where('morph_type', 'workflow_condition_header')
                ->whereIn('morph_id', $header_ids)->get(['condition_type', 'condition_key', 'target_column_id', 'condition_value'])
                ->map(function ($row) {
                    return (array)$row;
                })->all();
        };

        $cases = [
            'condition_type is not a ConditionType' => [array_merge($valid, ['condition_type' => 'abc'])],
            'no condition_type nor condition_key' => [['condition_value' => 'x']],
            'condition_key is not a FilterOption' => [array_merge($valid, ['condition_key' => '999999'])],
            'condition_key is a list' => [array_merge($valid, ['condition_key' => ['x']])],
            'condition_target is a list' => [array_merge($valid, ['condition_target' => ['x']])],
            'condition_value nests a list' => [array_merge($valid, ['condition_value' => [['x']]])],
            'a condition is a string' => ['oops'],
            'workflow_conditions is a string' => 'oops',
        ];
        $go = function (array $payload) use ($actions) {
            foreach ($payload['actions'] as $index => $action) {
                if (strval($action['id']) === strval($actions['go']->id)) {
                    return $index;
                }
            }
            $this->fail('The action "go" is not in the payload.');
        };
        foreach ($cases as $label => $conditions) {
            $payload = $this->payloadOf($this->designData($workflow));
            $payload['actions'][$go($payload)]['destinations'][0]['workflow_conditions'] = $conditions;
            $response = $this->postDesign($workflow, $payload);
            $this->assertSame(422, $response->getStatusCode(), "$label must be refused: " . $response->getContent());
            $this->assertSame([], $conditionsOf($actions['go']), "$label: nothing may be stored");
        }

        // what the designer is given goes back and forth, a list value included
        foreach (['abc', ['a', 'b']] as $value) {
            $payload = $this->payloadOf($this->designData($workflow));
            $payload['actions'][$go($payload)]['destinations'][0]['workflow_conditions'] = [array_merge($valid, ['condition_value' => $value])];
            $response = $this->postDesign($workflow, $payload);
            $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
            $stored = $conditionsOf($actions['go']);
            $this->assertCount(1, $stored);

            $response = $this->postDesign($workflow, $this->payloadOf($this->designData($workflow)));
            $this->assertSame(200, $response->getStatusCode(), 'Saving the conditions the designer was given: ' . $response->getContent());
            $this->assertEquals($stored, $conditionsOf($actions['go']), 'The condition is kept as it was.');
        }
    }

    /**
     * Deleting the only action out of a status leaves the records standing
     * there with no way on. The designer refuses it while records are there,
     * and still allows it when nobody is, or when another action leaves the
     * status - redrawing the action between the same statuses among them.
     *
     * @return void
     */
    public function testDesignerKeepsTheOnlyActionOutOfAStatusRecordsAreAt()
    {
        [$workflow, $actions, $status] = $this->newCommonWorkflow();
        $this->recordAt($actions['go'], $status['n1']);
        $data = $this->designData($workflow);

        $response = $this->postDesign($workflow, $this->withActionDeleted($this->payloadOf($data), $actions['done'], $status['n2']));

        $this->assertSame(422, $response->getStatusCode(), 'Deleting the action must be refused: ' . $response->getContent());
        $this->assertContains(
            exmtrans('workflow.design.message.action_strands_records', ['name' => 'done', 'status' => 's1']),
            (array)array_get(json_decode((string)$response->getContent(), true), 'errors', [])
        );
        $this->assertFalse(WorkflowAction::withTrashed()->where('id', $actions['done']->id)->firstOrFail()->trashed(), 'The action must not be deleted.');

        // another action still leaves the status: the records can move on
        $response = $this->postDesign($workflow, $this->withActionRedrawn($this->payloadOf($data), $actions['done']));
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $this->assertTrue(WorkflowAction::withTrashed()->where('id', $actions['done']->id)->firstOrFail()->trashed(), 'The redrawn action replaces it.');
    }

    /**
     * Nobody at the status: the action is deleted as it always was.
     *
     * @return void
     */
    public function testDesignerDeletesTheOnlyActionOutOfAStatusNobodyIsAt()
    {
        [$workflow, $actions, $status] = $this->newCommonWorkflow();
        $this->recordAt($actions['go'], $status['n2']);

        $response = $this->postDesign($workflow, $this->withActionDeleted($this->payloadOf($this->designData($workflow)), $actions['done'], $status['n2']));

        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $this->assertTrue(WorkflowAction::withTrashed()->where('id', $actions['done']->id)->firstOrFail()->trashed());
    }

    /**
     * A record that reaches the status between the designer's check and its
     * save keeps the action too: the save asks again inside its transaction.
     *
     * @return void
     */
    public function testDesignerAsksAgainForARecordReachingTheStatusDuringTheSave()
    {
        [$workflow, $actions, $status] = $this->newCommonWorkflow();
        $payload = $this->withActionDeleted($this->payloadOf($this->designData($workflow)), $actions['done'], $status['n2']);

        $written = null;
        \DB::listen(function (QueryExecuted $query) use (&$written, $actions, $status) {
            if (isset($written) || \DB::transactionLevel() < 2) {
                return;
            }
            if (stripos($query->sql, 'workflows') === false || stripos($query->sql, 'for update') === false && stripos($query->sql, 'updlock') === false) {
                return;
            }
            $written = false;
            $this->recordAt($actions['go'], $status['n1']);
            $written = true;
        });

        $response = $this->postDesign($workflow, $payload);

        $this->assertTrue($written === true, 'The record must have moved during the save.');
        $this->assertSame(409, $response->getStatusCode(), 'The delete must be answered as a conflict: ' . $response->getContent());
        $this->assertContains(
            exmtrans('workflow.design.message.action_strands_records', ['name' => 'done', 'status' => 's1']),
            (array)array_get(json_decode((string)$response->getContent(), true), 'errors', [])
        );
        $this->assertFalse(WorkflowAction::withTrashed()->where('id', $actions['done']->id)->firstOrFail()->trashed(), 'The action must not be deleted.');
    }

    /**
     * Step 2 refuses the same delete as the designer.
     *
     * @return void
     */
    public function testStepTwoKeepsTheOnlyActionOutOfAStatusRecordsAreAt()
    {
        [$workflow, $actions, $status] = $this->newCommonWorkflow();
        $deleteDone = function (array $row, string $name) {
            $row[Form::REMOVE_FLAG_NAME] = $name === 'done' ? 1 : 0;
            return $row;
        };

        $this->assertNull($this->validateStepTwo($workflow, $actions, $status, $deleteDone), 'With nobody at the status the action can be deleted.');

        $this->recordAt($actions['go'], $status['n1']);
        $result = $this->validateStepTwo($workflow, $actions, $status, $deleteDone);

        $message = exmtrans('workflow.design.message.action_strands_records', ['name' => 'done', 'status' => 's1']);
        $this->assertInstanceOf(RedirectResponse::class, $result, 'Deleting the action must be refused.');
        $this->assertSame($message, session()->get('errors')->first('workflow_actions'));
        $this->assertStringContainsString(esc_html($message), \Exceedone\Exment\Tests\SessionBags::text(array_get(session()->get('error')->get('message'), 0)));
    }

    /**
     * Setting the only action out of a status to leave another status strands
     * the records there just as deleting it does - in the designer, which edits
     * an action's "from" in place, and on step 2. Without records there, or
     * with the other actions unchanged, the save goes through as before.
     *
     * @return void
     */
    public function testTheOnlyActionOutOfAStatusRecordsAreAtCannotBeMovedOffIt()
    {
        [$workflow, $actions, $status] = $this->newCommonWorkflow();
        $record = $this->recordAt($actions['go'], $status['n1']);
        $message = exmtrans('workflow.design.message.action_strands_records', ['name' => 'done', 'status' => 's1']);

        // the designer
        $payload = $this->withActionMovedToStart($this->payloadOf($this->designData($workflow)), $actions['done']);
        $response = $this->postDesign($workflow, $payload);
        $this->assertSame(422, $response->getStatusCode(), 'Moving the action must be refused: ' . $response->getContent());
        $this->assertContains($message, (array)array_get(json_decode((string)$response->getContent(), true), 'errors', []));
        $this->assertSame(strval($status['n1']), strval(WorkflowAction::where('id', $actions['done']->id)->firstOrFail()->status_from), 'The action must keep its status.');

        // step 2
        $moveDone = function (array $row, string $name) {
            if ($name === 'done') {
                $row['status_from'] = 'start';
            }
            return $row;
        };
        $this->assertInstanceOf(RedirectResponse::class, $this->validateStepTwo($workflow, $actions, $status, $moveDone), 'Step 2 must refuse it too.');
        $this->assertSame($message, session()->get('errors')->first('workflow_actions'));

        // a save that moves nothing is not affected by the records at n1
        $response = $this->postDesign($workflow, $this->payloadOf($this->designData($workflow)));
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());

        // nobody at n1 any more: the move is saved as it always was
        $record->delete();
        $response = $this->postDesign($workflow, $this->withActionMovedToStart($this->payloadOf($this->designData($workflow)), $actions['done']));
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $this->assertSame('start', strval(WorkflowAction::where('id', $actions['done']->id)->firstOrFail()->status_from));
    }

    /**
     * A record reaching the status while an action is being moved off it: the
     * save asks again inside its transaction, against the status the action
     * left, and rolls the move back.
     *
     * @return void
     */
    public function testDesignerAsksAgainForARecordReachingTheStatusAnActionIsMovedOff()
    {
        [$workflow, $actions, $status] = $this->newCommonWorkflow();
        $payload = $this->withActionMovedToStart($this->payloadOf($this->designData($workflow)), $actions['done']);

        $written = null;
        \DB::listen(function (QueryExecuted $query) use (&$written, $actions, $status) {
            if (isset($written) || \DB::transactionLevel() < 2) {
                return;
            }
            if (stripos($query->sql, 'workflows') === false || stripos($query->sql, 'for update') === false && stripos($query->sql, 'updlock') === false) {
                return;
            }
            $written = false;
            $this->recordAt($actions['go'], $status['n1']);
            $written = true;
        });

        $response = $this->postDesign($workflow, $payload);

        $this->assertTrue($written === true, 'The record must have moved during the save.');
        $this->assertSame(409, $response->getStatusCode(), 'The move must be answered as a conflict: ' . $response->getContent());
        $this->assertSame(strval($status['n1']), strval(WorkflowAction::where('id', $actions['done']->id)->firstOrFail()->status_from), 'The move must be rolled back.');
    }

    // ------------------------------------------------------------------
    //  helpers
    // ------------------------------------------------------------------

    /**
     * A record moved to $status_to by $action and standing there: its latest
     * workflow_value, as WorkflowAction::executeAction() leaves it. The record
     * is the user row of the login user, so no custom table is needed.
     *
     * @param mixed $status_to
     */
    protected function recordAt(WorkflowAction $action, $status_to): WorkflowValue
    {
        $value = new WorkflowValue();
        $value->workflow_id = $action->workflow_id;
        $value->morph_type = SystemTableName::USER;
        $value->morph_id = \Exment::getUserId();
        $value->workflow_action_id = $action->id;
        // the start status is not a row: an action from it leaves no "from"
        $value->workflow_status_from_id = is_numeric($action->status_from) ? $action->status_from : null;
        $value->workflow_status_to_id = $status_to;
        $value->action_executed_flg = 0;
        $value->latest_flg = 1;
        $value->save();

        return $value;
    }

    /**
     * The payload with $action removed, and its place taken by a new action
     * from the start status to $status_to - so the design stays valid while
     * the status $action left has no action out of it any more.
     *
     * @param array<string, mixed> $payload
     * @param mixed $status_to
     * @return array<string, mixed>
     */
    protected function withActionDeleted(array $payload, WorkflowAction $action, $status_to): array
    {
        $payload['actions'] = array_values(array_filter($payload['actions'], function ($item) use ($action) {
            return strval($item['id']) !== strval($action->id);
        }));

        $skip = $payload['actions'][0];
        $skip['id'] = null;
        $skip['key'] = 'skip';
        $skip['name'] = 'skip';
        $skip['status_from'] = 'start';
        $skip['destinations'] = [['id' => null, 'status_to' => 's' . $status_to, 'enabled' => 1]];
        $payload['actions'][] = $skip;

        return $payload;
    }

    /**
     * The payload with $action, same id, set to leave the start status - as
     * the designer's action dialog changes an action's "from" in place.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function withActionMovedToStart(array $payload, WorkflowAction $action): array
    {
        foreach ($payload['actions'] as &$item) {
            if (strval($item['id']) === strval($action->id)) {
                $item['status_from'] = 'start';
            }
        }
        unset($item);

        return $payload;
    }

    /**
     * Run step 2's validation on the rows of a workflow made by
     * newCommonWorkflow(), each row first passed through $change.
     *
     * @param array<string, WorkflowAction> $actions
     * @param array<mixed> $status
     * @param callable(array<string, mixed>, string): array<string, mixed> $change row, action name => row
     * @return mixed what validateData() returns: null when it passes
     */
    protected function validateStepTwo(Workflow $workflow, array $actions, array $status, callable $change)
    {
        $rows = [];
        foreach ($actions as $name => $action) {
            $rows[] = $change([
                'id' => $action->id,
                'action_name' => $action->action_name,
                'status_from' => $action->status_from,
                'work_condition_select' => $name === 'go' ? $status['n1'] : $status['n2'],
                'work_targets' => json_encode(['work_target_type' => 'fix', 'system' => ['created_user']]),
                'flow_next_type' => 'some',
                'flow_next_count' => 1,
                'comment_type' => 'nullable',
                Form::REMOVE_FLAG_NAME => 0,
            ], $name);
        }
        $request = Request::create(admin_urls('workflow', $workflow->id), 'PUT', ['workflow_actions' => $rows]);
        $this->app->instance('request', $request);
        Facade::clearResolvedInstance('request');

        $form = new Form(new Workflow());
        $form->setModel(Workflow::where('id', $workflow->id)->firstOrFail());
        return $this->callProtectedMethod(new WorkflowController(), 'validateData', $form);
    }

    protected function workflow(string $name): Workflow
    {
        /** @var Workflow $workflow */
        $workflow = Workflow::where('workflow_view_name', $name)->firstOrFail();
        return $workflow;
    }

    /**
     * @param mixed $id
     */
    protected function findStatus($id): WorkflowStatus
    {
        return WorkflowStatus::where('id', $id)->firstOrFail();
    }

    protected function createStatus(Workflow $workflow, string $name): WorkflowStatus
    {
        $status = new WorkflowStatus();
        $status->workflow_id = $workflow->id;
        $status->status_type = 0;
        $status->status_name = $name;
        $status->datalock_flg = 0;
        $status->completed_flg = 0;
        $status->order = 0;
        $status->save();

        return $status;
    }

    /**
     * What the designer receives for a workflow.
     *
     * @return array<string, mixed>
     */
    protected function designData(Workflow $workflow): array
    {
        System::clearRequestSession();
        System::clearCache();
        return $this->callProtectedMethod(new WorkflowController(), 'getWorkflowDesignData', Workflow::find($workflow->id));
    }

    /**
     * What the designer posts back for the diagram it was given, unchanged.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function payloadOf(array $data): array
    {
        $key = function ($status_id) {
            return strval($status_id) === 'start' ? 'start' : 's' . $status_id;
        };

        $payload = [
            'updated_at' => $data['updated_at'],
            'workflow_view_name' => $data['workflow_view_name'],
            'start_status_name' => $data['start_status_name'],
            'statuses' => [],
            'actions' => [],
            'layout' => ['enabled' => true, 'pos' => []],
        ];
        foreach ($data['statuses'] as $status) {
            $payload['statuses'][] = [
                'id' => $status['id'],
                'key' => $key($status['id']),
                'name' => $status['name'],
                'datalock' => $status['datalock'] ? 1 : 0,
                'completed' => $status['completed'] ? 1 : 0,
            ];
        }
        foreach ($data['actions'] as $action) {
            $destinations = [];
            foreach ($action['destinations'] as $destination) {
                $destinations[] = [
                    'id' => $destination['id'],
                    'status_to' => $key($destination['status_to']),
                    'enabled' => $destination['enabled'] ? 1 : 0,
                    'condition_join' => $destination['condition_join'],
                    'condition_reverse' => $destination['condition_reverse'],
                    'workflow_conditions' => $destination['workflow_conditions'],
                ];
            }
            $payload['actions'][] = [
                'id' => $action['id'],
                'key' => 'a' . $action['id'],
                'name' => $action['name'],
                'status_from' => $key($action['status_from']),
                'ignore_work' => $action['ignore_work'] ? 1 : 0,
                'work_target_type' => $action['work_target_type'],
                'targets' => $action['targets'],
                'flow_next_type' => $action['flow_next_type'],
                'flow_next_count' => $action['flow_next_count'],
                'comment_type' => $action['comment_type'],
                'destinations' => $destinations,
            ];
        }

        return $payload;
    }

    /**
     * POST a design the way the designer does.
     *
     * @param array<string, mixed> $payload
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected function postDesign(Workflow $workflow, array $payload)
    {
        System::clearRequestSession();
        System::clearCache();
        $request = Request::create(admin_urls('workflow', $workflow->id, 'design'), 'POST', ['design' => json_encode($payload)]);
        try {
            return (new WorkflowController())->designPost($request, $workflow->id);
        } catch (HttpResponseException $ex) {
            return $ex->getResponse();
        }
    }

    /**
     * POST a new workflow the way the designer's create screen does.
     *
     * @param array<string, mixed> $payload
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected function createDesign(array $payload)
    {
        System::clearRequestSession();
        System::clearCache();
        $request = Request::create(admin_url('workflow/design/create'), 'POST', ['design' => json_encode($payload)]);
        try {
            return (new WorkflowController())->designCreatePost($request);
        } catch (HttpResponseException $ex) {
            return $ex->getResponse();
        }
    }

    /**
     * A valid new table workflow: start -> s1 -> s2 (completed).
     *
     * @param mixed $custom_table_id
     * @return array<string, mixed>
     */
    protected function newTablePayload($custom_table_id): array
    {
        $action = function ($key, $name, $from, $to) {
            return [
                'id' => null, 'key' => $key, 'name' => $name, 'status_from' => $from, 'ignore_work' => 0,
                'work_target_type' => 'fix', 'targets' => ['system' => ['created_user']],
                'flow_next_type' => 'some', 'flow_next_count' => 1, 'comment_type' => 'nullable',
                'destinations' => [['id' => null, 'status_to' => $to, 'enabled' => 1]],
            ];
        };

        return [
            'workflow_type' => strval(WorkflowType::TABLE),
            'custom_table_id' => $custom_table_id,
            'workflow_view_name' => 'designer create test',
            'start_status_name' => 'start',
            'statuses' => [
                ['id' => null, 'key' => 'n1', 'name' => 's1', 'datalock' => 0, 'completed' => 0],
                ['id' => null, 'key' => 'n2', 'name' => 's2', 'datalock' => 0, 'completed' => 1],
            ],
            'actions' => [
                $action('m1', 'go', 'start', 'n1'),
                $action('m2', 'done', 'n1', 'n2'),
            ],
            'layout' => ['enabled' => true, 'pos' => []],
        ];
    }

    /**
     * A new common workflow made by the designer: start -(go)-> n1 -(done)->
     * n2 (completed). Needs no custom table.
     *
     * @return array{0: Workflow, 1: array<string, WorkflowAction>, 2: array<mixed>}
     */
    protected function newCommonWorkflow(): array
    {
        $payload = $this->newTablePayload(null);
        $payload['workflow_type'] = strval(WorkflowType::COMMON);
        unset($payload['custom_table_id']);

        $response = $this->createDesign($payload);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $data = json_decode((string)$response->getContent(), true)['data'];

        $actions = [
            'go' => WorkflowAction::where('id', $data['action_map']['m1'])->firstOrFail(),
            'done' => WorkflowAction::where('id', $data['action_map']['m2'])->firstOrFail(),
        ];
        $workflow = Workflow::where('id', $actions['go']->workflow_id)->firstOrFail();

        return [$workflow, $actions, $data['status_map']];
    }

    /**
     * An approval given with the action, as WorkflowAction::executeAction()
     * leaves it. Pending: one of several the step asks for, so the record
     * still waits at the status the action leaves. The record is the user row
     * of the login user, so no custom table is needed.
     *
     * @param mixed $status_to
     */
    protected function approvalOf(WorkflowAction $action, bool $pending, $status_to): WorkflowValue
    {
        $value = new WorkflowValue();
        $value->workflow_id = $action->workflow_id;
        $value->morph_type = SystemTableName::USER;
        $value->morph_id = \Exment::getUserId();
        $value->workflow_action_id = $action->id;
        $value->workflow_status_from_id = $action->status_from;
        $value->workflow_status_to_id = $status_to;
        $value->action_executed_flg = $pending ? 1 : 0;
        $value->latest_flg = 1;
        $value->save();

        return $value;
    }

    /**
     * The payload with $action removed and drawn again between the same
     * statuses, as a new action - how an edge is changed in the designer.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function withActionRedrawn(array $payload, WorkflowAction $action): array
    {
        foreach ($payload['actions'] as &$item) {
            if (strval($item['id']) !== strval($action->id)) {
                continue;
            }
            $item['id'] = null;
            $item['key'] = 'redrawn';
            foreach ($item['destinations'] as &$destination) {
                $destination['id'] = null;
            }
            unset($destination);
        }
        unset($item);

        return $payload;
    }

    /**
     * Delete and redraw every action except the send-back one (action3 of
     * the fixture), the way an administrator redraws edges in the designer.
     * The redrawn actions get new ids, so the send-back action - which goes
     * from status1 back to start and is marked ignore_work - ends up with
     * the lowest id.
     *
     * @return WorkflowAction the send-back action
     */
    protected function redrawActionsBeforeTheSendBack(Workflow $workflow): WorkflowAction
    {
        $payload = $this->payloadOf($this->designData($workflow));
        $send_back_id = null;
        foreach ($payload['actions'] as &$action) {
            $back = false;
            foreach ($action['destinations'] as $destination) {
                $back = $back || $destination['status_to'] === 'start';
            }
            if ($back) {
                $send_back_id = $action['id'];
                continue;
            }
            $action['id'] = null;
            $action['key'] = 'm' . $action['key'];
            foreach ($action['destinations'] as &$destination) {
                $destination['id'] = null;
            }
            unset($destination);
        }
        unset($action);
        $this->assertNotNull($send_back_id, 'The fixture must have a send-back action.');

        $response = $this->postDesign($workflow, $payload);
        $this->assertSame(200, $response->getStatusCode(), 'Redrawing the actions must save: ' . $response->getContent());

        $send_back = WorkflowAction::where('id', $send_back_id)->firstOrFail();
        $lowest = WorkflowAction::where('workflow_id', $workflow->id)->orderBy('id')->firstOrFail();
        $this->assertSame(strval($send_back->id), strval($lowest->id), 'The send-back action must now have the lowest id.');
        $this->assertTrue(boolval($send_back->ignore_work), 'The send-back action must be marked ignore_work.');

        System::clearRequestSession();
        System::clearCache();

        return $send_back;
    }

    /**
     * Render step 2 and cut it into its action rows, keyed by action id.
     *
     * @return array<int|string, string>
     */
    protected function stepTwoRows(Workflow $workflow): array
    {
        $this->bootAdmin(admin_urls('workflow', $workflow->id, 'edit') . '?action=2');
        $form = $this->callProtectedMethod(new WorkflowController(), 'actionForm', $workflow->id);
        $html = (string)$form->edit($workflow->id)->render();

        $rows = [];
        preg_match_all('#<tr\b(.*?)</tr>#s', $html, $matches);
        foreach ($matches[0] as $row) {
            if (preg_match('#name="workflow_actions\[(\d+)\]\[status_from\]"#', $row, $key)) {
                $rows[$key[1]] = $row;
            }
        }

        return $rows;
    }

    /**
     * What the admin middleware does before a form is built or rendered.
     *
     * @param string|null $url
     * @return void
     */
    protected function bootAdmin(?string $url = null): void
    {
        if (isset($url)) {
            $request = Request::create($url, 'GET');
            $this->app->instance('request', $request);
            Facade::clearResolvedInstance('request');
            app('url')->setRequest($request);
        }

        Initialize::initializeConfig();
        Initialize::registeredLaravelAdmin();
        app(Admin::class)->bootstrap();
        view()->share('errors', new ViewErrorBag());
        System::clearRequestSession();
    }
}
