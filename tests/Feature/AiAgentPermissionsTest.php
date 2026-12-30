<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\AiAgentController;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\AiAgent\AiAgentPlans;
use Exceedone\Exment\Services\AiAgent\AiAgentRunner;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;

/**
 * BYO AI: what each person may see and do of the AI workers and their works.
 * - The page of a work (Audit, "manage the AI workers"): the values only to who reads the row, or a system
 *   administrator; the others see that they are not shown.
 * - Undo: as the button, only who the AI worker names to undo or stop its work (and who manages them), not anybody
 *   who may edit the row.
 * - The settings of an AI worker by who is not a system administrator: only the tables and columns they read; one an
 *   administrator gave before stays.
 * For the system administrator, a reviewer / a manager, and an ordinary person.
 */
class AiAgentPermissionsTest extends FeatureTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    /** a table every user may read and edit */
    protected const OPEN = TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS;

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->openTablesToAi();
        $this->kept = ['exment.features_locked' => config('exment.features_locked'), 'exment.ai_enable' => config('exment.ai_enable')];
        config(['exment.features_locked' => '', 'exment.ai_enable' => true]);
        Features::save([AiAgents::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        AiAgentUsers::forget();
        AiMasking::reset();
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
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
        $group = RoleGroup::create(['role_group_name' => 'ai_perm_' . $permission . '_' . $user->id, 'role_group_view_name' => 'ai perm ' . $permission]);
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

    /** A table the user may not read (made by people), or the test is skipped. */
    protected function unreadableFor(LoginUser $user): CustomTable
    {
        $this->be($user);
        System::clearRequestSession();
        foreach (CustomTable::allRecords() as $table) {
            if (!$table instanceof CustomTable || boolval($table->system_flg) || in_array($table->table_name, \Exceedone\Exment\Enums\SystemTableName::arrays(), true)) {
                continue;
            }
            if ($table->enableAccess() !== true) {
                $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
                return $table;
            }
        }
        $this->markTestSkipped('every table of the test data is readable by ' . $user->id);
    }

    /**
     * A work written on a row of the table: the value "Secret 4271" (not a pattern the masking hides).
     *
     * @param array<string, mixed> $agentAttributes
     * @return array{0: AiAgentRun, 1: CustomValue, 2: AiAgent}
     */
    protected function writtenWork(CustomTable $table, string $column, array $agentAttributes = []): array
    {
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        // a new row of the table (the test data has none in some tables)
        /** @var CustomValue $row */
        $row = $table->getValueModel();
        $row->setValue([$column => 'before']);
        $row->save();
        System::clearRequestSession();
        $agent = AiAgent::query()->create($agentAttributes + ['name' => 'Permissions ' . $table->table_name, 'write_columns' => [$table->table_name . '.' . $column]]);
        $run = AiAgentRun::start([
            'source' => AiAgentRun::SOURCE_PLUGIN,
            'table_name' => $table->table_name,
            'record_id' => intval($row->id),
            'requested_user_id' => intval($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id),
            'agent_user_id' => intval($agent->agent_user_id),
            'ai_agent_id' => intval($agent->id),
            'mode' => AiAgentRun::MODE_MCP,
            'write_rules' => ['columns' => [$column], 'comment' => false],
        ]);
        $agentLogin = AiAgentUsers::loginOf(intval($agent->agent_user_id));
        $this->assertNotNull($agentLogin);
        $run->claim(intval($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id), 'Test client');
        $plan = AiAgentRunner::actingAs($agentLogin, function () use ($run, $column) {
            $record = AiAgentRunner::record($run);
            $this->assertNotNull($record, 'the AI worker reads the row');
            return AiAgentPlans::check($run, $record, ['values' => [$column => 'Secret 4271'], 'updated_at' => $record->updated_at?->format('Y-m-d H:i:s')]);
        });
        AiAgentPlans::keep($run, $plan);
        AiAgentPlans::write($run->refresh(), $agentLogin);
        System::clearRequestSession();
        return [$run->refresh(), $row, $agent];
    }

    /** Opens the table to every user (the user of the AI writes there). */
    protected function open(CustomTable $table): void
    {
        $table->setOption('all_user_viewable_flg', '1');
        $table->setOption('all_user_editable_flg', '1');
        $table->save();
        System::clearCache();
    }

    /**
     * The page of a work: the administrator sees the values; Audit that may not read the row sees they are not shown;
     * an ordinary person does not open the page.
     */
    public function testTheValuesOfAWorkOnlyToWhoReadsTheRow(): void
    {
        $auditor = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $table = $this->unreadableFor($auditor);
        $column = $table->custom_columns_cache->first(fn ($c) => $c->column_type === 'text');
        if (!isset($column)) {
            $this->markTestSkipped('no text column in ' . $table->table_name);
        }
        // the user of the AI may write the row (it reads with its own permissions); the table stays closed to the auditor
        $agentPermissions = function (AiAgent $agent) use ($table) {
            $group = RoleGroup::create(['role_group_name' => 'ai_perm_agent_' . $agent->id, 'role_group_view_name' => 'ai perm agent']);
            RoleGroupPermission::create(['role_group_id' => $group->id, 'role_group_permission_type' => RoleType::TABLE, 'role_group_target_id' => $table->id, 'permissions' => [Permission::CUSTOM_VALUE_EDIT_ALL]]);
            $member = new RoleGroupUserOrganization();
            $member->role_group_id = $group->id;
            $member->role_group_user_org_type = 'user';
            $member->role_group_target_id = $agent->agent_user_id;
            $member->save();
            System::clearCache();
            System::clearRequestSession();
        };
        $probe = AiAgent::query()->create(['name' => 'probe']);
        $agentPermissions($probe);
        [$run] = $this->writtenWork($table, strval($column->column_name), ['agent_user_id' => $probe->agent_user_id]);

        // the system administrator
        $admin = $this->get(admin_url('ai_agent_runs/' . $run->id));
        $admin->assertOk();
        $admin->assertSee('Secret 4271');

        // Audit, who may not read the row
        $this->grant($auditor, Permission::AUDIT);
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $audit = $this->get(admin_url('ai_agent_runs/' . $run->id));
        $audit->assertOk();
        $audit->assertDontSee('Secret 4271');
        $audit->assertSee(strval(exmtrans('ai_agent.run.values_hidden')));

        // an ordinary person (no Audit, no manage)
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->assertNotSame(200, $this->get(admin_url('ai_agent_runs/' . $run->id), ['X-Requested-With' => 'XMLHttpRequest'])->getStatusCode());
    }

    /**
     * Undo: the reviewer named by the AI worker undoes; who may edit the row but is not named does not (refused, as
     * the button is not shown to them); the administrator does.
     */
    public function testUndoOnlyByTheReviewer(): void
    {
        $table = CustomTable::getEloquent(static::OPEN);
        $this->open($table);
        $user1 = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        [$run, $row] = $this->writtenWork($table, 'text', ['review_users' => [intval($user1->base_user_id)]]);
        $undo = admin_urls('data', static::OPEN, $row->id, 'ai_runs', $run->id, 'undo');

        // user2 may edit the row, but the AI worker names user1
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $this->assertSame(403, $this->post($undo, [], ['X-Requested-With' => 'XMLHttpRequest'])->getStatusCode());
        $this->assertNull($run->refresh()->undone_at, 'not undone by who is not named');

        // the reviewer
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->post($undo)->assertRedirect();
        $this->assertNotNull($run->refresh()->undone_at, 'undone by the reviewer');
        // pressed twice: the person may, the work says it is undone already (not a refusal)
        $this->post($undo)->assertRedirect();
        $this->assertNotSame(403, $this->post($undo, [], ['X-Requested-With' => 'XMLHttpRequest'])->getStatusCode());

        // the administrator undoes another work of the same AI worker
        [$run2, $row2] = $this->writtenWork($table, 'text', ['review_users' => [intval($user1->base_user_id)]]);
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->post(admin_urls('data', static::OPEN, $row2->id, 'ai_runs', $run2->id, 'undo'))->assertRedirect();
        $this->assertNotNull($run2->refresh()->undone_at, 'undone by the administrator');
    }

    /**
     * The settings of an AI worker: a manager who is not a system administrator is offered only the tables they read,
     * a new one they may not read is refused, and one an administrator gave before stays.
     */
    public function testTheTablesOfAnAiWorkerByWhoReadsThem(): void
    {
        $user2 = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $closed = $this->unreadableFor($user2);
        $open = CustomTable::getEloquent(static::OPEN);
        $this->open($open);

        // the administrator is offered every table
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->assertArrayHasKey($closed->table_name, AiAgentController::tableOptions());

        // a manager who may not read the table
        $this->grant($user2, Permission::AI_AGENT_MANAGE);
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $options = AiAgentController::tableOptions();
        $this->assertArrayNotHasKey($closed->table_name, $options, 'not offered');
        $this->assertArrayHasKey($open->table_name, $options);

        $before = AiAgent::query()->count();
        $this->post(admin_url('ai_agents'), ['name' => 'By a manager', 'mode' => AiAgentRun::MODE_MCP, 'read_tables' => [$closed->table_name, '']]);
        $this->assertSame($before, AiAgent::query()->count(), 'a table the manager may not read is refused');
        $this->post(admin_url('ai_agents'), ['name' => 'By a manager', 'mode' => AiAgentRun::MODE_MCP, 'read_tables' => [$open->table_name, '']]);
        $this->assertSame($before + 1, AiAgent::query()->count(), 'a table the manager reads');

        // a table an administrator gave stays when the manager saves the settings
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $agent = AiAgent::query()->create(['name' => 'Given by the administrator', 'read_tables' => [$closed->table_name, $open->table_name]]);
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $this->put(admin_url('ai_agents/' . $agent->id), ['name' => 'Renamed by a manager', 'mode' => AiAgentRun::MODE_MCP, 'read_tables' => [$open->table_name, '']]);
        $agent->refresh();
        $this->assertSame('Renamed by a manager', $agent->name);
        $this->assertContains($closed->table_name, array_map('strval', (array)$agent->read_tables), 'kept');

        // a system administrator removes what is not in the list any more (a table deleted, hidden from AI)
        $agent->read_tables = [$open->table_name, 'no_such_table_any_more'];
        $agent->save();
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $this->put(admin_url('ai_agents/' . $agent->id), ['name' => 'Renamed again', 'mode' => AiAgentRun::MODE_MCP, 'read_tables' => [$open->table_name, '']]);
        $this->assertContains('no_such_table_any_more', array_map('strval', (array)$agent->refresh()->read_tables), 'kept by who is not a system administrator');
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->put(admin_url('ai_agents/' . $agent->id), ['name' => 'Cleaned by the administrator', 'mode' => AiAgentRun::MODE_MCP, 'read_tables' => [$open->table_name, '']]);
        $this->assertSame([$open->table_name], array_values(array_map('strval', (array)$agent->refresh()->read_tables)), 'removed by a system administrator');
    }
}
