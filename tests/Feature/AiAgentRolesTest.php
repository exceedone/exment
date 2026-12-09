<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowAction;
use Exceedone\Exment\Model\WorkflowAuthority;
use Exceedone\Exment\Services\AiAgent\AiAgentRoles;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * BYO AI, stage 2 (ISS03067): the roles. The permission "BYO AI: manage the AI workers" of the role
 * groups (the AI workers, their works, the choice of an AI worker in a workflow), Audit (the works
 * only), and who may undo or stop the work of an AI worker.
 */
class AiAgentRolesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->kept = ['exment.features_locked' => config('exment.features_locked'), 'exment.ai_enable' => config('exment.ai_enable')];
        config(['exment.features_locked' => '', 'exment.ai_enable' => true]);
        Features::save([AiAgents::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        AiAgentUsers::forget();
    }

    protected function tearDown(): void
    {
        Features::save([AiAgents::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        Features::reset();
        config($this->kept);
        parent::tearDown();
    }

    protected function login(string $id): LoginUser
    {
        System::clearRequestSession();
        return LoginUser::findOrFail($id);
    }

    protected function grant(LoginUser $user, string $permission): void
    {
        $group = RoleGroup::create(['role_group_name' => 'ai_roles_' . $permission, 'role_group_view_name' => 'ai roles ' . $permission]);
        RoleGroupPermission::create(['role_group_id' => $group->id, 'role_group_permission_type' => RoleType::SYSTEM, 'role_group_target_id' => null, 'permissions' => [$permission]]);
        $member = new RoleGroupUserOrganization();
        $member->role_group_id = $group->id;
        $member->role_group_user_org_type = 'user';
        $member->role_group_target_id = $user->base_user_id;
        $member->save();
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    public function testThePermissionToManage(): void
    {
        $this->assertContains(Permission::AI_AGENT_MANAGE, Permission::SYSTEM_ROLE_PERMISSIONS);
        $this->assertTrue(AiAgentRoles::canManage($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN)));
        $this->assertFalse(AiAgentRoles::canManage($this->login(TestDefine::TESTDATA_USER_LOGINID_USER2)), 'nobody else by default');
        $this->assertFalse(AiAgentRoles::canSeeRuns($this->login(TestDefine::TESTDATA_USER_LOGINID_USER2)));

        $this->grant($this->login(TestDefine::TESTDATA_USER_LOGINID_USER2), Permission::AI_AGENT_MANAGE);
        $user2 = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertTrue(AiAgentRoles::canManage($user2));
        $this->assertTrue(AiAgentRoles::canSeeRuns($user2));

        $this->be($user2);
        $this->get(admin_url('ai_agents'))->assertOk()->assertSee(exmtrans('ai_guard.stop.stop_all'))->assertDontSee(admin_url('ai_guard'));
        $this->get(admin_url('ai_agent_runs'))->assertOk();
        // the settings of the whole site stay with the system administrators (asked as ajax: the page of a refusal ends the process)
        $this->assertNotSame(200, $this->get(admin_url('ai_guard'), ['X-Requested-With' => 'XMLHttpRequest'])->getStatusCode());

        // Audit sees the works, not the AI workers
        $this->grant($this->login(TestDefine::TESTDATA_USER_LOGINID_USER1), Permission::AUDIT);
        $user1 = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertFalse(AiAgentRoles::canManage($user1));
        $this->assertTrue(AiAgentRoles::canSeeRuns($user1));
        $this->be($user1);
        $this->get(admin_url('ai_agent_runs'))->assertOk();
        $this->assertNotSame(200, $this->get(admin_url('ai_agents'), ['X-Requested-With' => 'XMLHttpRequest'])->getStatusCode());
    }

    public function testWhoMayUndoOrStop(): void
    {
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $user1 = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $user2 = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $agent = AiAgent::query()->create(['name' => 'Reviewed']);
        $this->assertTrue($agent->mayReview($user2), 'anybody (who may edit the row) when nobody is chosen');

        $agent->review_users = [intval($user1->base_user_id)];
        $agent->save();
        $this->assertTrue($agent->mayReview($user1));
        $this->assertFalse($agent->mayReview($user2));
        $this->assertTrue($agent->mayReview($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN)), 'who manages the AI workers');
    }

    public function testAnAiWorkerChosenInAWorkflow(): void
    {
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $agent = AiAgent::query()->create(['name' => 'In a workflow']);
        $person = intval($this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id);
        $targets = json_encode(['work_target_type' => 'fix', 'user' => [$agent->agent_user_id, $person]]);
        $this->assertSame([intval($agent->agent_user_id)], AiAgentRoles::newAgentUsers(['work_targets' => $targets]));
        $this->assertSame([], AiAgentRoles::newAgentUsers(['work_targets' => json_encode(['work_target_type' => 'fix', 'user' => [$person]])]));

        // chosen before: it stays (for who may not choose one)
        /** @var WorkflowAction|null $action */
        $action = WorkflowAction::query()->whereIn('workflow_id', Workflow::query()->pluck('id'))->orderBy('id')->first();
        if (!isset($action)) {
            $this->markTestSkipped('No workflow in the test data.');
        }
        WorkflowAuthority::insert([['workflow_action_id' => $action->id, 'related_type' => 'user', 'related_id' => $agent->agent_user_id]]);
        $this->assertSame([], AiAgentRoles::newAgentUsers(['id' => $action->id, 'work_targets' => $targets]));
    }
}
