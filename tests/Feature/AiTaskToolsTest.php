<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Auth\UserApiKeyToken;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\AiTaskTools;
use Exceedone\Exment\Services\Mcp\McpGuide;
use Exceedone\Exment\Services\Mcp\McpTools;
use Exceedone\Exment\Services\Mcp\ToolError;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;

/**
 * BYO AI (ISS03067): the work of the AI workers through MCP. A person takes a work of an AI worker
 * they may act for with their key (the scope ai_work), reads what both may read in the tables of the
 * AI worker, plans (checked and kept with their confirmation, the values before masked), and the plan
 * kept is written as the AI worker after they said yes. What was masked and what was read are kept
 * on the work.
 */
class AiTaskToolsTest extends ApiTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL;
    protected const OTHER = 'custom_value_access_all';

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->kept = ['exment.features_locked' => config('exment.features_locked'), 'exment.ai_enable' => config('exment.ai_enable'),
            'exment.mcp_calls_per_minute' => config('exment.mcp_calls_per_minute')];
        config(['exment.features_locked' => '', 'exment.ai_enable' => true, 'exment.mcp_calls_per_minute' => 600]);
        $this->features(true);
        AiAgentUsers::forget();
        AiMasking::reset();
    }

    protected function tearDown(): void
    {
        $this->features(false);
        config($this->kept);
        parent::tearDown();
    }

    protected function features(bool $on, bool $write = true): void
    {
        System::features([
            Features::MCP => ['enabled' => $on, 'role_groups' => null],
            Features::API_KEYS => ['enabled' => $on, 'role_groups' => null],
            AiAgents::FEATURE => ['enabled' => $on, 'role_groups' => null],
            Features::MCP_WRITE => ['enabled' => $write, 'role_groups' => null],
        ]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function login(string $id): LoginUser
    {
        return LoginUser::findOrFail($id);
    }

    /**
     * @param array<int, string>|null $scopes
     */
    protected function key(string $loginId, ?array $scopes = null): string
    {
        $scopes = $scopes ?? array_merge(UserApiKeys::readOnlyScopes(), [ApiScope::AI_WORK]);
        return UserApiKeys::create((int)$this->login($loginId)->base_user_id, 'ai task test', $scopes)[1];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function rpc(string $bearer, string $name, array $arguments)
    {
        \Auth::forgetGuards();
        return $this->call('POST', exment_api_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer $bearer",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]), (string)json_encode(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function tool(string $bearer, string $name, array $arguments = []): array
    {
        $response = $this->rpc($bearer, $name, $arguments);
        $response->assertOk();
        $result = $response->json('result');
        $this->assertIsArray($result, (string)$response->getContent());
        return $result;
    }

    /**
     * @param array<string, mixed> $result
     * @return mixed
     */
    protected function data(array $result)
    {
        $this->assertFalse($result['isError'], (string)($result['content'][0]['text'] ?? ''));
        return $result['structuredContent']['untrusted_data'];
    }

    /**
     * @param array<string, mixed> $result
     */
    protected function error(array $result): string
    {
        $this->assertTrue($result['isError'], json_encode($result) ?: '');
        return (string)$result['content'][0]['text'];
    }

    /**
     * An AI worker user1 acts for, and its work on a row with a phone number in it.
     *
     * @return array{0: AiAgent, 1: AiAgentRun, 2: CustomValue}
     */
    protected function work(): array
    {
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $table = CustomTable::getEloquent(static::TABLE);
        $table->setOption('all_user_viewable_flg', '1');
        $table->setOption('all_user_editable_flg', '1');
        $table->save();
        // the AI worker reads with its own permissions: the other table it reads is opened to all users too
        $other = CustomTable::getEloquent(static::OTHER);
        $other->setOption('all_user_viewable_flg', '1');
        $other->save();
        System::clearCache();
        /** @var CustomValue $row */
        $row = $table->getValueModel()->query()->orderBy('id')->firstOrFail();
        $row->setValue('text', '連絡 03-1234-5678');
        $row->save();
        $agent = AiAgent::query()->create([
            'name' => 'Reply draft',
            'instruction' => 'Write a draft in text.',
            'act_users' => [(int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id],
            'read_tables' => [static::TABLE, static::OTHER],
            'write_columns' => [static::TABLE . '.text'],
            'write_comment' => true,
        ]);
        $run = AiAgents::request($row, intval($agent->agent_user_id), $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->assertSame(AiAgentRun::MODE_MCP, $run->mode);
        \Auth::logout();
        return [$agent, $run, $row];
    }

    public function testTheToolsAndTheirScope(): void
    {
        $names = McpTools::names();
        foreach (['list_ai_tasks', 'get_ai_task', 'plan_ai_task', 'submit_ai_task'] as $name) {
            $this->assertContains($name, $names);
        }
        $this->assertContains(ApiScope::AI_WORK, McpGuide::scopes(), 'a key "for MCP" does the work of the AI workers while the feature is on');

        $readOnly = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1, UserApiKeys::readOnlyScopes());
        $this->assertStringContainsString('"' . ApiScope::AI_WORK . '"', $this->error($this->tool($readOnly, 'list_ai_tasks')));

        $this->features(false);
        $this->assertNotContains('list_ai_tasks', McpTools::names(), 'none while the feature is off');
    }

    /** Who may write through MCP (the role groups of the switch) and the tables of a key count for the work too. */
    public function testTheSwitchAndTheTablesOfTheKey(): void
    {
        [, $run] = $this->work();
        $user = (int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id;
        $scopes = array_merge(UserApiKeys::readOnlyScopes(), [ApiScope::AI_WORK]);
        $limited = UserApiKeys::create($user, 'ai task test', $scopes, [static::OTHER])[1];
        $this->assertNotContains($run->id, array_column($this->data($this->tool($limited, 'list_ai_tasks'))['tasks'], 'task'));
        $this->assertStringContainsString('No such work', $this->error($this->tool($limited, 'get_ai_task', ['task' => $run->id])));

        $settings = Features::settings();
        $settings[Features::MCP_WRITE] = ['enabled' => true, 'role_groups' => [999999]];
        System::features($settings);
        System::clearRequestSession();
        Features::reset();
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->data($this->tool($key, 'get_ai_task', ['task' => $run->id]));
        foreach (['plan_ai_task', 'submit_ai_task'] as $name) {
            $this->assertStringContainsString('lets other people write', $this->error($this->tool($key, $name, ['task' => $run->id, 'values' => [], 'updated_at' => 'x'])));
        }
    }

    public function testAWorkTakenPlannedAndWritten(): void
    {
        [$agent, $run, $row] = $this->work();
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1);

        // listed for user1, not for user2
        $tasks = $this->data($this->tool($key, 'list_ai_tasks'))['tasks'];
        $this->assertContains($run->id, array_column($tasks, 'task'));
        $other = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertNotContains($run->id, array_column($this->data($this->tool($other, 'list_ai_tasks'))['tasks'], 'task'));
        $this->assertStringContainsString('No such work', $this->error($this->tool($other, 'get_ai_task', ['task' => $run->id])));

        // taken first
        $this->assertStringContainsString('Take the work first', $this->error($this->tool($key, 'plan_ai_task', ['task' => $run->id, 'values' => [], 'updated_at' => 'x'])));

        $result = $this->tool($key, 'get_ai_task', ['task' => $run->id]);
        $this->assertStringStartsWith(McpTools::INSTRUCTION_NOTE, $result['content'][0]['text']);
        $this->assertSame('Write a draft in text.', $result['structuredContent']['instruction']);
        $task = $this->data($result);
        $this->assertSame('連絡 ' . AiMasking::MASK, $task['row']['values']['text'], 'masked');
        $this->assertSame(['text'], array_column($task['columns_you_may_write'], 'column'));
        $this->assertSame([static::TABLE, static::OTHER], $task['tables_you_may_read']);
        $run->refresh();
        $this->assertSame((int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id, $run->claimed_by);
        $this->assertStringContainsString('phone:', strval($run->masked), 'what was masked is kept on the work');
        // another person does not take it meanwhile
        $agent->act_users = array_merge((array)$agent->act_users, [(int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER2)->base_user_id]);
        $agent->save();
        $this->assertStringContainsString('Another person works on it', $this->error($this->tool($other, 'get_ai_task', ['task' => $run->id])));

        // reading for the work: its tables only; what was read is kept
        /** @var CustomValue $read */
        $read = CustomTable::getEloquent(static::OTHER)->getValueModel()->newQueryWithoutScopes()->orderBy('id')->firstOrFail();
        $this->data($this->tool($key, 'get_data', ['table' => static::OTHER, 'id' => $read->id, 'task' => $run->id]));
        $this->assertTrue($run->refresh()->hasRead(static::OTHER, intval($read->id)));
        $this->assertStringContainsString('does not read the table', $this->error($this->tool($key, 'search_data', ['table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'task' => $run->id])));

        // a reference to a row not read
        $this->assertStringContainsString('references[0]', $this->error($this->tool($key, 'plan_ai_task', [
            'task' => $run->id, 'values' => [['column' => 'text', 'value' => 'x']], 'updated_at' => $task['row']['updated_at'],
            'references' => [['table' => static::OTHER, 'id' => 99999999]],
        ])));

        $planned = $this->data($this->tool($key, 'plan_ai_task', [
            'task' => $run->id,
            'values' => [['column' => 'text', 'value' => 'A draft of the reply']],
            'comment' => 'Check the date.',
            'references' => [['table' => static::OTHER, 'id' => $read->id]],
            'updated_at' => $task['row']['updated_at'],
        ]));
        $this->assertSame('連絡 ' . AiMasking::MASK, $planned['plan']['values'][0]['before'], 'the value before is masked too');
        $this->assertSame('A draft of the reply', $planned['plan']['values'][0]['after']);

        $this->assertStringContainsString('The confirmation is not', $this->error($this->tool($key, 'submit_ai_task', ['task' => $run->id, 'confirmation' => 'wrong'])));

        // "Writing through MCP" off: the work is read still, and nothing is written (the plan made before neither)
        $this->features(true, false);
        foreach (['plan_ai_task', 'submit_ai_task'] as $name) {
            $this->assertNotContains($name, McpTools::names());
            $arguments = ['task' => $run->id, 'confirmation' => $planned['confirmation']];
            $this->assertSame('Unknown tool.', $this->rpc($key, $name, $arguments)->json('error.message'));
            // refused by the tool itself too, not only left out of the list
            $user = $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
            $user->withAccessToken(new UserApiKeyToken(UserApiKeys::create((int)$user->base_user_id, 'ai task test', [ApiScope::AI_WORK])[0]));
            try {
                (new AiTaskTools($user))->call($name, $arguments);
                $this->fail($name);
            } catch (ToolError $e) {
                $this->assertStringContainsString('Writing through MCP is not used', $e->getMessage());
            }
        }
        $this->assertContains('get_ai_task', McpTools::names());
        $this->data($this->tool($key, 'list_ai_tasks'));
        $this->assertSame(AiAgentRun::PENDING, $run->refresh()->status);
        $this->features(true);

        $written = $this->data($this->tool($key, 'submit_ai_task', ['task' => $run->id, 'confirmation' => $planned['confirmation']]));
        $this->assertSame(['text'], $written['written']);
        $this->assertTrue($written['comment']);

        /** @var CustomValue $saved */
        $saved = CustomTable::getEloquent(static::TABLE)->getValueModel()->newQueryWithoutScopes()->where('id', $row->id)->firstOrFail();
        $this->assertSame('A draft of the reply', $saved->getValue('text'));
        // written as the AI worker (not the person whose key called MCP): the row and its revision
        $this->assertSame(intval($agent->agent_user_id), intval($saved->updated_user_id));
        $revision = $saved->revisionHistory()->orderByDesc('id')->first();
        $this->assertNotNull($revision);
        $this->assertSame(intval($agent->agent_user_id), intval($revision->getAttribute('create_user_id')));
        $run->refresh();
        $this->assertSame(AiAgentRun::DONE, $run->status);
        $this->assertNotNull($run->comment_id);
        // finished: not listed, not taken again
        $this->assertNotContains($run->id, array_column($this->data($this->tool($key, 'list_ai_tasks'))['tasks'], 'task'));
        $this->assertStringContainsString('finished', $this->error($this->tool($key, 'get_ai_task', ['task' => $run->id])));
    }
}
