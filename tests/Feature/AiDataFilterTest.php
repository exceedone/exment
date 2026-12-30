<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\AiAgent\AiAgentException;
use Exceedone\Exment\Services\AiAgent\AiAgentRunner;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\McpTools;
use Exceedone\Exment\Services\Mcp\RowBuilder;
use Exceedone\Exment\Services\Mcp\ToolError;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Queue;

/**
 * BYO AI (ISS03067): the columns "Not given to AI" and the tables closed to AI, through the
 * one filter (AiDataFilter) of the tools of MCP and of the AI agents.
 */
class AiDataFilterTest extends ApiTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    protected const TABLE = 'custom_value_access_all';
    protected const COLUMN = 'index_text';

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->kept = ['exment.features_locked' => config('exment.features_locked'), 'exment.ai_enable' => config('exment.ai_enable'),
            'exment.mcp_max_rows' => config('exment.mcp_max_rows'), 'exment.mcp_calls_per_minute' => config('exment.mcp_calls_per_minute')];
        config(['exment.features_locked' => '', 'exment.ai_enable' => true, 'exment.mcp_max_rows' => 50, 'exment.mcp_calls_per_minute' => 600]);
        $this->setFeatures([
            Features::MCP => ['enabled' => true, 'role_groups' => null],
            Features::API_KEYS => ['enabled' => true, 'role_groups' => null],
        ]);
    }

    protected function tearDown(): void
    {
        $this->setFeatures([Features::MCP => ['enabled' => false], Features::API_KEYS => ['enabled' => false], AiAgents::FEATURE => ['enabled' => false]]);
        config($this->kept);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $settings
     */
    protected function setFeatures(array $settings): void
    {
        System::features($settings);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function admin(): LoginUser
    {
        return LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    protected function key(): string
    {
        return UserApiKeys::create((int)$this->admin()->base_user_id, 'ai filter test', UserApiKeys::readOnlyScopes())[1];
    }

    protected function exclude(string $table, string $column): void
    {
        $model = CustomColumn::getEloquent($column, $table);
        $this->assertNotNull($model, "$table.$column");
        $model->setOption(AiDataFilter::COLUMN_OPTION, '1');
        $model->save();
        System::clearCache();
        System::clearRequestSession();
    }

    protected function hide(string $table): void
    {
        $model = CustomTable::getEloquent($table);
        $model->setOption(AiDataFilter::TABLE_OPTION, AiDataFilter::ACCESS_NONE);
        $model->save();
        System::clearCache();
        System::clearRequestSession();
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed> the result of tools/call
     */
    protected function tool(string $bearer, string $name, array $arguments = []): array
    {
        \Auth::forgetGuards();
        $response = $this->call('POST', exment_api_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer $bearer",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]), (string)json_encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]));
        $response->assertOk();
        return $response->json('result');
    }

    /**
     * @param array<string, mixed> $result
     * @return mixed
     */
    protected function data(array $result)
    {
        $this->assertFalse($result['isError'], (string)($result['content'][0]['text'] ?? ''));
        $json = json_decode(substr((string)$result['content'][0]['text'], strlen(McpTools::DATA_NOTE)), true);
        $this->assertIsArray($json);
        return $json['untrusted_data'];
    }

    protected function rowWithText(): CustomValue
    {
        $this->be($this->admin());
        System::clearRequestSession();
        /** @var CustomValue $row */
        $row = CustomTable::getEloquent(static::TABLE)->getValueModel()->query()
            ->whereNotNull(ValueKey::of(static::TABLE, static::COLUMN))->orderBy('id')->firstOrFail();
        return $row;
    }

    public function testAColumnNotGivenToAiIsLeftOutOfMcp(): void
    {
        $key = $this->key();
        $row = $this->rowWithText();
        $text = strval($row->getValue(static::COLUMN));
        $this->assertNotSame('', $text);

        // before: the column is there and found by words
        $this->assertContains(static::COLUMN, array_column($this->data($this->tool($key, 'get_table', ['table' => static::TABLE]))['columns'], 'column'));
        $this->assertArrayHasKey(static::COLUMN, $this->data($this->tool($key, 'get_data', ['table' => static::TABLE, 'id' => $row->id]))['value']);
        $this->assertGreaterThan(0, $this->data($this->tool($key, 'search_data', ['table' => static::TABLE, 'q' => $text]))['count']);

        $this->exclude(static::TABLE, static::COLUMN);

        $this->assertNotContains(static::COLUMN, array_column($this->data($this->tool($key, 'get_table', ['table' => static::TABLE]))['columns'], 'column'));
        $one = $this->data($this->tool($key, 'get_data', ['table' => static::TABLE, 'id' => $row->id]));
        $this->assertArrayNotHasKey(static::COLUMN, $one['value']);
        $found = $this->data($this->tool($key, 'search_data', ['table' => static::TABLE, 'limit' => 50]));
        foreach ($found['rows'] as $listed) {
            $this->assertArrayNotHasKey(static::COLUMN, $listed['value']);
        }
        // a search by its words does not look into it (it would tell what it holds)
        $searched = AiDataFilter::searchColumns(CustomTable::getEloquent(static::TABLE))->map(fn ($column) => $column->column_name)->all();
        $this->assertNotContains(static::COLUMN, $searched);
        if (count($searched) === 0) {
            $this->assertSame(0, $this->data($this->tool($key, 'search_data', ['table' => static::TABLE, 'q' => $text]))['count']);
        }
    }

    public function testATableHiddenFromAiIsAsATableThatIsNotThere(): void
    {
        $key = $this->key();
        $row = $this->rowWithText();
        $this->assertContains(static::TABLE, array_column($this->data($this->tool($key, 'list_tables')), 'table'));

        $this->hide(static::TABLE);

        $this->assertNotContains(static::TABLE, array_column($this->data($this->tool($key, 'list_tables')), 'table'));
        foreach ([
            ['get_table', ['table' => static::TABLE]],
            ['search_data', ['table' => static::TABLE]],
            ['get_data', ['table' => static::TABLE, 'id' => $row->id]],
            ['list_attachments', ['table' => static::TABLE, 'id' => $row->id]],
            ['get_workflow_status', ['table' => static::TABLE, 'id' => $row->id]],
        ] as [$name, $args]) {
            $result = $this->tool($key, $name, $args);
            $this->assertTrue($result['isError'], $name);
            $this->assertStringContainsString('No such table, or no permission', $result['content'][0]['text'], $name);
        }
        // the same answer as a table that is not there
        $this->assertSame(
            $this->tool($key, 'get_table', ['table' => 'not_a_table'])['content'][0]['text'],
            $this->tool($key, 'get_table', ['table' => static::TABLE])['content'][0]['text']
        );
    }

    public function testTheLabelLeavesOutTheColumnsNotGivenToAi(): void
    {
        $row = $this->rowWithText();
        $this->be($this->admin());
        $this->assertSame(strval($row->getLabel()), AiDataFilter::label($row), 'nothing left out: the label of the site');

        // every column left out: only the id is left
        foreach (CustomTable::getEloquent(static::TABLE)->custom_columns_cache as $column) {
            $this->exclude(static::TABLE, strval($column->column_name));
        }
        $fresh = CustomTable::getEloquent(static::TABLE)->getValueModel($row->id);
        $this->assertInstanceOf(CustomValue::class, $fresh);
        $this->assertSame('#' . $fresh->id, AiDataFilter::label($fresh));
        $names = CustomTable::getEloquent(static::TABLE)->custom_columns_cache->map(fn ($column) => strval($column->column_name))->all();
        $this->assertSame([], array_values(array_intersect(array_keys(AiDataFilter::values($fresh->value, $fresh->custom_table)), $names)));
    }

    public function testTheAiAgentsAreGivenTheFilteredRow(): void
    {
        Queue::fake();
        $this->setFeatures([AiAgents::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        AiAgentUsers::forget();
        $this->be($this->admin());
        $row = $this->rowWithText();
        $text = strval($row->getValue(static::COLUMN));

        $this->assertStringContainsString(json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '', AiAgentRunner::data($row));
        $this->exclude(static::TABLE, static::COLUMN);
        $fresh = CustomTable::getEloquent(static::TABLE)->getValueModel($row->id);
        $data = AiAgentRunner::data($fresh);
        $this->assertStringNotContainsString('"' . static::COLUMN . '"', $data);

        // a table closed to AI: an AI agent is not asked
        $agent = AiAgentUsers::create('AI agent (filter test)');
        $this->hide(static::TABLE);
        try {
            AiAgents::request($fresh, intval($agent->base_user_id), $this->admin());
            $this->fail('asked on a hidden table');
        } catch (AiAgentException $e) {
            $this->assertSame(AiAgentException::TABLE_HIDDEN, $e->reason);
        }
    }

    public function testAnAiCannotAddRowsToAColumnNotGivenToIt(): void
    {
        $this->be($this->admin());
        $table = CustomTable::getEloquent(static::TABLE);
        $this->exclude(static::TABLE, static::COLUMN);
        try {
            RowBuilder::plan($table, ['rows' => [['values' => [static::COLUMN => 'x']]]], $this->admin());
            $this->fail('a column not given to AI was planned');
        } catch (ToolError $e) {
            $this->assertStringContainsString('has no column "' . static::COLUMN . '"', $e->getMessage());
        }
    }

    public function testTheSettingsAreShownWhileAFeatureGivesDataToAi(): void
    {
        $this->be($this->admin());
        $column = CustomColumn::getEloquent(static::COLUMN, static::TABLE);
        $table = CustomTable::getEloquent(static::TABLE);
        $columnPage = fn () => (string)$this->get(admin_urls('column', static::TABLE, $column->id, 'edit'))->assertOk()->getContent();
        $tablePage = fn () => (string)$this->get(admin_urls('table', $table->id, 'edit'))->assertOk()->getContent();

        $this->assertTrue(AiDataFilter::settingShown());
        $this->assertStringContainsString(AiDataFilter::COLUMN_OPTION, $columnPage());
        $this->assertStringContainsString(AiDataFilter::TABLE_OPTION, $tablePage());

        $this->setFeatures([Features::MCP => ['enabled' => false], AiAgents::FEATURE => ['enabled' => false]]);
        // off: not shown (the pages ask settingShown(); a setting made is shown, see below)
        $this->assertFalse(AiDataFilter::settingShown());
    }

    public function testASettingMadeIsShownWhileTheFeaturesAreOff(): void
    {
        $this->setFeatures([Features::MCP => ['enabled' => false], AiAgents::FEATURE => ['enabled' => false]]);
        $this->exclude(static::TABLE, static::COLUMN);
        $this->be($this->admin());
        $column = CustomColumn::getEloquent(static::COLUMN, static::TABLE);
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertFalse(AiDataFilter::settingShown());
        $this->assertTrue(AiDataFilter::columnExcluded(CustomColumn::query()->where('id', $column->id)->first()), 'the option is saved');
        $this->assertFalse(AiDataFilter::tableHidden(CustomTable::query()->where('id', $table->id)->first()), 'the option is saved');

        // set already (the table is open): shown, so it can be turned off
        $this->assertStringContainsString(AiDataFilter::TABLE_OPTION, (string)$this->get(admin_urls('table', $table->id, 'edit'))->assertOk()->getContent());
        System::clearRequestSession();
        $this->assertStringContainsString(AiDataFilter::COLUMN_OPTION, (string)$this->get(admin_urls('column', static::TABLE, $column->id, 'edit'))->assertOk()->getContent());
    }
}
