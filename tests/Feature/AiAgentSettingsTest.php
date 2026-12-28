<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\JoinedOrgFilterType;
use Exceedone\Exment\Jobs\AiAgentRunJob;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\AuthUserOrgHelper;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Queue;

/**
 * BYO AI (ISS03067): the settings of the AI workers: made with their user, who may act for them,
 * what they read and write, the runs made with their settings (the AI of a person: waiting, not
 * queued), the pages for the system administrators.
 */
class AiAgentSettingsTest extends FeatureTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->initAllTest();
        $this->kept = ['exment.features_locked' => config('exment.features_locked'), 'exment.ai_enable' => config('exment.ai_enable')];
        config(['exment.features_locked' => '', 'exment.ai_enable' => true]);
        $this->turn(true);
        AiAgentUsers::forget();
        $this->be($this->admin());
    }

    protected function tearDown(): void
    {
        $this->turn(false);
        config($this->kept);
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save([AiAgents::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
    }

    protected function admin(): LoginUser
    {
        return LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail();
    }

    protected function user(string $loginId): LoginUser
    {
        return LoginUser::where('id', $loginId)->firstOrFail();
    }

    public function testAnAiWorkerAndWhoMayActForIt(): void
    {
        $user1 = $this->user(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $user2 = $this->user(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $agent = AiAgent::query()->create(['name' => 'Support reply draft', 'act_users' => [intval($user1->base_user_id)]]);
        $this->assertNotNull($agent->agent_user_id, 'its user is made with it');
        $this->assertTrue(AiAgentUsers::isUser(intval($agent->agent_user_id)));
        $this->assertSame(AiAgentRun::MODE_MCP, $agent->mode);
        $this->assertSame($agent->id, AiAgent::ofUser(intval($agent->agent_user_id))?->id);

        $this->assertTrue($agent->mayAct($user1));
        $this->assertFalse($agent->mayAct($user2));
        $this->assertSame([$agent->id], array_map(fn ($a) => $a->id, AiAgent::actedBy($user1)));
        $this->assertSame([], AiAgent::actedBy($user2));

        // by a role group of the person
        $groups = Features::roleGroupIds($user2);
        if (count($groups) > 0) {
            $agent->act_role_groups = [$groups[0]];
            $agent->save();
            $this->assertTrue($agent->refresh()->mayAct($user2));
        }
        // by an organization of the person
        $enum = JoinedOrgFilterType::getEnum(System::org_joined_type_role_group(), JoinedOrgFilterType::ALL);
        $organizations = (array)AuthUserOrgHelper::getOrganizationIdsForQuery($enum, intval($user2->base_user_id));
        if (count($organizations) > 0) {
            $agent->act_role_groups = [];
            $agent->act_organizations = [intval(reset($organizations))];
            $agent->save();
            $this->assertTrue($agent->refresh()->mayAct($user2));
        }

        // stopped: nobody acts for it
        $agent->active = false;
        $agent->save();
        $this->assertFalse($agent->refresh()->mayAct($user1));
        $this->assertNull(AiAgent::ofUser(intval($agent->agent_user_id)));
    }

    public function testWhatItReadsAndWrites(): void
    {
        $agent = AiAgent::query()->create([
            'name' => 'Rules',
            'read_tables' => [TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL, TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL],
            'write_columns' => [TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL . '.text', TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL . '.text', 'nonsense'],
            'write_comment' => true,
        ]);
        $this->assertSame(['columns' => ['text'], 'comment' => true, 'children' => []], $agent->rulesFor(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL));
        $this->assertSame(['columns' => [], 'comment' => true, 'children' => []], $agent->rulesFor(TestDefine::TESTDATA_TABLE_NAME_EDIT));
        $this->assertTrue($agent->readsTable(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL));
        $this->assertFalse($agent->readsTable(TestDefine::TESTDATA_TABLE_NAME_EDIT));

        // a table closed to AI is not read
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $table->setOption(AiDataFilter::TABLE_OPTION, AiDataFilter::ACCESS_NONE);
        $table->save();
        System::clearCache();
        $this->assertFalse($agent->readsTable(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL));
    }

    public function testARunWithTheSettingsOfTheAiWorker(): void
    {
        Queue::fake();
        $agent = AiAgent::query()->create([
            'name' => 'Draft',
            'instruction' => 'Write a draft of the reply.',
            'write_columns' => [TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL . '.text'],
            'write_comment' => true,
        ]);
        /** @var CustomValue $row */
        $row = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL)->getValueModel()->query()->orderBy('id')->firstOrFail();
        $run = AiAgents::request($row, intval($agent->agent_user_id), $this->admin(), ['instruction' => 'Mind the date.']);

        $this->assertSame(AiAgentRun::MODE_MCP, $run->mode);
        $this->assertSame(AiAgentRun::PENDING, $run->status, 'it waits for the AI of a person');
        $this->assertSame($agent->id, $run->ai_agent_id);
        $this->assertSame(['columns' => ['text'], 'comment' => true, 'children' => []], $run->writeRules());
        $this->assertSame("Write a draft of the reply.\n\nMind the date.", $run->instruction);
        Queue::assertNotPushed(AiAgentRunJob::class);
    }

    public function testThePages(): void
    {
        $this->get(admin_url('ai_agents'))->assertOk();
        $this->get(admin_url('ai_agents/create'))->assertOk()->assertSee(exmtrans('ai_agent.write_columns'));
        $this->post(admin_url('ai_agents'), [
            'name' => 'Made on the page',
            'mode' => AiAgentRun::MODE_MCP,
            'instruction' => 'Do the work.',
            'read_tables' => [TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL],
            'write_columns' => [TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL . '.text'],
            'write_comment' => '1',
            'active' => '1',
        ])->assertRedirect();
        $made = AiAgent::query()->where('name', 'Made on the page')->first();
        $this->assertNotNull($made);
        $this->assertSame([TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL . '.text'], array_values(array_filter((array)$made->write_columns)));
        $this->assertTrue(AiAgentUsers::isUser(intval($made->agent_user_id)));
        $this->get(admin_url('ai_agents/' . $made->id . '/edit'))->assertOk()->assertSee('Made on the page');

        // the tables closed to AI later stay chosen when the page is saved again, and are not used
        $chosen = TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL;
        $this->setAiAccess(AiDataFilter::ACCESS_NONE, $chosen);
        $this->get(admin_url('ai_agents/' . $made->id . '/edit'))->assertOk()->assertSee(exmtrans('ai_agent.not_open'));
        $this->put(admin_url('ai_agents/' . $made->id), ['name' => 'Saved again', 'mode' => AiAgentRun::MODE_MCP, 'instruction' => 'Do the work.',
            'read_tables' => [$chosen], 'write_columns' => [$chosen . '.text'], 'write_comment' => '1', 'active' => '1'])->assertRedirect();
        $made->refresh();
        $this->assertSame(['Saved again', [$chosen], [$chosen . '.text']], [$made->name, array_values(array_filter((array)$made->read_tables)), array_values(array_filter((array)$made->write_columns))]);
        $this->assertFalse($made->readsTable($chosen));

        // not for the other users (asked as ajax: the page of a refusal ends the process)
        $this->be($this->user(TestDefine::TESTDATA_USER_LOGINID_USER2));
        System::clearRequestSession();
        $this->assertNotSame(200, $this->get(admin_url('ai_agents'), ['X-Requested-With' => 'XMLHttpRequest'])->getStatusCode());
    }
}
