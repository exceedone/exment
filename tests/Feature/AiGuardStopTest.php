<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\AiAgent\AiAgentException;
use Exceedone\Exment\Services\AiAgent\AiAgentRunner;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;

/**
 * BYO AI, stage 2 (ISS03067): the stop. A system administrator stops all of BYO AI, or one AI
 * worker: no new work, the works waiting given back to a person, MCP answers that the AI is
 * stopped (all the tools for the site, the work of the AI worker for one), until it is resumed.
 */
class AiGuardStopTest extends ApiTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL;

    /** @var array<string, mixed> */
    protected array $kept = [];

    /** @var mixed */
    protected $keptGuard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->kept = ['exment.features_locked' => config('exment.features_locked'), 'exment.ai_enable' => config('exment.ai_enable'),
            'exment.mcp_calls_per_minute' => config('exment.mcp_calls_per_minute')];
        config(['exment.features_locked' => '', 'exment.ai_enable' => true, 'exment.mcp_calls_per_minute' => 600]);
        $this->keptGuard = System::ai_guard();
        $this->features(true);
        AiAgentUsers::forget();
        AiMasking::reset();
        AiGuard::reset();
    }

    protected function tearDown(): void
    {
        System::ai_guard($this->keptGuard ?? []);
        AiGuard::reset();
        $this->features(false);
        config($this->kept);
        parent::tearDown();
    }

    protected function features(bool $on): void
    {
        System::features([
            Features::MCP => ['enabled' => $on, 'role_groups' => null],
            Features::API_KEYS => ['enabled' => $on, 'role_groups' => null],
            AiAgents::FEATURE => ['enabled' => $on, 'role_groups' => null],
        ]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function login(string $id): LoginUser
    {
        return LoginUser::findOrFail($id);
    }

    protected function key(string $loginId): string
    {
        return UserApiKeys::create((int)$this->login($loginId)->base_user_id, 'ai stop test', array_merge(UserApiKeys::readOnlyScopes(), [ApiScope::AI_WORK]))[1];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function tool(string $bearer, string $name, array $arguments = []): array
    {
        \Auth::forgetGuards();
        System::clearRequestSession();
        $response = $this->call('POST', exment_api_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer $bearer",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]), (string)json_encode(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]));
        $response->assertOk();
        $result = $response->json('result');
        $this->assertIsArray($result, (string)$response->getContent());
        return $result;
    }

    /**
     * @param array<string, mixed> $result
     */
    protected function text(array $result): string
    {
        return (string)($result['content'][0]['text'] ?? '');
    }

    /**
     * Two AI workers user1 acts for, and a work of the first waiting on a row.
     *
     * @return array{0: AiAgent, 1: AiAgent, 2: AiAgentRun, 3: CustomValue}
     */
    protected function work(): array
    {
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $table = CustomTable::getEloquent(static::TABLE);
        $table->setOption('all_user_viewable_flg', '1');
        $table->setOption('all_user_editable_flg', '1');
        $table->save();
        System::clearCache();
        /** @var CustomValue $row */
        $row = $table->getValueModel()->query()->orderBy('id')->firstOrFail();
        $user1 = (int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id;
        $first = AiAgent::query()->create(['name' => 'First', 'act_users' => [$user1], 'read_tables' => [static::TABLE], 'write_columns' => [static::TABLE . '.text']]);
        $second = AiAgent::query()->create(['name' => 'Second', 'act_users' => [$user1], 'read_tables' => [static::TABLE], 'write_columns' => [static::TABLE . '.text']]);
        $run = AiAgents::request($row, intval($first->agent_user_id), $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        \Auth::logout();
        return [$first, $second, $run, $row];
    }

    public function testTheSiteStoppedAndResumed(): void
    {
        [$first, , $run, $row] = $this->work();
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertFalse($this->tool($key, 'list_tables')['isError']);

        $given = AiGuard::stopAll($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN), "Checking a leak\n");
        $this->assertSame(1, $given);
        $stopped = AiGuard::siteStopped();
        $this->assertNotNull($stopped);
        $this->assertSame('Checking a leak', $stopped['reason']);
        $this->assertSame((int)$this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id, $stopped['by']);

        // the work waiting is given back to a person
        $run->refresh();
        $this->assertSame(AiAgentRun::FAILED, $run->status);
        $this->assertSame(AiGuard::STOPPED, $run->reason);

        // MCP gives nothing: the tools of the data and those of the work
        foreach (['list_tables' => [], 'get_data' => ['table' => static::TABLE, 'id' => $row->id], 'list_ai_tasks' => []] as $name => $args) {
            $result = $this->tool($key, $name, $args);
            $this->assertTrue($result['isError'], $name);
            $this->assertSame(AiGuard::SITE_STOPPED_MESSAGE, $this->text($result), $name);
        }

        // no new work
        try {
            AiAgents::request($row, intval($first->agent_user_id), $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
            $this->fail('a work was made while stopped');
        } catch (AiAgentException $e) {
            $this->assertSame(AiAgentException::STOPPED, $e->reason);
        }

        AiGuard::resumeAll($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->assertNull(AiGuard::siteStopped());
        $this->assertFalse($this->tool($key, 'list_tables')['isError']);
        $this->assertSame(AiAgentRun::FAILED, $run->refresh()->status, 'the work given back stays with the people');
        $this->assertSame(AiAgentRun::PENDING, AiAgents::request($row, intval($first->agent_user_id))->status);
    }

    public function testOneAiWorkerStopped(): void
    {
        [$first, $second, $run, $row] = $this->work();
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertSame(1, AiGuard::stop($first, $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'Wrong instruction'));
        $first->refresh();
        $this->assertTrue($first->isStopped());
        $this->assertSame('Wrong instruction', $first->stop_reason);
        $this->assertTrue(AiGuard::stoppedFor(intval($first->id)));
        $this->assertFalse(AiGuard::stoppedFor(intval($second->id)));
        $this->assertSame(AiGuard::STOPPED, $run->refresh()->reason);

        // the other AI worker still works
        $this->assertFalse($this->tool($key, 'list_tables')['isError']);
        $other = AiAgents::request($row, intval($second->agent_user_id));
        $tasks = $this->tool($key, 'list_ai_tasks')['structuredContent']['untrusted_data']['tasks'];
        $this->assertSame([$other->id], array_column($tasks, 'task'));

        // the stopped one: no new work; its work (made before, or by a plugin) answers that it is stopped
        try {
            AiAgents::requestOf($row, intval($first->id));
            $this->fail('a work was made for a stopped AI worker');
        } catch (AiAgentException $e) {
            $this->assertSame(AiAgentException::STOPPED, $e->reason);
        }
        $made = AiAgentRun::start(['source' => AiAgentRun::SOURCE_PLUGIN, 'ai_agent_id' => $first->id, 'table_name' => static::TABLE,
            'record_id' => $row->id + 100000, 'agent_user_id' => $first->agent_user_id, 'mode' => AiAgentRun::MODE_MCP]);
        $result = $this->tool($key, 'get_ai_task', ['task' => $made->id]);
        $this->assertTrue($result['isError']);
        $this->assertSame(AiGuard::AGENT_STOPPED_MESSAGE, $this->text($result));

        AiGuard::resume($first, $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->assertFalse($first->refresh()->isStopped());
        $this->assertFalse(AiGuard::stoppedFor(intval($first->id)));
    }

    public function testTheServerDoesNotAskWhenStopped(): void
    {
        [$first, , , $row] = $this->work();
        AiGuard::stop($first, $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $run = AiAgentRun::start(['source' => AiAgentRun::SOURCE_PLUGIN, 'ai_agent_id' => $first->id, 'table_name' => static::TABLE,
            'record_id' => $row->id, 'agent_user_id' => $first->agent_user_id, 'mode' => AiAgentRun::MODE_SERVER]);
        AiAgentRunner::run(intval($run->id));
        $run->refresh();
        $this->assertSame(AiAgentRun::FAILED, $run->status);
        $this->assertSame(AiGuard::STOPPED, $run->reason);
    }

    public function testThePagesOfTheStop(): void
    {
        [$first] = $this->work();
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $stopForm = '<form method="POST" action="' . admin_urls('ai_agents', $first->id, 'stop') . '"';
        $resumeForm = '<form method="POST" action="' . admin_urls('ai_agents', $first->id, 'resume') . '"';
        // the button of each AI worker is a real form in the list (not its text), with the token
        $this->get(admin_url('ai_agents'))->assertOk()->assertSee(exmtrans('ai_guard.stop.stop_all'))
            ->assertSee($stopForm, false)->assertDontSee('&lt;form', false)->assertSee('name="_token"', false);
        $this->get(admin_urls('ai_agents', $first->id, 'edit'))->assertOk()->assertSee($stopForm, false)->assertDontSee('&lt;form', false);

        $this->post(admin_urls('ai_agents', $first->id, 'stop'), ['reason' => 'From the page'])->assertRedirect();
        $this->assertSame('From the page', $first->refresh()->stop_reason);
        $this->get(admin_url('ai_agents'))->assertOk()->assertSee($resumeForm, false)->assertSee('<span class="text-danger">', false)->assertDontSee('&lt;span', false);
        $this->get(admin_urls('ai_agents', $first->id, 'edit'))->assertOk()->assertSee('alert-danger', false)->assertSee($resumeForm, false);
        $this->post(admin_urls('ai_agents', $first->id, 'resume'))->assertRedirect();
        $this->assertFalse($first->refresh()->isStopped());

        $this->post(admin_urls('ai_agents', 'stop_all'), ['reason' => 'All'])->assertRedirect();
        AiGuard::reset();
        $this->assertSame('All', AiGuard::siteStopped()['reason'] ?? null);
        $this->get(admin_url('ai_agents'))->assertOk()->assertSee(exmtrans('ai_guard.stop.site_stopped'));
        $this->post(admin_urls('ai_agents', 'resume_all'))->assertRedirect();
        AiGuard::reset();
        $this->assertNull(AiGuard::siteStopped());

        // not by the other users (asked as ajax: the page of a refusal ends the process)
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_USER2));
        System::clearRequestSession();
        $this->assertNotSame(302, $this->post(admin_urls('ai_agents', 'stop_all'), [], ['X-Requested-With' => 'XMLHttpRequest'])->getStatusCode());
        AiGuard::reset();
        $this->assertNull(AiGuard::siteStopped());
    }
}
