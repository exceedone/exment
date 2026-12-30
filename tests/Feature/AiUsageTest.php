<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiGuard;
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
use Illuminate\Support\Facades\Queue;

/**
 * BYO AI, stage 2 (ISS03067): the page of the data given to AI (by day, AI worker, person, AI app,
 * table; as CSV), and the daily limits (the MCP tools that read data, and the works of the server).
 */
class AiUsageTest extends ApiTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL;

    /** @var array<string, mixed> */
    protected array $kept = [];

    /** @var mixed */
    protected $keptGuard = null;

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
        $this->keptGuard = System::ai_guard();
        AiGuard::reset();
    }

    protected function tearDown(): void
    {
        AiProviders::reset();
        System::ai_guard($this->keptGuard ?? []);
        AiGuard::reset();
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
    protected function tool(string $bearer, string $name, array $arguments = [], bool $error = false): array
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
        if (!$error) {
            $this->assertFalse($result['isError'], (string)($result['content'][0]['text'] ?? ''));
        }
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

    public function testTheDailyLimits(): void
    {
        $row = $this->row();
        $user1 = (int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id;
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertNull(AiGuard::limitReached(null, $user1), 'no limit by default');

        AiGuard::saveLimits(0, 0, 1);
        $this->tool($key, 'get_data', ['table' => static::TABLE, 'id' => $row->id]);
        $this->assertSame('user_rows', AiGuard::limitReached(null, $user1));
        $result = $this->tool($key, 'get_data', ['table' => static::TABLE, 'id' => $row->id], true);
        $this->assertTrue($result['isError']);
        // the message of the limit of the person, not of the site
        $this->assertSame(AiGuard::DAILY_LIMIT_MESSAGES['user_rows'], $result['content'][0]['text']);
        $this->assertStringNotContainsString('on this site', $result['content'][0]['text']);
        $this->assertTrue($this->tool($key, 'search_data', ['table' => static::TABLE], true)['isError'], 'search_data gives rows');
        // the tools that give no values of rows go on, and are counted
        $calls = AiSent::totalOf(null, null, $user1)['calls'];
        $this->assertFalse($this->tool($key, 'list_ai_tasks')['isError']);
        $this->assertFalse($this->tool($key, 'list_tables')['isError']);
        $this->assertSame($calls + 2, AiSent::totalOf(null, null, $user1)['calls']);
        $plan = $this->tool($key, 'plan_ai_task', ['task' => 99999999, 'values' => []], true);
        $this->assertNotContains($plan['content'][0]['text'] ?? '', AiGuard::DAILY_LIMIT_MESSAGES);
        $this->assertNull(AiGuard::limitReached(null, (int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER2)->base_user_id), 'another person');
        // counted again the next day
        $this->assertSame(0, AiSent::totalOf(Carbon::tomorrow(), null, $user1)['rows_sent']);

        // the site, in bytes
        AiGuard::saveLimits(1, 0, 0);
        $this->assertSame('site_bytes', AiGuard::limitReached(null, null));
        $this->assertSame(AiGuard::DAILY_LIMIT_MESSAGES['site_bytes'], $this->tool($key, 'get_data', ['table' => static::TABLE, 'id' => $row->id], true)['content'][0]['text']);

        // a work of the server is given back
        Queue::fake();
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $agent = AiAgentUsers::create('AI agent (limited)');
        $run = AiAgents::request($row, intval($agent->base_user_id), $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN), ['columns' => ['text']]);
        AiProviders::fake(new FakeAiProvider([FakeAiProvider::answer(['summary' => 'Done.', 'values' => []])]));
        AiAgentRunner::run($run->id);
        $run->refresh();
        $this->assertSame(AiAgentRun::FAILED, $run->status);
        $this->assertSame(AiGuard::DAILY_LIMIT_SITE, $run->reason);
        $this->assertSame(strval(exmtrans('ai_agent.run.reasons.daily_limit_site')), AiAgentRun::reasonText($run->reason));

        // the limit of a person: its own reason
        AiGuard::saveLimits(0, 0, 1);
        $this->assertSame(AiGuard::DAILY_LIMIT_USER, AiGuard::limitReason('user_rows'));
        $this->assertSame(AiGuard::DAILY_LIMIT_AGENT, AiGuard::limitReason('agent_rows'));
        $this->assertNotSame(AiAgentRun::reasonText(AiGuard::DAILY_LIMIT_SITE), AiAgentRun::reasonText(AiGuard::DAILY_LIMIT_USER));
    }

    public function testThePage(): void
    {
        $row = $this->row();
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->tool($key, 'get_data', ['table' => static::TABLE, 'id' => $row->id]);
        $tableName = strval(CustomTable::getEloquent(static::TABLE)->table_view_name);

        // the pages, with the guard of the pages (the call of MCP used the guard of the API)
        \Exment::setGuard('admin');
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::clearRequestSession();
        $this->get(admin_url('ai_usage'))->assertOk()
            ->assertSee(exmtrans('ai_usage.by_table'))
            ->assertSee($tableName)
            ->assertSee(Carbon::today()->format('Y-m-d'));
        $csv = $this->get(admin_urls_query('ai_usage', 'export.csv', ['month' => Carbon::today()->format('Y-m')]));
        $csv->assertOk();
        $this->assertStringContainsString('no-store', strval($csv->headers->get('Cache-Control')), 'not kept by a browser or a proxy');
        $text = $csv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFday,ai_worker,user_id,channel,client,table,calls,rows_sent", $text);
        $this->assertStringContainsString(',' . AiSent::CHANNEL_MCP . ',', $text);
        $this->assertStringNotContainsString('03-1234-5678', $text, 'never the data');

        // the limits on the page of the guard
        $this->get(admin_url('ai_guard'))->assertOk()->assertSee(exmtrans('ai_guard.limits.header'));
        $this->post(admin_url('ai_guard'), ['limit_site_mb' => '2', 'limit_agent_rows' => '30', 'limit_user_rows' => '-1'])->assertRedirect();
        AiGuard::reset();
        $this->assertSame(['site_bytes' => 2097152, 'agent_rows' => 30, 'user_rows' => 0], AiGuard::settings()['limits']);

        // not for the other users (asked as ajax: the page of a refusal ends the process)
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_USER2), 'admin');
        System::clearRequestSession();
        $this->assertNotSame(200, $this->get(admin_url('ai_usage'), ['X-Requested-With' => 'XMLHttpRequest'])->getStatusCode());
    }
}
