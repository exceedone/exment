<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\McpController;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\McpTools;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Making a table from MCP (ISS02962): plan_table and create_table only while the feature is on;
 * the plan first, the table only with its confirmation; a new table only; a system administrator
 * with the scope table_write; kept in the operation log. The table is made outside a
 * transaction: the test takes it away.
 */
class McpBuildTest extends FeatureTestBase
{
    protected const TABLE = 'mcp_build_test';

    /** @var mixed the features of the site before the test (put back: no transaction) */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Features::reset();
        config(['exment.features_locked' => '', 'exment.mcp_calls_per_minute' => 60]);
        $this->features = System::features();
        $this->setFeatures(true);
        foreach ([TestDefine::TESTDATA_USER_LOGINID_ADMIN, TestDefine::TESTDATA_USER_LOGINID_USER1] as $id) {
            RateLimiter::clear(McpController::limiterKey((int) $id));
        }
        $this->dropTable();
    }

    protected function tearDown(): void
    {
        // not in a transaction (the table is made): the keys of the test are taken away too
        \Exceedone\Exment\Model\UserApiKey::query()->where('name', 'mcp build test')->delete();
        $this->dropTable();
        System::features($this->features);
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function dropTable(): void
    {
        CustomTable::query()->where('table_name', static::TABLE)->get()->each(fn ($table) => $table->delete());
        System::clearCache();
    }

    protected function setFeatures(bool $build): void
    {
        System::features([
            Features::MCP => ['enabled' => true, 'role_groups' => null],
            Features::API_KEYS => ['enabled' => true, 'role_groups' => null],
            Features::MCP_BUILD => ['enabled' => $build, 'role_groups' => null],
        ]);
        System::clearRequestSession();
        Features::reset();
    }

    /** @param array<int, string> $scopes */
    protected function key(string $loginId, array $scopes): string
    {
        $base = (int) LoginUser::findOrFail($loginId)->base_user_id;
        return UserApiKeys::create($base, 'mcp build test', $scopes)[1];
    }

    /**
     * @param mixed $message
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function mcp(string $bearer, $message): \Illuminate\Testing\TestResponse
    {
        \Auth::forgetGuards();
        return $this->call('POST', admin_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer $bearer",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]), (string) json_encode($message));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function tool(string $bearer, string $name, array $arguments = []): array
    {
        $response = $this->mcp($bearer, ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]);
        $response->assertOk();
        return $response->json('result');
    }

    /**
     * @param array<string, mixed> $result
     * @return mixed
     */
    protected function data(array $result)
    {
        $this->assertFalse($result['isError'], (string) ($result['content'][0]['text'] ?? ''));
        $json = json_decode(substr((string) $result['content'][0]['text'], strlen(McpTools::DATA_NOTE)), true);
        return $json['untrusted_data'];
    }

    /** @return array<string, mixed> */
    protected function request(): array
    {
        return [
            'table' => static::TABLE,
            'label' => 'Equipment loans',
            'description' => 'made by a test',
            'columns' => [
                ['name' => 'item', 'label' => 'Item', 'type' => 'text', 'required' => true],
                ['name' => 'due', 'label' => 'Due', 'type' => 'date'],
                ['name' => 'state', 'label' => 'State', 'type' => 'select', 'choices' => ['lent', 'returned']],
            ],
        ];
    }

    public function testTheToolsOnlyWhileTheFeatureIsOn(): void
    {
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]);
        $names = array_column($this->mcp($key, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools'), 'name');
        $this->assertContains('plan_table', $names);
        $this->assertContains('create_table', $names);

        $this->setFeatures(false);
        $names = array_column($this->mcp($key, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools'), 'name');
        $this->assertNotContains('plan_table', $names);
        $this->assertNotContains('create_table', $names);
    }

    public function testThePlanThenTheTable(): void
    {
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]);
        $planned = $this->data($this->tool($key, 'plan_table', $this->request()));
        $this->assertSame(static::TABLE, $planned['plan']['table']);
        $this->assertSame(['item', 'due', 'state'], array_column($planned['plan']['columns'], 'name'));
        $this->assertNull(CustomTable::getEloquent(static::TABLE), 'the plan makes nothing');

        // without the confirmation of the plan, or with another request: nothing made
        $wrong = $this->tool($key, 'create_table', $this->request() + ['confirmation' => 'made-up']);
        $this->assertTrue($wrong['isError']);
        $other = $this->request();
        $other['columns'][] = ['name' => 'extra', 'type' => 'text'];
        $this->assertTrue($this->tool($key, 'create_table', $other + ['confirmation' => $planned['confirmation']])['isError'], 'not the request of the plan');
        $this->assertNull(CustomTable::getEloquent(static::TABLE));

        $made = $this->data($this->tool($key, 'create_table', $this->request() + ['confirmation' => $planned['confirmation']]));
        $this->assertSame(static::TABLE, $made['made']['table']);
        System::clearCache();
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertInstanceOf(CustomTable::class, $table);
        $this->assertSame('Equipment loans', $table->table_view_name);
        $state = CustomColumn::getEloquent('state', $table);
        $this->assertInstanceOf(CustomColumn::class, $state);
        $this->assertSame('select', $state->column_type);
        $this->assertTrue(boolval(CustomColumn::getEloquent('item', $table)->getOption('required')));
        $this->assertTrue(\Schema::hasTable(getDBTableName($table)));
        $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'mcp/create_table')->exists(), 'kept in the operation log');

        // a table that is there is not made again, nor changed
        $again = $this->tool($key, 'plan_table', $this->request());
        $this->assertTrue($again['isError']);
        $this->assertStringContainsString('there already', (string) $again['content'][0]['text']);
    }

    /** Make the table of the test with the tools; the key of the administrator. */
    protected function madeTable(): string
    {
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]);
        $planned = $this->data($this->tool($key, 'plan_table', $this->request()));
        $this->data($this->tool($key, 'create_table', $this->request() + ['confirmation' => $planned['confirmation']]));
        System::clearCache();
        return $key;
    }

    public function testColumnsAddedFromThePlan(): void
    {
        $key = $this->madeTable();
        $request = ['table' => static::TABLE, 'columns' => [
            ['name' => 'note', 'label' => 'Note', 'type' => 'textarea'],
            ['name' => 'grade', 'label' => 'Grade', 'type' => 'select_valtext', 'choices' => ['good', 'bad']],
        ]];
        $planned = $this->data($this->tool($key, 'plan_columns', $request));
        $this->assertSame(['note', 'grade'], array_column($planned['plan']['columns'], 'name'));
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertNull(CustomColumn::getEloquent('note', $table), 'the plan adds nothing');

        // the confirmation of another tool, of another request, or made up: nothing added
        $tablePlan = $this->data($this->tool($key, 'plan_table', ['table' => 'mcp_build_other'] + $this->request()));
        $this->assertTrue($this->tool($key, 'add_columns', $request + ['confirmation' => $tablePlan['confirmation']])['isError']);
        $this->assertTrue($this->tool($key, 'add_columns', $request + ['confirmation' => 'made-up'])['isError']);
        $other = $request;
        $other['columns'][0]['type'] = 'text';
        $this->assertTrue($this->tool($key, 'add_columns', $other + ['confirmation' => $planned['confirmation']])['isError']);
        System::clearCache();
        $this->assertNull(CustomColumn::getEloquent('note', CustomTable::getEloquent(static::TABLE)));

        $added = $this->data($this->tool($key, 'add_columns', $request + ['confirmation' => $planned['confirmation']]));
        $this->assertSame(['note', 'grade'], $added['added']['columns']);
        System::clearCache();
        $table = CustomTable::getEloquent(static::TABLE);
        $note = CustomColumn::getEloquent('note', $table);
        $this->assertInstanceOf(CustomColumn::class, $note);
        $this->assertSame('textarea', $note->column_type);
        $grade = CustomColumn::getEloquent('grade', $table);
        $this->assertSame("1,good\n2,bad", $grade->getOption('select_item_valtext'));
        // in the default form and the default view
        $form = \Exceedone\Exment\Model\CustomForm::getDefault($table);
        $formTargets = \DB::table('custom_form_columns')->whereIn('custom_form_block_id', $form->custom_form_blocks()->pluck('id'))->where('form_column_type', \Exceedone\Exment\Enums\FormColumnType::COLUMN)->pluck('form_column_target_id')->map(fn ($v) => intval($v))->all();
        $this->assertContains(intval($note->id), $formTargets);
        $view = \Exceedone\Exment\Model\CustomView::getDefault($table, false);
        $this->assertContains(intval($grade->id), \DB::table('custom_view_columns')->where('custom_view_id', $view->id)->pluck('view_column_target_id')->map(fn ($v) => intval($v))->all());
        // the earlier columns are as they were
        $this->assertSame('text', CustomColumn::getEloquent('item', $table)->column_type);
        $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'mcp/add_columns')->exists(), 'kept in the operation log');

        // the same confirmation again: the columns are there, refused
        $again = $this->tool($key, 'add_columns', $request + ['confirmation' => $planned['confirmation']]);
        $this->assertTrue($again['isError']);
        $this->assertStringContainsString('already', (string) $again['content'][0]['text']);
    }

    public function testColumnsAreNotAddedToTheTablesOfTheSystem(): void
    {
        $key = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]);
        $denied = $this->tool($key, 'plan_columns', ['table' => 'user', 'columns' => [['name' => 'mcp_x', 'type' => 'text']]]);
        $this->assertTrue($denied['isError']);
        $this->assertStringContainsString('the tables of the system', (string) $denied['content'][0]['text']);
        $this->assertTrue($this->tool($key, 'plan_columns', ['table' => 'no_such_table', 'columns' => [['name' => 'x', 'type' => 'text']]])['isError']);
        $this->assertNull(CustomColumn::getEloquent('mcp_x', CustomTable::getEloquent('user')));
    }

    public function testOnlyASystemAdministratorWithTheScope(): void
    {
        $noScope = $this->key(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [ApiScope::TABLE_READ]);
        $denied = $this->tool($noScope, 'plan_table', $this->request());
        $this->assertTrue($denied['isError']);
        $this->assertStringContainsString('"' . ApiScope::TABLE_WRITE . '"', (string) $denied['content'][0]['text']);

        $user = $this->key(TestDefine::TESTDATA_USER_LOGINID_USER1, [ApiScope::TABLE_READ, ApiScope::TABLE_WRITE]);
        $denied = $this->tool($user, 'plan_table', $this->request());
        $this->assertTrue($denied['isError']);
        $this->assertStringContainsString('system administrator', (string) $denied['content'][0]['text']);

        $this->assertTrue($this->tool($user, 'create_table', $this->request() + ['confirmation' => 'x'])['isError']);
        $this->assertTrue($this->tool($user, 'plan_columns', ['table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'columns' => [['name' => 'mcp_x', 'type' => 'text']]])['isError']);
        $this->assertNull(CustomTable::getEloquent(static::TABLE));
    }
}
