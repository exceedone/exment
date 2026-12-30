<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiSent;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The guard of the data given to AI on a site with MCP and without the AI workers (ISS03216): the stop
 * and the daily limits work for MCP, and are set on the page of the usage (ai_usage), as the pages of
 * the AI workers are "not found" there. The list of the AI apps allowed is as before: only with the
 * AI workers.
 */
class AiGuardWithoutAgentsTest extends ApiTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL;

    protected const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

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
        System::ai_guard([]);
        $this->features(true, false);
        AiMasking::reset();
        AiGuard::reset();
    }

    protected function tearDown(): void
    {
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

    /** Sign in to the screens. */
    protected function screen(string $id): void
    {
        \Auth::forgetGuards();
        // the guard of the pages (a call of MCP uses the guard of the API)
        \Exment::setGuard('admin');
        System::clearRequestSession();
        $this->be($this->login($id), 'admin');
    }

    /** Give a user one permission of the system (a role group). */
    protected function grant(string $id, string $permission): void
    {
        $group = RoleGroup::create(['role_group_name' => 'ai_guard_' . $permission, 'role_group_view_name' => 'ai guard ' . $permission]);
        RoleGroupPermission::create(['role_group_id' => $group->id, 'role_group_permission_type' => RoleType::SYSTEM, 'role_group_target_id' => null, 'permissions' => [$permission]]);
        $member = new RoleGroupUserOrganization();
        $member->role_group_id = $group->id;
        $member->role_group_user_org_type = 'user';
        $member->role_group_target_id = (int)$this->login($id)->base_user_id;
        $member->save();
        System::clearCache();
        System::clearRequestSession();
    }

    protected function key(): string
    {
        return UserApiKeys::create((int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id, 'ai guard test', array_merge(UserApiKeys::readOnlyScopes(), [ApiScope::AI_WORK]))[1];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{0: bool, 1: string} whether it is an error, and its text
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
        return [boolval($result['isError']), (string)($result['content'][0]['text'] ?? '')];
    }

    protected function rowId(): int
    {
        $table = CustomTable::getEloquent(static::TABLE);
        $table->setOption('all_user_viewable_flg', '1');
        $table->save();
        System::clearCache();
        return (int)$table->getValueModel()->query()->orderBy('id')->firstOrFail()->id;
    }

    public function testOneRuleForTheGuardOfTheData(): void
    {
        $this->assertTrue(AiGuard::dataGuardActive(), 'MCP alone');
        $this->features(false, true);
        $this->assertTrue(AiGuard::dataGuardActive(), 'the AI workers alone');
        $this->features(true, true);
        $this->assertTrue(AiGuard::dataGuardActive());
        $this->features(false, false);
        $this->assertFalse(AiGuard::dataGuardActive());
    }

    public function testTheStopIsPressedAndResumedOnThePageOfTheUsage(): void
    {
        $id = $this->rowId();
        $key = $this->key();
        $this->assertFalse($this->tool($key, 'list_tables')[0]);

        $this->screen(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        // the pages of the AI workers are off: the button there cannot be reached
        $this->assertSame(404, $this->get(admin_url('ai_agents'), static::AJAX)->getStatusCode());
        $this->assertSame(404, $this->post(admin_urls('ai_agents', 'stop_all'), [], static::AJAX)->getStatusCode());
        $this->assertNull(AiGuard::siteStopped());
        $this->get(admin_url('ai_usage'))->assertOk()
            ->assertSee(admin_urls('ai_usage', 'stop'))->assertDontSee(admin_urls('ai_usage', 'resume'))
            ->assertDontSee('data-ai-records-link', false)
            // in the words of a site without the AI workers, and what it stops
            ->assertSee(exmtrans('ai_guard.stop_data.stop_all'))->assertSee(exmtrans('ai_guard.stop_data.stop_all_help'))
            ->assertDontSee(exmtrans('ai_guard.stop.stop_all'));

        $this->post(admin_urls('ai_usage', 'stop'), ['reason' => "Checking <b>a leak</b>\n"])->assertRedirect(admin_url('ai_usage'));
        AiGuard::reset();
        $stopped = AiGuard::siteStopped();
        $this->assertNotNull($stopped);
        $this->assertSame((int)$this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id, $stopped['by']);
        // who, when and why
        $this->screen(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->get(admin_url('ai_usage'))->assertOk()
            ->assertSee(AiGuard::userName($stopped['by']))->assertSee($stopped['at'])->assertSee('Checking <b>a leak</b>')->assertDontSee('<b>a leak</b>', false)
            ->assertSee(admin_urls('ai_usage', 'resume'))->assertDontSee(admin_urls('ai_usage', 'stop') . '"', false)
            ->assertSee(exmtrans('ai_guard.stop_data.site_stopped'))->assertSee(exmtrans('ai_guard.stop_data.stop_all_help'))
            ->assertDontSee(exmtrans('ai_guard.stop.site_stopped'));

        // every tool of MCP answers that it is stopped
        foreach (['list_tables' => [], 'get_data' => ['table' => static::TABLE, 'id' => $id], 'search_data' => ['table' => static::TABLE]] as $name => $args) {
            $this->assertSame([true, AiGuard::SITE_STOPPED_MESSAGE], $this->tool($key, $name, $args), $name);
        }

        $this->screen(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->post(admin_urls('ai_usage', 'resume'))->assertRedirect(admin_url('ai_usage'));
        $this->assertNull(AiGuard::siteStopped());
        $this->assertFalse($this->tool($key, 'get_data', ['table' => static::TABLE, 'id' => $id])[0]);
    }

    /** One stop and one set of limits, on the pages of the AI workers and of the usage. */
    public function testWithTheAiWorkersOnBothPagesShowTheSame(): void
    {
        $this->features(true, true);
        $this->screen(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        // the limits are on the page of the guard of BYO AI then, not here
        $this->get(admin_url('ai_usage'))->assertOk()->assertDontSee('data-ai-usage-limits', false)->assertSee('data-ai-records-link', false)
            ->assertSee(exmtrans('ai_guard.stop.stop_all'))->assertDontSee(exmtrans('ai_guard.stop_data.stop_all'));
        $this->assertSame(403, $this->post(admin_urls('ai_usage', 'limits'), ['limit_site_mb' => 1, 'limit_user_rows' => 1], static::AJAX)->getStatusCode());

        $this->post(admin_urls('ai_usage', 'stop'), ['reason' => 'from the usage'])->assertRedirect(admin_url('ai_usage'));
        $this->screen(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->get(admin_url('ai_agents'))->assertOk()->assertSee('from the usage')->assertSee(admin_urls('ai_agents', 'resume_all'));
        $this->post(admin_urls('ai_agents', 'resume_all'))->assertRedirect(admin_url('ai_agents'));
        $this->screen(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->get(admin_url('ai_usage'))->assertOk()->assertSee(admin_urls('ai_usage', 'stop'))->assertDontSee('from the usage');
    }

    public function testWhoMayPressIt(): void
    {
        // Audit reads the page: no button, and refused by the URL
        $this->grant(TestDefine::TESTDATA_USER_LOGINID_USER1, Permission::AUDIT);
        // "manage the AI workers": the stop, as on the page of the AI workers; not the limits
        $this->grant(TestDefine::TESTDATA_USER_LOGINID_USER2, Permission::AI_AGENT_MANAGE);

        $this->screen(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get(admin_url('ai_usage'))->assertOk()->assertDontSee(admin_urls('ai_usage', 'stop'))->assertDontSee('data-ai-usage-limits', false);
        foreach (['stop' => [], 'resume' => [], 'limits' => ['limit_site_mb' => 1, 'limit_user_rows' => 1]] as $path => $input) {
            $this->assertSame(403, $this->post(admin_urls('ai_usage', $path), $input, static::AJAX)->getStatusCode(), $path);
        }
        AiGuard::reset();
        $this->assertNull(AiGuard::siteStopped());

        $this->screen(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->get(admin_url('ai_usage'))->assertOk()->assertSee(admin_urls('ai_usage', 'stop'))->assertDontSee('data-ai-usage-limits', false);
        $this->assertSame(403, $this->post(admin_urls('ai_usage', 'limits'), ['limit_site_mb' => 1, 'limit_user_rows' => 1], static::AJAX)->getStatusCode());
        $this->post(admin_urls('ai_usage', 'stop'), ['reason' => 'by the manager'])->assertRedirect(admin_url('ai_usage'));
        AiGuard::reset();
        $this->assertNotNull(AiGuard::siteStopped());

        // Audit is told of the stop, and cannot resume it
        $this->screen(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get(admin_url('ai_usage'))->assertOk()->assertSee('by the manager')->assertDontSee(admin_urls('ai_usage', 'resume'));
        $this->assertSame(403, $this->post(admin_urls('ai_usage', 'resume'), [], static::AJAX)->getStatusCode());
        AiGuard::reset();
        $this->assertNotNull(AiGuard::siteStopped());

        // a user of neither
        $this->screen(TestDefine::TESTDATA_USER_LOGINID_DEV1_USERC);
        $this->assertNotSame(200, $this->get(admin_url('ai_usage'), static::AJAX)->getStatusCode());
        $this->assertNotSame(302, $this->post(admin_urls('ai_usage', 'resume'), [], static::AJAX)->getStatusCode());
        AiGuard::reset();
        $this->assertNotNull(AiGuard::siteStopped());
    }

    public function testTheDailyLimitsAreSetHereAndStopTheToolsThatGiveRows(): void
    {
        if (!AiSent::tableExists()) {
            $this->markTestSkipped('the table of the usage is not there');
        }
        $id = $this->rowId();
        $key = $this->key();
        $user = (int)$this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id;
        // the limit of an AI worker, set before the AI workers were turned off, is kept
        AiGuard::saveLimits(0, 7, 0);

        $this->screen(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->get(admin_url('ai_usage'))->assertOk()->assertSee('data-ai-usage-limits', false);
        foreach ([['limit_site_mb' => -1, 'limit_user_rows' => 0], ['limit_site_mb' => 0], ['limit_site_mb' => 'x', 'limit_user_rows' => 0]] as $wrong) {
            $this->assertSame(422, $this->post(admin_urls('ai_usage', 'limits'), $wrong, static::AJAX + ['Accept' => 'application/json'])->getStatusCode());
        }
        $rows = AiSent::totalOf(null, null, $user)['rows_sent'] + 1;
        $this->post(admin_urls('ai_usage', 'limits'), ['limit_site_mb' => 100, 'limit_user_rows' => $rows])->assertRedirect(admin_url('ai_usage'));
        AiGuard::reset();
        $this->assertSame(['site_bytes' => 104857600, 'agent_rows' => 7, 'user_rows' => $rows], AiGuard::settings()['limits']);

        // counted without the AI workers, and refused when the limit is reached
        $this->assertFalse($this->tool($key, 'get_data', ['table' => static::TABLE, 'id' => $id])[0]);
        $this->assertSame($rows, AiSent::totalOf(null, null, $user)['rows_sent']);
        $this->assertSame([true, AiGuard::limitMessage('user_rows')], $this->tool($key, 'get_data', ['table' => static::TABLE, 'id' => $id]));
        $this->assertSame([true, AiGuard::limitMessage('user_rows')], $this->tool($key, 'search_data', ['table' => static::TABLE]));
        $this->assertFalse($this->tool($key, 'list_tables')[0], 'the tools that give no rows go on');
    }

    /** The list of the AI apps allowed is of BYO AI: as before, only with the AI workers. */
    public function testTheAppsAllowedOnlyWithTheAiWorkers(): void
    {
        AiGuard::saveAllowed(true, ['No such app'], AiGuard::UNKNOWN_REFUSE, false, [], []);
        $key = $this->key();
        $this->assertFalse($this->tool($key, 'list_tables')[0]);
        $this->features(true, true);
        [$error, $text] = $this->tool($key, 'list_tables');
        $this->assertTrue($error);
        $this->assertStringContainsString('not allowed on this site', $text);
    }

    public function testNothingWhileNeitherIsOn(): void
    {
        $this->features(false, false);
        $this->screen(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertSame(404, $this->get(admin_url('ai_usage'), static::AJAX)->getStatusCode());
        foreach (['stop', 'resume', 'limits'] as $path) {
            $this->assertSame(404, $this->post(admin_urls('ai_usage', $path), ['limit_site_mb' => 1, 'limit_user_rows' => 1], static::AJAX)->getStatusCode(), $path);
        }
        AiGuard::reset();
        $this->assertNull(AiGuard::siteStopped());
    }
}
