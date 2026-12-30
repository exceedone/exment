<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiSent;
use Exceedone\Exment\Services\AiAgent\AiAgentAttachments;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Meili\FileTextReader;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;

/**
 * BYO AI (ISS03067, stage 3): the AI of a person reads the text of the attachments of the row of a
 * work, only when the AI worker reads attachments (off by default). The text is read as the
 * full-text search reads it (a fake reader here), masked, cut at 200 KB a file, at most 5 files;
 * the files of a column "Not given to AI" are left out; each file counts as a row given to AI, and
 * the daily limits stop it as they stop get_data.
 */
class AiTaskAttachmentsTest extends ApiTestBase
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
        $this->features(true);
        AiAgentUsers::forget();
        AiMasking::reset();
        AiSent::reset();
        $this->keptGuard = System::ai_guard();
        AiGuard::reset();
        // the reader of the full-text search, without a child process: a long text with a phone number
        FileTextReader::$runner = fn (string $local, string $name) => ['連絡 03-1234-5678 ' . $name . ' ' . str_repeat('a', AiAgentAttachments::MAX_TEXT_BYTES + 1000), 'text'];
    }

    protected function tearDown(): void
    {
        FileTextReader::$runner = null;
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

    protected function key(): string
    {
        $scopes = array_merge(UserApiKeys::readOnlyScopes(), [ApiScope::AI_WORK]);
        return UserApiKeys::create((int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id, 'ai attachments test', $scopes)[1];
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
     * An AI worker user1 acts for, and its work on a row.
     *
     * @return array{0: AiAgent, 1: AiAgentRun, 2: CustomValue}
     */
    protected function work(bool $readAttachments): array
    {
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $table = CustomTable::getEloquent(static::TABLE);
        $table->setOption('all_user_viewable_flg', '1');
        $table->setOption('all_user_editable_flg', '1');
        $table->save();
        System::clearCache();
        /** @var CustomValue $row */
        $row = $table->getValueModel()->query()->orderBy('id')->firstOrFail();
        $values = [
            'name' => 'Attachments',
            'instruction' => 'Read the attachments.',
            'act_users' => [(int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id],
            'read_tables' => [static::TABLE],
            'write_columns' => [static::TABLE . '.text'],
        ];
        if ($readAttachments) {
            $values['read_attachments'] = true;
        }
        $agent = AiAgent::query()->create($values);
        $run = AiAgents::request($row, intval($agent->agent_user_id), $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        return [$agent, $run, $row];
    }

    protected function attach(CustomValue $row, string $name, ?string $columnName = null): File
    {
        $file = File::put(null, static::TABLE . '/' . uniqid() . '_' . $name, 'content of ' . $name);
        $file->filename = $name;
        $file->parent_type = static::TABLE;
        $file->parent_id = $row->id;
        $file->custom_column_id = isset($columnName) ? CustomColumn::getEloquent($columnName, static::TABLE)->id : null;
        $file->save();
        return $file;
    }

    public function testOffByDefault(): void
    {
        [$agent, $run, $row] = $this->work(false);
        $this->attach($row, 'memo.txt');
        \Auth::logout();
        $this->assertFalse(AiAgentAttachments::enabledFor($agent->refresh()));
        $key = $this->key();

        $task = $this->data($this->tool($key, 'get_ai_task', ['task' => $run->id]));
        $this->assertArrayNotHasKey('attachments', $task);
        $this->assertStringContainsString('does not read the attachments', $this->error($this->tool($key, 'read_ai_task_attachments', ['task' => $run->id])));
    }

    public function testTheTextOfTheAttachments(): void
    {
        [$agent, $run, $row] = $this->work(true);
        $this->attach($row, 'memo.txt');
        $this->attach($row, 'archive.bin');
        foreach (range(1, AiAgentAttachments::MAX_FILES) as $i) {
            $this->attach($row, "more$i.txt");
        }
        // the files of a column "Not given to AI" are never given
        $this->attach($row, 'secret.txt', 'file');
        $column = CustomColumn::getEloquent('file', static::TABLE);
        $column->setOption(AiDataFilter::COLUMN_OPTION, '1');
        $column->save();
        System::clearCache();
        \Auth::logout();
        $key = $this->key();

        // must be taken first
        $this->assertStringContainsString('Take the work first', $this->error($this->tool($key, 'read_ai_task_attachments', ['task' => $run->id])));

        $task = $this->data($this->tool($key, 'get_ai_task', ['task' => $run->id]));
        $names = array_column($task['attachments'], 'name');
        $this->assertContains('memo.txt', $names);
        $this->assertContains('archive.bin', $names);
        $this->assertNotContains('secret.txt', $names);
        $sentBefore = intval($run->refresh()->sent_rows);

        $read = $this->data($this->tool($key, 'read_ai_task_attachments', ['task' => $run->id]));
        // at most 5 files
        $this->assertCount(AiAgentAttachments::MAX_FILES, $read['files']);
        $reasons = array_column($read['not_read'], 'reason', 'name');
        $this->assertSame('no_text', $reasons['archive.bin'] ?? null);
        $this->assertContains('limit', array_values($reasons));
        $all = array_merge(array_column($read['files'], 'name'), array_keys($reasons));
        $this->assertNotContains('secret.txt', $all);
        foreach ($read['files'] as $file) {
            // masked, cut at 200 KB
            $this->assertStringNotContainsString('03-1234-5678', $file['text']);
            $this->assertStringContainsString('連絡 ' . AiMasking::MASK, $file['text']);
            $this->assertTrue($file['cut']);
            $this->assertLessThanOrEqual(AiAgentAttachments::MAX_TEXT_BYTES + strlen(AiAgentAttachments::CUT_MARK), strlen($file['text']));
        }
        // what was masked is kept on the work; each file counts as a row given to AI
        $run->refresh();
        $this->assertStringContainsString('phone:', strval($run->masked));
        $this->assertGreaterThanOrEqual($sentBefore + AiAgentAttachments::MAX_FILES, intval($run->sent_rows));
        $this->assertGreaterThan(AiAgentAttachments::MAX_FILES * 1024, intval($run->sent_bytes));
    }

    public function testTheDailyLimitStopsIt(): void
    {
        [$agent, $run, $row] = $this->work(true);
        $this->attach($row, 'memo.txt');
        \Auth::logout();
        $key = $this->key();

        AiGuard::saveLimits(0, 0, 1);
        $this->data($this->tool($key, 'get_ai_task', ['task' => $run->id]));
        $this->assertSame(AiGuard::DAILY_LIMIT_MESSAGES['user_rows'], $this->error($this->tool($key, 'read_ai_task_attachments', ['task' => $run->id])));
    }
}
