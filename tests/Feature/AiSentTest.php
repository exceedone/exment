<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiSent;
use Exceedone\Exment\Services\Ai\FakeAiProvider;
use Exceedone\Exment\Services\AiAgent\AiAgentRunner;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * BYO AI, stage 2 (ISS03067): how much data was given to an AI, never the data. The calls of MCP
 * and the works of the server are counted by the day (ai_usage_days) and on each work.
 */
class AiSentTest extends ApiTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL;

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->kept = ['exment.features_locked' => config('exment.features_locked'), 'exment.ai_enable' => config('exment.ai_enable'),
            'exment.mcp_calls_per_minute' => config('exment.mcp_calls_per_minute')];
        config(['exment.features_locked' => '', 'exment.ai_enable' => true, 'exment.mcp_calls_per_minute' => 600]);
        $this->features(true, true);
        AiAgentUsers::forget();
        AiMasking::reset();
        AiProviders::reset();
        AiSent::reset();
    }

    protected function tearDown(): void
    {
        AiProviders::reset();
        $this->features(false, false);
        config($this->kept);
        parent::tearDown();
    }

    protected function features(bool $mcp, bool $agents): void
    {
        System::features([
            Features::MCP => ['enabled' => $mcp, 'role_groups' => null],
            Features::API_KEYS => ['enabled' => $mcp, 'role_groups' => null],
            AiAgents::FEATURE => ['enabled' => $agents, 'role_groups' => null],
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
        return UserApiKeys::create((int)$this->login($loginId)->base_user_id, 'ai sent test', array_merge(UserApiKeys::readOnlyScopes(), [ApiScope::AI_WORK]))[1];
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
        $this->assertFalse($result['isError'], (string)($result['content'][0]['text'] ?? ''));
        return $result;
    }

    protected function row(): CustomValue
    {
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $table = CustomTable::getEloquent(static::TABLE);
        $table->setOption('all_user_viewable_flg', '1');
        $table->setOption('all_user_editable_flg', '1');
        $table->save();
        System::clearCache();
        /** @var CustomValue $row */
        $row = $table->getValueModel()->query()->orderBy('id')->firstOrFail();
        $row->setValue('text', 'Call 03-1234-5678');
        $row->save();
        \Auth::logout();
        return $row;
    }

    /**
     * The rows of the day of a person.
     *
     * @return \Illuminate\Support\Collection<int, \stdClass>
     */
    protected function days(int $userId)
    {
        return DB::table(AiSent::TABLE)->where('user_id', $userId)->get();
    }

    public function testTheCallsOfMcp(): void
    {
        $row = $this->row();
        $user1 = (int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id;
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->tool($key, 'get_data', ['table' => static::TABLE, 'id' => $row->id]);

        $days = $this->days($user1);
        $this->assertCount(1, $days);
        $day = $days->first();
        $this->assertSame(AiSent::CHANNEL_MCP, $day->channel);
        $this->assertSame(static::TABLE, $day->table_name);
        $this->assertSame(1, intval($day->calls));
        $this->assertSame(1, intval($day->rows_sent));
        $this->assertGreaterThan(1, intval($day->values_sent));
        $this->assertGreaterThan(100, intval($day->bytes_sent));
        $this->assertGreaterThanOrEqual(1, intval($day->masked), 'the phone number');
        $this->assertSame(0, intval($day->input_tokens));

        // a second call adds to the day
        $this->tool($key, 'get_data', ['table' => static::TABLE, 'id' => $row->id]);
        $this->assertSame(2, intval($this->days($user1)->first()->calls));
        $this->assertSame(2, AiSent::totalOf(null, null, $user1)['rows_sent']);

        // a call that gives no row: counted as a call
        $this->tool($key, 'list_tables');
        $this->assertSame(3, AiSent::totalOf(null, null, $user1)['calls']);

        // counted without the AI workers too: the daily limits work for MCP alone (AiGuard::dataGuardActive)
        $this->features(true, false);
        $this->tool($key, 'get_data', ['table' => static::TABLE, 'id' => $row->id]);
        $this->assertSame(4, AiSent::totalOf(null, null, $user1)['calls']);
    }

    public function testTheWorkOfAnAiWorker(): void
    {
        $row = $this->row();
        $user1 = (int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id;
        $agent = AiAgent::query()->create(['name' => 'Counted', 'act_users' => [$user1], 'read_tables' => [static::TABLE], 'write_columns' => [static::TABLE . '.text']]);
        $run = AiAgents::request($row, intval($agent->agent_user_id));
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->tool($key, 'get_ai_task', ['task' => $run->id]);

        $run->refresh();
        $this->assertSame(1, $run->sent_rows);
        $this->assertGreaterThan(0, $run->sent_values);
        $this->assertGreaterThan(0, $run->sent_bytes);
        $day = DB::table(AiSent::TABLE)->where('user_id', $user1)->where('ai_agent_id', $agent->id)->first();
        $this->assertNotNull($day);
        $this->assertSame(AiSent::CHANNEL_TASK, $day->channel);
        $this->assertSame(1, AiSent::totalOf(null, intval($agent->id))['rows_sent']);
    }

    public function testTheServer(): void
    {
        Queue::fake();
        $row = $this->row();
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $agent = AiAgentUsers::create('AI agent (counted)');
        $run = AiAgents::request($row, intval($agent->base_user_id), $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN), ['columns' => ['text']]);
        $this->assertSame(AiAgentRun::MODE_SERVER, $run->mode);
        AiProviders::fake(new FakeAiProvider([FakeAiProvider::answer(['summary' => 'Done.', 'values' => [['column' => 'text', 'value' => 'A draft']]])]));
        AiAgentRunner::run($run->id);
        $run->refresh();
        $this->assertSame(AiAgentRun::DONE, $run->status, strval($run->reason) . ' ' . strval($run->error));
        $this->assertSame(1, $run->sent_rows);
        $this->assertGreaterThan(0, $run->sent_bytes);
        $day = DB::table(AiSent::TABLE)->where('channel', AiSent::CHANNEL_SERVER)->where('user_id', (int)$this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id)->first();
        $this->assertNotNull($day);
        $this->assertGreaterThan(0, intval($day->input_tokens));
        $this->assertGreaterThan(0, intval($day->output_tokens));
        $this->assertStringStartsWith('fake', $day->client_name);
    }
}
