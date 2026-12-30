<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowAction;
use Exceedone\Exment\Model\WorkflowStatus;
use Exceedone\Exment\Model\WorkflowValue;
use Exceedone\Exment\Services\AiAgent\AiAgentPlans;
use Exceedone\Exment\Services\AiAgent\AiAgentRunner;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\AiAgent\AiAgentWorkflow;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\TableBuilder;
use Exceedone\Exment\Services\Mcp\WorkflowBuilder;
use Exceedone\Exment\Services\NotifyService;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;

/**
 * BYO AI (ISS03067): the AI workers in the workflows. An AI worker chosen as a worker of a step
 * gets its work when a row comes to the step (with the description of the action), the people who
 * may act for it are told with the bell, nothing is mailed to its user, and it writes its columns
 * even when the step locks the data. Made on a table of its own (no transaction: a table is made;
 * all is removed afterwards).
 */
class AiAgentWorkflowTest extends FeatureTestBase
{
    use OpensTablesToAi;
    protected const TABLE = 'ai_wf_request';
    protected const WORKFLOW = 'AI worker flow';
    protected const AGENT = 'AI worker of the flow (test)';

    /** @var mixed */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->initAllTest();
        config(['exment.features_locked' => '', 'exment.ai_enable' => true]);
        $this->features = System::features();
        Features::save([AiAgents::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        AiAgentUsers::forget();
        $this->dropAll();
        $this->be($this->admin());
    }

    protected function tearDown(): void
    {
        $this->dropAll();
        System::features($this->features);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function dropAll(): void
    {
        foreach (Workflow::withTrashed()->where('workflow_view_name', static::WORKFLOW)->get() as $workflow) {
            WorkflowValue::query()->where('workflow_id', $workflow->id)->delete();
            $workflow->forceDelete();
        }
        AiAgentRun::query()->where('table_name', static::TABLE)->delete();
        NotifyNavbar::query()->withoutGlobalScopes()->where('parent_type', static::TABLE)->delete();
        foreach (AiAgent::query()->where('name', static::AGENT)->get() as $agent) {
            $userId = intval($agent->agent_user_id);
            LoginUser::query()->where('base_user_id', $userId)->delete();
            getModelName(SystemTableName::USER)::withTrashed()->withoutGlobalScopes()->where('id', $userId)->forceDelete();
            $agent->delete();
        }
        foreach (CustomTable::query()->where('table_name', static::TABLE)->get() as $table) {
            $table->delete();
        }
        AiAgentUsers::forget();
        System::clearCache();
    }

    protected function admin(): LoginUser
    {
        return LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail();
    }

    /**
     * The table, its AI worker and the workflow: start (the admin) → "AI" (the AI worker and the
     * admin; the description of the work on the action) → done.
     *
     * @return array{0: CustomTable, 1: AiAgent, 2: Workflow}
     */
    protected function build(): array
    {
        $admin = $this->admin();
        $table = TableBuilder::create(TableBuilder::plan(['table' => static::TABLE, 'label' => 'AI request', 'columns' => [
            ['name' => 'title', 'type' => 'text'],
            ['name' => 'memo', 'type' => 'textarea'],
        ]]), $admin);
        $table->setOption('all_user_editable_flg', '1');
        $table->save();
        System::clearCache();
        $user1 = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER1)->firstOrFail();
        $agent = AiAgent::query()->create([
            'name' => static::AGENT,
            'write_columns' => [static::TABLE . '.memo'],
            'write_comment' => true,
            'act_users' => [intval($user1->base_user_id)],
        ]);
        $agentCode = strval(getModelName(SystemTableName::USER)::withoutGlobalScopes()->find($agent->agent_user_id)->getValue('user_code'));
        $adminCode = strval($admin->base_user->getValue('user_code'));
        $workflow = WorkflowBuilder::add($table, WorkflowBuilder::plan($table, ['name' => static::WORKFLOW, 'steps' => [
            ['name' => 'Start', 'users' => [$adminCode]],
            ['name' => 'AI', 'users' => [$agentCode, $adminCode]],
            ['name' => 'Done'],
        ]]), $admin);
        System::clearCache();
        // the description of the work on the actions of the step "AI"
        $status = WorkflowStatus::query()->where('workflow_id', $workflow->id)->where('status_name', 'AI')->firstOrFail();
        foreach (WorkflowStatus::getActionsByFrom($status->id, $workflow, true) as $action) {
            $action->setOption('work_description', 'Write a draft in memo.');
            $action->save();
            // the AI worker is a worker of the step, as a person chosen on the page of the workflow
            if (!\Exceedone\Exment\Model\WorkflowAuthority::query()->where('workflow_action_id', $action->id)->where('related_type', 'user')->where('related_id', $agent->agent_user_id)->exists()) {
                \Exceedone\Exment\Model\WorkflowAuthority::insert([['workflow_action_id' => $action->id, 'related_type' => 'user', 'related_id' => $agent->agent_user_id]]);
            }
        }
        System::clearCache();
        return [$table, $agent, $workflow];
    }

    public function testTheWorkOfAnAiWorkerAtAStep(): void
    {
        [$table, $agent, $workflow] = $this->build();
        $row = $table->getValueModel();
        $row->setValue(['title' => 'A question']);
        $row->save();
        /** @var CustomValue $row */
        $row = $table->getValueModel($row->id);

        /** @var WorkflowAction $start */
        $start = WorkflowStatus::getActionsByFrom(null, $workflow, true)->first();
        AiAgentWorkflow::$lastError = 'not called';
        $start->executeAction($row, ['comment' => '']);

        /** @var AiAgentRun|null $run */
        $run = AiAgentRun::query()->where('table_name', static::TABLE)->where('record_id', $row->id)->first();
        $this->assertNotNull($run, 'the work of the AI worker is made: ' . strval(AiAgentWorkflow::$lastError) . ' / user ' . $agent->agent_user_id . ' / authorities '
            . json_encode(\Exceedone\Exment\Model\WorkflowAuthority::query()->whereIn('workflow_action_id', WorkflowAction::query()->where('workflow_id', $workflow->id)->pluck('id'))->get(['workflow_action_id', 'related_type', 'related_id'])->toArray()));
        $this->assertSame(AiAgentRun::SOURCE_WORKFLOW, $run->source);
        $this->assertSame(AiAgentRun::MODE_MCP, $run->mode);
        $this->assertSame(AiAgentRun::PENDING, $run->status);
        $this->assertSame($agent->id, $run->ai_agent_id);
        $this->assertSame('Write a draft in memo.', $run->instruction);
        $this->assertSame(['columns' => ['memo'], 'comment' => true, 'children' => []], $run->writeRules());

        // the bell to the people who may act for it
        $user1 = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER1)->firstOrFail();
        $this->assertTrue(NotifyNavbar::query()->withoutGlobalScopes()->where('parent_type', static::TABLE)->where('parent_id', $row->id)->where('target_user_id', $user1->base_user_id)->exists());

        // nothing is mailed to its user
        $agentUser = getModelName(SystemTableName::USER)::withoutGlobalScopes()->find($agent->agent_user_id);
        $this->assertTrue(AiAgentUsers::isTarget($agentUser));
        $this->assertSame([], NotifyService::getAddresses([$agentUser]));

        // the step locks the data: the AI worker, a worker of the step, writes its column still
        $status = WorkflowStatus::query()->where('workflow_id', $workflow->id)->where('status_name', 'AI')->firstOrFail();
        $status->datalock_flg = 1;
        $status->save();
        System::clearCache();
        $login = AiAgentUsers::loginOf(intval($agent->agent_user_id));
        $this->assertNotNull($login);
        $plan = AiAgentRunner::actingAs($login, function () use ($run) {
            $record = AiAgentRunner::record($run);
            $this->assertNotNull($record);
            $this->assertTrue(AiAgentWorkflow::actorOfStep($record));
            return AiAgentPlans::check($run, $record, ['values' => ['memo' => 'A draft'], 'updated_at' => $record->updated_at?->format('Y-m-d H:i:s')]);
        });
        AiAgentPlans::keep($run, $plan);
        AiAgentPlans::write($run->refresh(), $login);
        $this->assertSame('A draft', $table->getValueModel($row->id)->getValue('memo'));

        // a person who is not a worker of the step
        $user2 = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER2)->firstOrFail();
        $this->assertFalse(AiAgentRunner::actingAs($user2, fn () => AiAgentWorkflow::actorOfStep($table->getValueModel($row->id))));
    }

    public function testNothingWhileTheFeatureIsOff(): void
    {
        [$table, , $workflow] = $this->build();
        Features::save([AiAgents::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        $row = $table->getValueModel();
        $row->setValue(['title' => 'Off']);
        $row->save();
        WorkflowStatus::getActionsByFrom(null, $workflow, true)->first()->executeAction($table->getValueModel($row->id), ['comment' => '']);
        $this->assertFalse(AiAgentRun::query()->where('table_name', static::TABLE)->exists());
    }
}
