<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\McpController;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifyActionTarget;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\AutomationFlow;
use Exceedone\Exment\Model\AutomationRun;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowAction;
use Exceedone\Exment\Model\WorkflowTable;
use Exceedone\Exment\Model\WorkflowValue;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Automation\Automations;
use Exceedone\Exment\Services\Automation\Triggers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\McpTools;
use Exceedone\Exment\Services\Mcp\NotifyBuilder;
use Exceedone\Exment\Services\Mcp\TableBuilder;
use Exceedone\Exment\Services\SavedEffects;
use Exceedone\Exment\Services\SchemaUpdates;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The tools of MCP that make a workflow and a notification of a table made by people (ISS03054):
 * the plan first, then made with its confirmation; undone in Feature management. Made outside a
 * transaction: the test takes away what it made.
 */
class McpBuildWorkflowNotifyTest extends FeatureTestBase
{
    use OpensTablesToAi;
    protected const TABLE = 'mcp_wf_request';
    protected const WORKFLOW = 'MCP request flow';
    protected const NOTIFY = 'MCP request saved';

    /** @var mixed the features of the site before the test (put back: no transaction) */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->initAllTest();
        Features::reset();
        config(['exment.features_locked' => '', 'exment.mcp_calls_per_minute' => 120]);
        $this->features = System::features();
        $this->setFeatures(true);
        foreach ([TestDefine::TESTDATA_USER_LOGINID_ADMIN, TestDefine::TESTDATA_USER_LOGINID_USER1] as $id) {
            RateLimiter::clear(McpController::limiterKey((int) $id));
        }
        $this->dropAll();
    }

    protected function tearDown(): void
    {
        \Exceedone\Exment\Model\UserApiKey::query()->where('name', 'mcp workflow notify test')->delete();
        $this->dropAll();
        System::features($this->features);
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function dropAll(): void
    {
        foreach (Workflow::withTrashed()->whereIn('workflow_view_name', [static::WORKFLOW, static::WORKFLOW . ' 2'])->get() as $workflow) {
            WorkflowValue::query()->where('workflow_id', $workflow->id)->delete();
            $workflow->forceDelete();
        }
        foreach (Notify::query()->where('notify_view_name', static::NOTIFY)->get() as $notify) {
            $notify->delete();
        }
        getModelName(SystemTableName::MAIL_TEMPLATE)::query()->where('value->mail_key_name', 'like', NotifyBuilder::MAIL_KEY_PREFIX . '%')->forceDelete();
        foreach (CustomTable::query()->where('table_name', static::TABLE)->get() as $table) {
            $table->delete();
        }
        System::clearCache();
    }

    protected function setFeatures(bool $build): void
    {
        System::features([
            Features::MCP => ['enabled' => true, 'role_groups' => null],
            Features::API_KEYS => ['enabled' => true, 'role_groups' => null],
            Features::MCP_BUILD => ['enabled' => $build, 'role_groups' => null],
        ]);
        System::clearRequestSession();
        Features::reset();
    }

    /** @param array<int, string> $scopes */
    protected function key(string $loginId, array $scopes): string
    {
        $base = (int) LoginUser::findOrFail($loginId)->base_user_id;
        return UserApiKeys::create($base, 'mcp workflow notify test', $scopes)[1];
    }

    protected function adminKey(): string
    {
        return $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function tool(string $bearer, string $name, array $arguments = []): array
    {
        \Auth::forgetGuards();
        $response = $this->call('POST', exment_api_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer $bearer",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]), (string) json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]));
        $response->assertOk();
        $this->assertIsArray($response->json('result'), (string) $response->getContent());
        return $response->json('result');
    }

    /**
     * @param array<string, mixed> $result
     * @return mixed
     */
    protected function data(array $result)
    {
        $this->assertFalse($result['isError'], (string) ($result['content'][0]['text'] ?? ''));
        return $result['structuredContent']['untrusted_data'];
    }

    /** @param array<string, mixed> $result */
    protected function error(array $result): string
    {
        $this->assertTrue($result['isError']);
        return (string) $result['content'][0]['text'];
    }

    /**
     * @param array<string, mixed> $request
     * @return mixed
     */
    protected function planned(string $key, string $plan, string $do, array $request)
    {
        $planned = $this->data($this->tool($key, $plan, $request));
        $done = $this->data($this->tool($key, $do, $request + ['confirmation' => $planned['confirmation']]));
        System::clearCache();
        return $done;
    }

    protected function makeTable(string $key): CustomTable
    {
        $this->planned($key, 'plan_table', 'create_table', ['table' => static::TABLE, 'label' => 'Requests', 'columns' => [
            ['name' => 'title', 'type' => 'text', 'required' => true],
            ['name' => 'approver', 'type' => 'user'],
            ['name' => 'state', 'type' => 'select', 'choices' => ['open', 'closed']],
        ]]);
        return CustomTable::getEloquent(static::TABLE);
    }

    protected function userCode(string $loginId): string
    {
        return strval(LoginUser::findOrFail($loginId)->base_user->getValue('user_code'));
    }

    /** @return array<string, mixed> */
    protected function workflowRequest(): array
    {
        return [
            'table' => static::TABLE,
            'name' => static::WORKFLOW,
            'approve_label' => 'Approve',
            'return_label' => 'Return',
            'steps' => [
                ['name' => 'Submitted', 'created_user' => true],
                ['name' => 'Checked', 'users' => [$this->userCode(TestDefine::TESTDATA_USER_LOGINID_USER2)], 'columns' => ['approver']],
                ['name' => 'Done'],
            ],
        ];
    }

    protected function action(\Exceedone\Exment\Model\CustomValue $value, string $name): WorkflowAction
    {
        $action = $value->getWorkflowActions(false, true)->first(fn ($a) => $a->action_name === $name);
        $this->assertNotNull($action, $name);
        return $action;
    }

    public function testAWorkflowFromThePlan(): void
    {
        $key = $this->adminKey();
        $table = $this->makeTable($key);
        $request = $this->workflowRequest();

        $planned = $this->data($this->tool($key, 'plan_workflow', $request));
        $this->assertSame(['Submitted', 'Checked', 'Done'], array_column($planned['plan']['steps'], 'name'));
        $this->assertSame([], $planned['plan']['steps'][2]['actors'], 'nobody acts on the last status');
        $this->assertFalse(Workflow::query()->where('workflow_view_name', static::WORKFLOW)->exists(), 'the plan makes nothing');
        $this->error($this->tool($key, 'add_workflow', $request + ['confirmation' => 'made-up']));
        $this->error($this->tool($key, 'add_workflow', ['approve_label' => 'Go'] + $request + ['confirmation' => $planned['confirmation']]));
        $this->assertFalse(Workflow::query()->where('workflow_view_name', static::WORKFLOW)->exists());

        $made = $this->data($this->tool($key, 'add_workflow', $request + ['confirmation' => $planned['confirmation']]));
        $this->assertSame(static::WORKFLOW, $made['made']['workflow']);
        System::clearCache();
        $workflow = Workflow::query()->where('workflow_view_name', static::WORKFLOW)->first();
        $this->assertNotNull($workflow);
        $this->assertSame('Submitted', $workflow->start_status_name);
        $this->assertSame(['Checked', 'Done'], $workflow->workflow_statuses()->orderBy('order')->pluck('status_name')->all());
        $this->assertTrue(boolval($workflow->workflow_statuses()->where('status_name', 'Done')->value('completed_flg')));
        $this->assertTrue(WorkflowTable::query()->where('workflow_id', $workflow->id)->where('custom_table_id', $table->id)->where('active_flg', true)->exists());
        // approve from the start and from Checked, return from Checked
        $this->assertSame(3, $workflow->workflow_actions()->count());
        $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'mcp/add_workflow')->exists(), 'kept in the operation log');

        // it works: the user who made the row moves it on; then user2 (named) may act, user1 not
        $admin = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->be($admin);
        $row = $table->getValueModel();
        $row->setValue(['title' => 'A laptop']);
        $row->save();
        $row = $table->getValueModel($row->id);
        $this->assertSame('Submitted', $row->workflow_status_name);
        $this->action($row, 'Approve')->executeAction($row, []);
        System::clearRequestSession();
        $row = $table->getValueModel($row->id);
        $this->assertSame('Checked', $row->workflow_status_name);
        $approve = $this->action($row, 'Approve');
        $this->assertTrue($approve->hasAuthority($row, LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2)->base_user));
        $this->assertFalse($approve->hasAuthority($row, LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user));
        $this->action($row, 'Return');

        // a table with an active workflow: refused
        $again = $this->workflowRequest();
        $again['name'] = static::WORKFLOW . ' 2';
        $this->assertStringContainsString('active workflow', $this->error($this->tool($key, 'plan_workflow', $again)));
    }

    public function testWorkflowRequestsThatAreRefused(): void
    {
        $key = $this->adminKey();
        $this->makeTable($key);
        $request = $this->workflowRequest();
        $bad = function (array $step1) use ($request) {
            $request['steps'][1] = ['name' => 'Checked'] + $step1;
            return $request;
        };
        $this->assertStringContainsString('no user', $this->error($this->tool($key, 'plan_workflow', $bad(['users' => ['nobody-such']]))));
        $this->assertStringContainsString('no organization', $this->error($this->tool($key, 'plan_workflow', $bad(['organizations' => ['nowhere-such']]))));
        $this->assertStringContainsString('of type user or organization', $this->error($this->tool($key, 'plan_workflow', $bad(['columns' => ['title']]))));
        $this->assertStringContainsString('role groups', $this->error($this->tool($key, 'plan_workflow', $bad(['role_groups' => ['admins']]))));
        $this->assertStringContainsString('who acts', $this->error($this->tool($key, 'plan_workflow', $bad([]))));
        $this->assertStringContainsString('twice', $this->error($this->tool($key, 'plan_workflow', ['steps' => [['name' => 'A', 'created_user' => true], ['name' => 'A']]] + $request)));
        $this->assertStringContainsString('2 to 10', $this->error($this->tool($key, 'plan_workflow', ['steps' => [['name' => 'A', 'created_user' => true]]] + $request)));
        $this->assertStringContainsString('tables of the system', $this->error($this->tool($key, 'plan_workflow', ['table' => 'user'] + $request)));

        // a system administrator with table_write, and the feature on
        $user = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]);
        $this->assertStringContainsString('system administrator', $this->error($this->tool($user, 'plan_workflow', $request)));
        $noScope = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ]);
        $this->assertStringContainsString(ApiScope::TABLE_WRITE, $this->error($this->tool($noScope, 'plan_notify', ['table' => static::TABLE])));
        $this->setFeatures(false);
        $names = array_column(McpTools::definitions(), 'name');
        foreach (['plan_workflow', 'add_workflow', 'plan_notify', 'add_notify'] as $name) {
            $this->assertNotContains($name, $names);
        }
    }

    /** @return array<string, mixed> */
    protected function notifyRequest(): array
    {
        return [
            'table' => static::TABLE,
            'name' => static::NOTIFY,
            'trigger' => 'create_or_update',
            'condition' => ['column' => 'state', 'value' => 'open'],
            'targets' => ['users' => [$this->userCode(TestDefine::TESTDATA_USER_LOGINID_USER2)], 'columns' => ['approver'], 'created_user' => true],
            'channels' => ['navbar', 'mail'],
            'subject' => 'Saved: ${value:title}',
            'body' => 'A request was saved: ${value_url}',
        ];
    }

    /** A column "Not given to AI" is as one that is not there: neither the condition nor who acts tells of it. */
    public function testAColumnNotGivenToAiIsNotUsed(): void
    {
        $key = $this->adminKey();
        $table = $this->makeTable($key);
        foreach (['state', 'approver'] as $name) {
            $column = CustomColumn::query()->where('custom_table_id', $table->id)->where('column_name', $name)->firstOrFail();
            AiDataFilter::setColumnLevel($column, AiDataFilter::COLUMN_NONE);
            $column->save();
        }
        System::clearCache();
        $this->assertStringContainsString('condition.column', $this->error($this->tool($key, 'plan_notify', $this->notifyRequest())));
        $this->assertStringContainsString('of type user or organization', $this->error($this->tool($key, 'plan_workflow', $this->workflowRequest())));
    }

    public function testANotifyFromThePlan(): void
    {
        $key = $this->adminKey();
        $table = $this->makeTable($key);
        $request = $this->notifyRequest();

        $planned = $this->data($this->tool($key, 'plan_notify', $request));
        $this->assertSame(['mail', 'navbar'], $planned['plan']['channels']);
        $this->assertSame(['column' => 'state', 'value' => 'open'], $planned['plan']['condition']);
        $this->assertFalse(Notify::query()->where('notify_view_name', static::NOTIFY)->exists(), 'the plan makes nothing');
        $this->error($this->tool($key, 'add_notify', $request + ['confirmation' => 'made-up']));
        $this->assertFalse(Notify::query()->where('notify_view_name', static::NOTIFY)->exists());

        $this->data($this->tool($key, 'add_notify', $request + ['confirmation' => $planned['confirmation']]));
        $notify = Notify::query()->where('notify_view_name', static::NOTIFY)->first();
        $this->assertNotNull($notify);
        $this->assertSame(intval($table->id), intval($notify->target_id));
        $this->assertSame(NotifyTrigger::CREATE_UPDATE_DATA, strval($notify->notify_trigger));
        $this->assertSame(['created', 'updated'], $notify->trigger_settings['notify_saved_trigger']);
        $actions = $notify->action_settings;
        $this->assertSame([NotifyAction::EMAIL, NotifyAction::SHOW_PAGE], array_map('strval', array_column($actions, 'notify_action')));
        $approver = CustomColumn::getEloquent('approver', $table);
        $this->assertEqualsCanonicalizing([NotifyActionTarget::CREATED_USER, strval($approver->id), NotifyActionTarget::FIXED_USER], $actions[0]['notify_action_target']);
        $this->assertSame([intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2)->base_user_id)], $actions[0]['target_users']);
        // its own mail template, and the condition as a view of the kind filter
        $template = getModelName(SystemTableName::MAIL_TEMPLATE)::find($notify->mail_template_id);
        $this->assertSame('Saved: ${value:title}', $template->getValue('mail_subject'));
        $view = CustomView::query()->where('id', $notify->custom_view_id)->firstOrFail();
        $this->assertSame(ViewKindType::FILTER, strval($view->view_kind_type));
        $this->assertSame(1, $view->custom_view_filters()->count());
        $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'mcp/add_notify')->exists(), 'kept in the operation log');

        // refused: an unknown user, a column that is not a user, a role group, a bad condition, a name there already
        $bad = $this->notifyRequest();
        $bad['name'] = 'Other';
        $this->assertStringContainsString('no user', $this->error($this->tool($key, 'plan_notify', ['targets' => ['users' => ['nobody-such']]] + $bad)));
        $this->assertStringContainsString('of type user', $this->error($this->tool($key, 'plan_notify', ['targets' => ['columns' => ['title']]] + $bad)));
        $this->assertStringContainsString('role group', $this->error($this->tool($key, 'plan_notify', ['targets' => ['role_groups' => ['x']]] + $bad)));
        $this->assertStringContainsString('choices', $this->error($this->tool($key, 'plan_notify', ['condition' => ['column' => 'state', 'value' => 'lost']] + $bad)));
        $this->assertStringContainsString('channels', $this->error($this->tool($key, 'plan_notify', ['channels' => ['slack']] + $bad)));
        $this->assertStringContainsString('already', $this->error($this->tool($key, 'plan_notify', $request)));
    }

    public function testAStepOfAWorkflowTakenBackStartsNothing(): void
    {
        $key = $this->adminKey();
        $table = $this->makeTable($key);
        $this->planned($key, 'plan_workflow', 'add_workflow', $this->workflowRequest());
        System::features((array)System::features() + [Automations::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        Triggers::reset();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $flow = new AutomationFlow(['enabled' => true, 'created_user_id' => intval(TestDefine::TESTDATA_USER_LOGINID_ADMIN)]);
        $this->assertSame([], $flow->setFlow([
            'name' => 'step taken back', 'trigger' => ['type' => 'workflow', 'table' => $table->table_name],
            'actions' => [['type' => 'update_value', 'target' => 'trigger', 'values' => ['title' => 'by the flow']]],
        ]));
        $flow->save();
        try {
            $row = $table->getValueModel();
            $row->setValue(['title' => 'A chair']);
            $row->save();
            $levels = [];
            \Event::listen('eloquent.creating: ' . AutomationRun::class, function () use (&$levels) {
                $levels[] = \DB::transactionLevel();
            });
            $step = function () use ($table, $row) {
                $value = $table->getValueModel($row->id);
                $this->action($value, 'Approve')->executeAction($value, []);
            };
            try {
                SavedEffects::transaction(function () use ($step) {
                    $step();
                    throw new \RuntimeException('taken back');
                });
            } catch (\RuntimeException $e) {
                $this->assertSame('taken back', $e->getMessage());
            }
            System::clearRequestSession();
            $this->assertSame('Submitted', $table->getValueModel($row->id)->workflow_status_name);
            $this->assertSame([], $levels);

            System::clearRequestSession();
            SavedEffects::transaction($step);
            $this->assertSame([0], $levels, 'once, after the step is kept');
        } finally {
            AutomationRun::query()->where('flow_id', $flow->id)->delete();
            $flow->delete();
            Triggers::reset();
        }
    }

    public function testUndoRemovesTheNotifyAndAnUnusedWorkflowKeepsAUsedOne(): void
    {
        $key = $this->adminKey();
        $table = $this->makeTable($key);
        // 1. a workflow no row went through: removed
        $this->planned($key, 'plan_workflow', 'add_workflow', $this->workflowRequest());
        $undone = SchemaUpdates::undoLast(TableBuilder::OWNER);
        $this->assertSame([static::WORKFLOW], $undone['removed']);
        System::clearCache();
        $this->assertFalse(Workflow::withTrashed()->where('workflow_view_name', static::WORKFLOW)->exists());

        // 2. a workflow a row went through, then a notify
        $this->planned($key, 'plan_workflow', 'add_workflow', $this->workflowRequest());
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $row = $table->getValueModel();
        $row->setValue(['title' => 'A desk']);
        $row->save();
        $row = $table->getValueModel($row->id);
        $this->action($row, 'Approve')->executeAction($row, []);
        $this->planned($key, 'plan_notify', 'add_notify', $this->notifyRequest());
        $notify = Notify::query()->where('notify_view_name', static::NOTIFY)->first();
        $templateId = $notify->mail_template_id;
        $viewId = $notify->custom_view_id;

        // the notify, its view and its mail template go
        SchemaUpdates::undoLast(TableBuilder::OWNER);
        $this->assertFalse(Notify::query()->where('notify_view_name', static::NOTIFY)->exists());
        $this->assertNull(CustomView::find($viewId));
        $this->assertNull(getModelName(SystemTableName::MAIL_TEMPLATE)::withTrashed()->find($templateId));
        // the workflow holds a value: kept
        $undone = SchemaUpdates::undoLast(TableBuilder::OWNER);
        $this->assertSame([static::WORKFLOW], $undone['kept']);
        $this->assertTrue(Workflow::query()->where('workflow_view_name', static::WORKFLOW)->exists());
    }
}
