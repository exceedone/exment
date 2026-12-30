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
use Exceedone\Exment\Services\AiAgent\AiAgentRunner;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;

/**
 * BYO AI, stage 2 (ISS03067): the AI allowed. The AI apps a person may connect through MCP (the
 * name an app gives of itself), the others refused or flagged; the providers and models the server
 * may call. Off by default: as before.
 */
class AiGuardAllowTest extends ApiTestBase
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
            'exment.mcp_calls_per_minute' => config('exment.mcp_calls_per_minute'), 'exment.ai_agent.model' => config('exment.ai_agent.model'),
            'exment.ai_agent.fallbacks' => config('exment.ai_agent.fallbacks')];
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
        return UserApiKeys::create((int)$this->login($loginId)->base_user_id, 'ai allow test', array_merge(UserApiKeys::readOnlyScopes(), [ApiScope::AI_WORK]))[1];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    protected function rpc(string $bearer, string $method, array $params = []): array
    {
        \Auth::forgetGuards();
        System::clearRequestSession();
        $response = $this->call('POST', exment_api_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer $bearer",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]), (string)json_encode(['jsonrpc' => '2.0', 'id' => 9, 'method' => $method, 'params' => $params]));
        $response->assertOk();
        $result = $response->json('result');
        $this->assertIsArray($result, (string)$response->getContent());
        return $result;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function tool(string $bearer, string $name, array $arguments = []): array
    {
        return $this->rpc($bearer, 'tools/call', ['name' => $name, 'arguments' => $arguments]);
    }

    protected function connect(string $bearer, string $app): void
    {
        $this->rpc($bearer, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => $app, 'version' => '1.0']]);
    }

    /**
     * @param array<int, string> $names
     */
    protected function allowApps(array $names, string $unknown): void
    {
        AiGuard::saveAllowed(true, $names, $unknown, false, [], []);
    }

    public function testTheNamesOfTheApps(): void
    {
        $this->assertTrue(AiGuard::clientListed('Anything'), 'every app while the list is not used');
        $this->allowApps(["Claude\n", ' chatgpt ', 'Claude'], AiGuard::UNKNOWN_REFUSE);
        $this->assertSame(['Claude', 'chatgpt'], AiGuard::settings()['clients']['names']);
        $this->assertTrue(AiGuard::clientListed('Claude Desktop 1.2'));
        $this->assertTrue(AiGuard::clientListed('claude-code 2.0'));
        $this->assertTrue(AiGuard::clientListed('ChatGPT'));
        $this->assertFalse(AiGuard::clientListed('My Claude'), 'the name starts with it');
        $this->assertFalse(AiGuard::clientListed(null), 'an app without a name is not in the list');
        $this->assertTrue(AiGuard::clientRefused('Other'));
        $this->assertFalse(AiGuard::clientFlagged('Other'));
        $this->allowApps(['Claude'], AiGuard::UNKNOWN_FLAG);
        $this->assertFalse(AiGuard::clientRefused('Other'));
        $this->assertTrue(AiGuard::clientFlagged('Other'));
        $this->assertFalse(AiGuard::clientFlagged('Claude'));
    }

    public function testAnAppNotInTheListIsRefused(): void
    {
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertFalse($this->tool($key, 'list_tables')['isError'], 'as before while the list is not used');

        $this->allowApps(['Claude'], AiGuard::UNKNOWN_REFUSE);
        $this->connect($key, 'Other app');
        $result = $this->tool($key, 'list_tables');
        $this->assertTrue($result['isError']);
        $this->assertSame(AiGuard::clientRefusedMessage('Other app 1.0'), $result['content'][0]['text']);

        $this->connect($key, 'Claude Desktop');
        $this->assertFalse($this->tool($key, 'list_tables')['isError']);

        // not while BYO AI is off (the MCP of the site as before)
        $this->connect($key, 'Other app');
        System::features([Features::MCP => ['enabled' => true, 'role_groups' => null], Features::API_KEYS => ['enabled' => true, 'role_groups' => null], AiAgents::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        $this->assertFalse($this->tool($key, 'list_tables')['isError']);
    }

    public function testAnAppNotInTheListIsFlagged(): void
    {
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $table = CustomTable::getEloquent(static::TABLE);
        $table->setOption('all_user_viewable_flg', '1');
        $table->setOption('all_user_editable_flg', '1');
        $table->save();
        System::clearCache();
        /** @var CustomValue $row */
        $row = $table->getValueModel()->query()->orderBy('id')->firstOrFail();
        $agent = AiAgent::query()->create(['name' => 'Flagged', 'act_users' => [(int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id],
            'read_tables' => [static::TABLE], 'write_columns' => [static::TABLE . '.text']]);
        $run = AiAgents::request($row, intval($agent->agent_user_id));
        \Auth::logout();

        $this->allowApps(['Claude'], AiGuard::UNKNOWN_FLAG);
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->connect($key, 'Other app');
        $this->assertFalse($this->tool($key, 'get_ai_task', ['task' => $run->id])['isError']);
        $run->refresh();
        $this->assertTrue($run->client_flagged);
        $this->assertSame('Other app 1.0', $run->client_name);
    }

    public function testTheModelsOfTheServer(): void
    {
        config(['exment.ai_agent.model' => 'claude-opus-5-5', 'exment.ai_agent.fallbacks' => 'claude-sonnet-5-5,claude-haiku-5-5']);
        $this->assertNull(AiGuard::serverRefusal(), 'every model while the server is not limited');
        $this->assertSame(['a', 'b'], AiGuard::allowedModels(['a', 'b']));

        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, ['anthropic'], ['claude-opus-5-5', 'claude-haiku-5-5']);
        $this->assertNull(AiGuard::serverRefusal());
        $this->assertSame(['claude-haiku-5-5'], AiGuard::allowedModels(['claude-sonnet-5-5', 'claude-haiku-5-5']));

        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, ['anthropic'], ['claude-haiku-5-5']);
        $this->assertSame(AiGuard::MODEL_NOT_ALLOWED, AiGuard::serverRefusal());
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, [], ['claude-opus-5-5']);
        $this->assertSame(AiGuard::PROVIDER_NOT_ALLOWED, AiGuard::serverRefusal());

        // a work of the server with a model not allowed goes back to a person, the AI not asked
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, ['anthropic'], ['claude-haiku-5-5']);
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $table = CustomTable::getEloquent(static::TABLE);
        $table->setOption('all_user_viewable_flg', '1');
        $table->save();
        System::clearCache();
        /** @var CustomValue $row */
        $row = $table->getValueModel()->query()->orderBy('id')->firstOrFail();
        $agent = AiAgent::query()->create(['name' => 'Server', 'read_tables' => [static::TABLE], 'write_columns' => [static::TABLE . '.text']]);
        $run = AiAgentRun::start(['source' => AiAgentRun::SOURCE_PLUGIN, 'ai_agent_id' => $agent->id, 'table_name' => static::TABLE,
            'record_id' => $row->id, 'agent_user_id' => $agent->agent_user_id, 'mode' => AiAgentRun::MODE_SERVER]);
        \Auth::logout();
        AiAgentRunner::run(intval($run->id));
        $run->refresh();
        $this->assertSame(AiAgentRun::FAILED, $run->status);
        $this->assertSame(AiGuard::MODEL_NOT_ALLOWED, $run->reason);
    }

    public function testThePage(): void
    {
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->get(admin_url('ai_guard'))->assertOk()->assertSee(exmtrans('ai_guard.allow.client_names'));
        $this->post(admin_url('ai_guard'), [
            'clients_enabled' => '1',
            'client_names' => "Claude\nChatGPT",
            'clients_unknown' => AiGuard::UNKNOWN_FLAG,
            'server_enabled' => '1',
            'server_providers' => ['anthropic', 'unknown'],
            'server_models' => ['claude-opus-5-5', 'not-a-model'],
        ])->assertRedirect();
        AiGuard::reset();
        $settings = AiGuard::settings();
        $this->assertTrue($settings['clients']['enabled']);
        $this->assertSame(['Claude', 'ChatGPT'], $settings['clients']['names']);
        $this->assertSame(AiGuard::UNKNOWN_FLAG, $settings['clients']['unknown']);
        $this->assertSame(['anthropic'], $settings['server']['providers']);
        $this->assertSame(['claude-opus-5-5'], $settings['server']['models']);
        $this->assertNull($settings['stopped'], 'the stop is kept apart');

        // not for the other users (asked as ajax: the page of a refusal ends the process)
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_USER2));
        System::clearRequestSession();
        $this->assertNotSame(200, $this->get(admin_url('ai_guard'), ['X-Requested-With' => 'XMLHttpRequest'])->getStatusCode());
    }
}
