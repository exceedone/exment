<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\McpLog;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\AiAgent\AiAgentRunner;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\LogManagement\LogWriter;
use Exceedone\Exment\Services\LogManagement\McpLogs;
use Exceedone\Exment\Services\Mcp\McpTools;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * BYO AI (ISS03067): the texts given to an AI are masked: the answers of MCP, the data given to
 * the AI agents; the numbers and dates are not; how many were masked is kept (never the text);
 * the page of the settings.
 */
class AiMaskingMcpTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected const TABLE = 'custom_value_access_all';

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected function setUp(): void
    {
        parent::setUp();
        // an extension (such as a SaaS) registers its own features when the application starts: not part of these tests
        AiMasking::forgetSettingShownWhen();
        $this->kept = ['exment.features_locked' => config('exment.features_locked'), 'exment.mcp_max_rows' => config('exment.mcp_max_rows'),
            'exment.mcp_calls_per_minute' => config('exment.mcp_calls_per_minute')];
        config(['exment.features_locked' => '', 'exment.mcp_max_rows' => 50, 'exment.mcp_calls_per_minute' => 600]);
        McpLog::resetTableExists();
        System::features([
            Features::MCP => ['enabled' => true, 'role_groups' => null],
            Features::API_KEYS => ['enabled' => true, 'role_groups' => null],
            McpLogs::FEATURE => ['enabled' => true, 'role_groups' => null],
        ]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        AiMasking::save(true, [], []);
        AiMasking::takeCounts();
    }

    protected function tearDown(): void
    {
        System::features([Features::MCP => ['enabled' => false], Features::API_KEYS => ['enabled' => false], McpLogs::FEATURE => ['enabled' => false]]);
        System::clearCache();
        AiMasking::reset();
        AiMasking::forgetSettingShownWhen('test');
        Features::reset();
        config($this->kept);
        parent::tearDown();
    }

    protected function admin(): LoginUser
    {
        return LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    /**
     * A row whose texts have a phone number and an email address; its integer has the digits of one.
     */
    protected function row(): CustomValue
    {
        $this->be($this->admin());
        System::clearRequestSession();
        /** @var CustomValue $row */
        $row = CustomTable::getEloquent(static::TABLE)->getValueModel()->query()->orderBy('id')->firstOrFail();
        $row->setValue('text', '連絡先 03-1234-5678 / taro@example.com / 受付 2024-12-09');
        $row->setValue('integer', 312345678);
        $row->save();
        return $row;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return mixed the data of the answer
     */
    protected function tool(string $name, array $arguments = [])
    {
        $key = UserApiKeys::create((int)$this->admin()->base_user_id, 'masking test', UserApiKeys::readOnlyScopes())[1];
        \Auth::forgetGuards();
        $response = $this->call('POST', exment_api_urls('api', 'mcp'), [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer $key",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]), (string)json_encode(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]));
        $response->assertOk();
        $result = $response->json('result');
        $this->assertFalse($result['isError'], (string)($result['content'][0]['text'] ?? ''));
        $json = json_decode(substr((string)$result['content'][0]['text'], strlen(McpTools::DATA_NOTE)), true);
        return $json['untrusted_data'];
    }

    public function testTheAnswersOfMcpAreMaskedAndCounted(): void
    {
        $row = $this->row();
        $last = intval(McpLog::query()->max('id'));

        $one = $this->tool('get_data', ['table' => static::TABLE, 'id' => $row->id]);
        $this->assertSame('連絡先 ' . AiMasking::MASK . ' / ' . AiMasking::MASK . ' / 受付 2024-12-09', $one['value']['text']);
        // a number is not a text people write: as it is
        $this->assertEquals(312345678, $one['value']['integer']);

        LogWriter::flush();
        $log = McpLog::query()->where('id', '>', $last)->where('tool', 'get_data')->orderByDesc('id')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('email:', strval($log->masked));
        $this->assertStringContainsString('phone:', strval($log->masked));
        $this->assertStringNotContainsString('03-1234-5678', strval($log->masked));

        // off: as it is
        AiMasking::save(false, [], []);
        $plain = $this->tool('get_data', ['table' => static::TABLE, 'id' => $row->id]);
        $this->assertStringContainsString('03-1234-5678', $plain['value']['text']);
    }

    public function testTheAiAgentsAreGivenTheMaskedRow(): void
    {
        $row = $this->row();
        AiMasking::takeCounts();
        $data = AiAgentRunner::data($row);
        $this->assertStringNotContainsString('03-1234-5678', $data);
        $this->assertStringNotContainsString('taro@example.com', $data);
        $this->assertStringContainsString(AiMasking::MASK, $data);
        $counts = AiMasking::takeCounts();
        $this->assertGreaterThanOrEqual(1, $counts['email'] ?? 0);
        $this->assertSame(1, $counts['phone'] ?? 0);

        // the filter of the values: a text masked, a number not
        $values = AiDataFilter::values(['text' => 'tel 090-1234-5678', 'integer' => '09012345678'], CustomTable::getEloquent(static::TABLE));
        $this->assertSame(['text' => 'tel ' . AiMasking::MASK, 'integer' => '09012345678'], $values);
    }

    public function testThePageOfTheSettings(): void
    {
        $this->be($this->admin());
        $this->get(admin_url('ai_masking'))->assertOk()->assertSee(exmtrans('ai_masking.patterns_default.my_number'));

        $this->post(admin_url('ai_masking'), ['enabled' => '1', 'defaults' => [AiMasking::EMAIL, AiMasking::PHONE], 'patterns' => "社員番号: EMP-[0-9]{6}"])
            ->assertRedirect(admin_url('ai_masking'));
        AiMasking::reset();
        $settings = AiMasking::settings();
        $this->assertTrue($settings['enabled']);
        $this->assertSame(array_values(array_diff(AiMasking::DEFAULTS, [AiMasking::EMAIL, AiMasking::PHONE])), $settings['off']);
        $this->assertContains(AiMasking::API_KEY, $settings['off']);
        $this->assertSame([['name' => '社員番号', 'regex' => 'EMP-[0-9]{6}']], $settings['patterns']);
        $this->assertSame([], $settings['terms']);
        $this->assertSame([], $settings['labels']);

        // the words and the labels of the administrators
        $this->post(admin_url('ai_masking'), ['enabled' => '1', 'defaults' => AiMasking::DEFAULTS, 'patterns' => '',
            'terms' => "Project Falcon\n株式会社サンプル", 'labels' => "顧客番号"])->assertRedirect(admin_url('ai_masking'));
        AiMasking::reset();
        $settings = AiMasking::settings();
        $this->assertSame([], $settings['off']);
        $this->assertSame(['Project Falcon', '株式会社サンプル'], $settings['terms']);
        $this->assertSame(['顧客番号'], $settings['labels']);
        $this->get(admin_url('ai_masking'))->assertOk()->assertSee('Project Falcon')->assertSee(exmtrans('ai_masking.patterns_default.api_key'));

        // a wrong word or label: nothing saved, the errors by field
        $this->post(admin_url('ai_masking'), ['enabled' => '0', 'defaults' => [], 'patterns' => '', 'terms' => 'x', 'labels' => str_repeat('a', AiMasking::MAX_NAME_LENGTH + 1)])
            ->assertSessionHasErrors(['terms', 'labels']);
        AiMasking::reset();
        $this->assertTrue(AiMasking::settings()['enabled']);
        $this->assertSame(['Project Falcon', '株式会社サンプル'], AiMasking::settings()['terms']);

        // a wrong pattern: nothing saved
        $this->post(admin_url('ai_masking'), ['enabled' => '0', 'defaults' => [], 'patterns' => "bad: ["])->assertSessionHasErrors('patterns');
        AiMasking::reset();
        $this->assertTrue(AiMasking::settings()['enabled']);

        // a user who is not a system administrator
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        System::clearRequestSession();
        // (asked as ajax: the page of a refusal ends the process)
        $this->assertNotSame(200, $this->get(admin_url('ai_masking'), ['X-Requested-With' => 'XMLHttpRequest'])->getStatusCode());
    }

    public function testThePageIsShownWithAFeatureRegistered(): void
    {
        // another feature that gives data to an AI (an extension such as a SaaS) shows the page without MCP or the AI agents
        System::features([Features::MCP => ['enabled' => false], Features::AI_AGENT => ['enabled' => false]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        $this->be($this->admin());
        $on = false;
        AiMasking::showSettingWhen('test', function () use (&$on) {
            return $on;
        });
        $this->get(admin_url('ai_masking'), ['X-Requested-With' => 'XMLHttpRequest'])->assertNotFound();
        $on = true;
        $this->get(admin_url('ai_masking'))->assertOk();
        // registered again under the same name: replaced, not added
        AiMasking::showSettingWhen('test', fn () => false);
        $this->get(admin_url('ai_masking'), ['X-Requested-With' => 'XMLHttpRequest'])->assertNotFound();
        AiMasking::forgetSettingShownWhen('test');
        $this->assertFalse(AiMasking::settingShown());
    }

    public function testThePageIsNotFoundWhileNoFeatureGivesDataToAi(): void
    {
        System::features([Features::MCP => ['enabled' => false], Features::AI_AGENT => ['enabled' => false]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        $this->be($this->admin());
        $this->get(admin_url('ai_masking'), ['X-Requested-With' => 'XMLHttpRequest'])->assertNotFound();
        $this->post(admin_url('ai_masking'), ['enabled' => '0', 'defaults' => [], 'patterns' => ''], ['X-Requested-With' => 'XMLHttpRequest'])->assertNotFound();
        // the page: the one of a feature turned off (Features::deny), with the way to Feature management
        $page = $this->get(admin_url('ai_masking'));
        $page->assertNotFound();
        $page->assertSee(strval(exmtrans('feature.message_not_used')));
        $page->assertSee(admin_url('feature'), false);
        $this->assertSame(Features::AI_AGENT, $page->headers->get(Features::DENIED_HEADER));
        AiMasking::reset();
        $this->assertTrue(AiMasking::settings()['enabled']);
    }
}
