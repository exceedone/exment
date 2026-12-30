<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\AiTaskTools;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;

/**
 * BYO AI (ISS03067): the reason a work was given back to a person, as words in the language of the
 * page (the code kept in small text), on the list of the works, the page of a work and the box on
 * the page of the data.
 */
class AiAgentReasonTest extends FeatureTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->initAllTest();
        $this->kept = ['exment.features_locked' => config('exment.features_locked'), 'exment.ai_enable' => config('exment.ai_enable')];
        config(['exment.features_locked' => '', 'exment.ai_enable' => true]);
        Features::save([AiAgents::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        AiAgentUsers::forget();
    }

    protected function tearDown(): void
    {
        Features::save([AiAgents::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        Features::reset();
        config($this->kept);
        parent::tearDown();
    }

    public function testTheWordsOfTheReasons(): void
    {
        foreach ([AiGuard::STOPPED, AiGuard::DAILY_LIMIT, AiGuard::PROVIDER_NOT_ALLOWED, AiGuard::MODEL_NOT_ALLOWED, AiTaskTools::STEP_MOVED, AiAgents::MONTHLY_LIMIT, 'refused', 'timeout'] as $code) {
            $text = AiAgentRun::reasonText($code);
            $this->assertNotSame($code, $text, $code);
            $this->assertSame(strval(exmtrans('ai_agent.run.reasons.' . $code)), $text);
        }
        $this->assertSame(strval(exmtrans('ai_agent.run.reasons.limit', ['limit' => 'cost'])), AiAgentRun::reasonText('limit_cost'));
        $this->assertStringContainsString('cost', strval(AiAgentRun::reasonText('limit_cost')));
        $this->assertSame('something_new', AiAgentRun::reasonText('something_new'), 'a code without words stays');
        $this->assertNull(AiAgentRun::reasonText(null));
        $this->assertStringNotContainsString('<script>', AiAgentRun::reasonHtml('<script>'));
    }

    public function testThePages(): void
    {
        $admin = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->be($admin);
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        $row = $table->getValueModel()->query()->orderBy('id')->firstOrFail();
        $agent = AiAgentUsers::create('AI agent (reasons)');
        $run = AiAgentRun::start(['source' => AiAgentRun::SOURCE_PLUGIN, 'table_name' => $table->table_name, 'record_id' => $row->id,
            'agent_user_id' => $agent->base_user_id, 'requested_user_id' => $admin->base_user_id, 'mode' => AiAgentRun::MODE_MCP]);
        $run->markFailed(AiGuard::DAILY_LIMIT);
        $words = strval(exmtrans('ai_agent.run.reasons.daily_limit'));
        System::clearRequestSession();

        $list = $this->get(admin_url('ai_agent_runs'));
        $list->assertOk()->assertSee($words)->assertSee('<small class="text-muted">(daily_limit)</small>', false)->assertDontSee('&lt;span', false);
        // the flag of an app not in the list is a real label; the time is as stored, not ISO 8601
        $run->forceFill(['client_flagged' => true])->save();
        $list = $this->get(admin_url('ai_agent_runs'));
        $list->assertOk()->assertSee('<span class="label label-warning">' . e(strval(exmtrans('ai_guard.allow.flagged'))) . '</span>', false)
            ->assertDontSee('&lt;span', false)
            ->assertSee(strval($run->getRawOriginal('created_at')))
            ->assertDontSee('.000000Z');
        $this->get(admin_url('ai_agents'))->assertOk()->assertDontSee('.000000Z');
        $this->get(admin_urls('ai_agent_runs', $run->id))->assertOk()->assertSee($words)->assertSee('(daily_limit)', false);
        $this->get(admin_urls('data', $table->table_name, $row->id))->assertOk()->assertSee($words);
    }
}
