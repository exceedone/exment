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
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\McpTools;
use Exceedone\Exment\Services\Mcp\McpWriting;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A key limited to some tables keeps to them through MCP, as through the API (UserApiKeys::allowsRoute): the work of
 * the AI workers (ai_work) of a row of another table is not there for it (not listed, not taken, not planned, not
 * written), and every tool registered is checked by its tables (McpTools::KEY_TABLES): a new tool that is not listed
 * there makes this test fail.
 */
class AiKeyTablesTest extends ApiTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    /** the table of the work */
    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL;
    /** the table the key is limited to */
    protected const OTHER = 'custom_value_access_all';

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->kept = ['exment.features_locked' => config('exment.features_locked'), 'exment.ai_enable' => config('exment.ai_enable'),
            'exment.mcp_calls_per_minute' => config('exment.mcp_calls_per_minute')];
        config(['exment.features_locked' => '', 'exment.ai_enable' => true, 'exment.mcp_calls_per_minute' => 6000]);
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

    protected function features(bool $on): void
    {
        System::features([
            Features::MCP => ['enabled' => $on, 'role_groups' => null],
            Features::MCP_BUILD => ['enabled' => $on, 'role_groups' => null],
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

    /**
     * @param array<int, string>|null $tables
     */
    protected function key(string $loginId, ?array $tables): string
    {
        $scopes = [ApiScope::ME, ApiScope::TABLE_READ, ApiScope::TABLE_WRITE, ApiScope::VIEW_READ, ApiScope::VALUE_READ, ApiScope::VALUE_WRITE,
            ApiScope::WORKFLOW_READ, ApiScope::NOTIFY_READ, ApiScope::USER_ORG_READ, ApiScope::ROLE_GROUP_READ, ApiScope::AI_WORK];
        return UserApiKeys::create((int)$this->login($loginId)->base_user_id, 'key tables test', $scopes, $tables)[1];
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
        ]), (string)json_encode(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]));
        $response->assertOk();
        $result = $response->json('result');
        $this->assertIsArray($result, "$name: " . (string)$response->getContent());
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
    protected function error(array $result, string $name = ''): string
    {
        $this->assertTrue($result['isError'], "$name: " . (json_encode($result) ?: ''));
        return (string)$result['content'][0]['text'];
    }

    /**
     * An AI worker the administrator and user1 act for, and its work on a row of TABLE.
     *
     * @return array{0: AiAgent, 1: AiAgentRun, 2: CustomValue}
     */
    protected function work(): array
    {
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        foreach ([static::TABLE, static::OTHER] as $name) {
            $table = CustomTable::getEloquent($name);
            $table->setOption('all_user_viewable_flg', '1');
            $table->setOption('all_user_editable_flg', '1');
            $table->save();
        }
        System::clearCache();
        /** @var CustomValue $row */
        $row = CustomTable::getEloquent(static::TABLE)->getValueModel()->query()->orderBy('id')->firstOrFail();
        $agent = AiAgent::query()->create([
            'name' => 'Key tables',
            'instruction' => 'Write a draft in text.',
            'act_users' => [(int)$this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id, (int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id],
            'read_tables' => [static::TABLE, static::OTHER],
            'write_columns' => [static::TABLE . '.text'],
            'write_comment' => true,
        ]);
        $run = AiAgents::request($row, intval($agent->agent_user_id), $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        \Auth::logout();
        return [$agent, $run, $row];
    }

    /**
     * The work of a row of a table that is not one of the key: not listed, not taken, not planned, not written, its
     * table not read with "task". A key with that table does it (the same work).
     */
    public function testAKeyLimitedToAnotherTableDoesNotDoTheWork(): void
    {
        [, $run, $row] = $this->work();
        $limited = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1, [static::OTHER]);

        $this->assertNotContains($run->id, array_column($this->data($this->tool($limited, 'list_ai_tasks'))['tasks'], 'task'), 'not listed');
        $this->assertStringContainsString('No such work', $this->error($this->tool($limited, 'get_ai_task', ['task' => $run->id])));
        $this->assertStringContainsString('No such work', $this->error($this->tool($limited, 'read_ai_task_attachments', ['task' => $run->id])));
        $this->assertStringContainsString('No such work', $this->error($this->tool($limited, 'plan_ai_task', ['task' => $run->id, 'values' => [['column' => 'text', 'value' => 'x']], 'updated_at' => 'x'])));
        $this->assertStringContainsString('No such work', $this->error($this->tool($limited, 'submit_ai_task', ['task' => $run->id, 'confirmation' => 'x'])));
        $this->assertStringContainsString('No such table', $this->error($this->tool($limited, 'search_data', ['table' => static::TABLE, 'task' => $run->id])));

        // a key of the table of the work takes it; written by the work only with such a key
        $full = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1, [static::TABLE, static::OTHER]);
        $task = $this->data($this->tool($full, 'get_ai_task', ['task' => $run->id]));
        $this->assertSame([static::TABLE, static::OTHER], $task['tables_you_may_read']);
        $planned = $this->data($this->tool($full, 'plan_ai_task', [
            'task' => $run->id, 'values' => [['column' => 'text', 'value' => 'Planned with the full key']], 'updated_at' => $task['row']['updated_at'],
        ]));
        // the plan kept is not written with the limited key (it does not reach the work at all)
        $this->assertStringContainsString('No such work', $this->error($this->tool($limited, 'submit_ai_task', ['task' => $run->id, 'confirmation' => $planned['confirmation']])));
        /** @var CustomValue $saved */
        $saved = CustomTable::getEloquent(static::TABLE)->getValueModel()->newQueryWithoutScopes()->where('id', $row->id)->firstOrFail();
        $this->assertNotSame('Planned with the full key', $saved->getValue('text'), 'nothing written through the limited key');

        // a key with only the table of the work: the tables it may read are only its own
        $only = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1, [static::TABLE]);
        $this->assertSame([static::TABLE], $this->data($this->tool($only, 'get_ai_task', ['task' => $run->id]))['tables_you_may_read']);
    }

    /**
     * Every tool registered, called with a key of the administrator limited to OTHER: nothing of TABLE, nothing
     * outside the tables of the key. Each tool must be listed in McpTools::KEY_TABLES.
     */
    public function testEveryToolKeepsToTheTablesOfAKey(): void
    {
        [, $run] = $this->work();
        $limited = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [static::OTHER]);
        $names = McpTools::names();
        $sorted = $names;
        sort($sorted);
        $listed = array_keys(McpTools::KEY_TABLES);
        sort($listed);
        $this->assertSame($listed, $sorted, 'every tool registered (all the features on), and only those, are in McpTools::KEY_TABLES');
        $checked = [];
        foreach ($names as $name) {
            $this->assertArrayHasKey($name, McpTools::KEY_TABLES, "the tool $name says how it keeps to the tables of a key (McpTools::KEY_TABLES)");
            $kind = McpTools::KEY_TABLES[$name];
            switch ($kind) {
                case 'filtered':
                    $listed = $this->data($this->tool($limited, $name));
                    $tables = array_column(is_array($listed['tables'] ?? null) ? $listed['tables'] : (array)$listed, 'table');
                    $this->assertNotContains(static::TABLE, $tables, $name);
                    $this->assertContains(static::OTHER, $tables, $name);
                    break;
                case 'table':
                    $args = ['table' => static::TABLE, 'id' => 1, 'parent' => static::TABLE, 'child' => static::OTHER,
                        'rows' => [['values' => []]], 'columns' => [], 'name' => 'x', 'steps' => [], 'trigger' => 'created', 'targets' => [], 'channels' => [], 'confirmation' => 'x'];
                    if (in_array($name, McpWriting::TOOLS, true)) {
                        // these refuse an argument they do not have before anything else
                        $schema = array_column(McpTools::definitions(), 'inputSchema', 'name')[$name];
                        $args = array_intersect_key(['column' => 'text', 'updated_at' => 'x', 'values' => ['text' => 'x']] + $args, $schema['properties']);
                    }
                    $this->assertStringContainsString('No such table', $this->error($this->tool($limited, $name, $args), $name), $name);
                    break;
                case 'task':
                    if ($name === 'list_ai_tasks') {
                        $this->assertNotContains($run->id, array_column($this->data($this->tool($limited, $name))['tasks'], 'task'), $name);
                        break;
                    }
                    $this->assertStringContainsString('No such work', $this->error($this->tool($limited, $name, ['task' => $run->id, 'values' => [], 'updated_at' => 'x', 'confirmation' => 'x']), $name), $name);
                    break;
                case 'members':
                case 'no_table':
                    $args = ['table' => static::OTHER, 'organization_id' => 1, 'user_id' => 1, 'role_group_id' => 1, 'name' => 'x', 'steps' => [], 'trigger' => 'created', 'targets' => [], 'channels' => [], 'columns' => [], 'confirmation' => 'x'];
                    $this->assertStringContainsString('limited to some tables', $this->error($this->tool($limited, $name, $args), $name), $name);
                    break;
                default:
                    $this->fail("unknown kind $kind of $name");
            }
            $checked[] = $name;
        }
        $this->assertSame($names, $checked);

        // a table outside the key in a second argument: the child of a relation, the target of a reference column
        $this->assertStringContainsString('No such table', $this->error($this->tool($limited, 'plan_relation', ['parent' => static::OTHER, 'child' => static::TABLE, 'relation_type' => 'one_to_many']), 'plan_relation child'));
        $this->assertStringContainsString('No such table', $this->error($this->tool($limited, 'plan_columns', ['table' => static::OTHER,
            'columns' => [['name' => 'ref_outside', 'label' => 'ref outside', 'type' => 'select_table', 'target' => static::TABLE]]]), 'plan_columns target'));

        // the members with a key that has the users and the organizations
        $members = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [static::OTHER, 'user', 'organization']);
        $result = $this->tool($members, 'list_role_groups');
        // past the tables of the key (the feature and the permission of the members are checked after it)
        $this->assertStringNotContainsString('limited to some tables', strval($result['content'][0]['text'] ?? ''), 'a key with the users and the organizations');
    }
}
