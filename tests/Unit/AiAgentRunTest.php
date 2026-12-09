<?php

namespace Exceedone\Exment\Tests\Unit;

use Carbon\Carbon;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;

/**
 * The record of the runs of the AI agents (ISS03067): the table, a run from waiting to done or
 * failed, what is kept (the plan, the rows read as table and id only, the tokens, the cost), the
 * text sent and the answer only when the settings keep them (encrypted, emptied after the days),
 * one run at a time on a row, the cost of the month.
 */
class AiAgentRunTest extends UnitTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->kept = ['exment.ai_agent' => config('exment.ai_agent')];
    }

    protected function tearDown(): void
    {
        config($this->kept);
        parent::tearDown();
    }

    public function testTheTable(): void
    {
        $this->assertTrue(AiAgentRun::tableExists());
        foreach (['ai_agent_id', 'source', 'table_name', 'record_id', 'requested_user_id', 'agent_user_id', 'status', 'reason', 'error',
            'plan', 'referenced_rows', 'model', 'input_tokens', 'output_tokens', 'cost', 'prompt_text', 'answer_text'] as $column) {
            $this->assertTrue(Schema::hasColumn('ai_agent_runs', $column), $column);
        }
    }

    public function testARunFromWaitingToDone(): void
    {
        $run = AiAgentRun::start(['source' => AiAgentRun::SOURCE_PLUGIN, 'source_name' => 'exment_support_desk',
            'table_name' => 'sd_ticket', 'record_id' => 12, 'requested_user_id' => 1, 'agent_user_id' => 5, 'status' => 'done']);
        $this->assertSame(AiAgentRun::PENDING, $run->status, 'the state is not given by the caller');
        $this->assertTrue(AiAgentRun::busy('sd_ticket', 12));
        $this->assertFalse(AiAgentRun::busy('sd_ticket', 13));

        $run->markRunning();
        $this->assertSame(AiAgentRun::RUNNING, $run->status);
        $this->assertNotNull($run->started_at);

        $run->markDone(
            ['values' => ['ai_reply_draft' => ['from' => null, 'to' => 'Draft']], 'comment' => true],
            [['table_name' => 'sd_knowledge', 'id' => 3, 'title' => 'not kept'], ['table_name' => 'sd_knowledge', 'id' => 3], ['nonsense']],
            ['input_tokens' => 30000, 'output_tokens' => 3000, 'tool_calls' => 2, 'provider' => 'anthropic', 'model' => 'claude-opus-5-5',
                'cost' => 0.18, 'request_ids' => ['msg_1', 'msg_2']]
        );
        $run = AiAgentRun::query()->findOrFail($run->id);
        $this->assertSame(AiAgentRun::DONE, $run->status);
        $this->assertSame('Draft', $run->planArray()['values']['ai_reply_draft']['to']);
        // the rows read: table and id only, once each
        $this->assertSame([['table_name' => 'sd_knowledge', 'id' => 3]], $run->referencedRows());
        $this->assertStringNotContainsString('not kept', strval($run->referenced_rows));
        $this->assertSame(30000, $run->input_tokens);
        $this->assertSame(2, $run->tool_calls);
        $this->assertEqualsWithDelta(0.18, $run->cost, 0.000001);
        $this->assertSame('["msg_1","msg_2"]', $run->request_ids);
        $this->assertNotNull($run->finished_at);
        $this->assertNotNull($run->duration_ms);
        $this->assertFalse(AiAgentRun::busy('sd_ticket', 12));

        $this->expectException(\InvalidArgumentException::class);
        AiAgentRun::start(['source' => 'elsewhere']);
    }

    public function testAFailedRunKeepsWhyAndWhatItCost(): void
    {
        $run = AiAgentRun::start(['source' => AiAgentRun::SOURCE_WORKFLOW, 'workflow_action_id' => 4, 'table_name' => 'hr_consultation', 'record_id' => 1]);
        $run->markRunning();
        $run->markFailed('refused', str_repeat('x', 2000), ['input_tokens' => 1000, 'output_tokens' => 10, 'cost' => 0.0042]);
        $run = AiAgentRun::query()->findOrFail($run->id);
        $this->assertSame(AiAgentRun::FAILED, $run->status);
        $this->assertSame('refused', $run->reason);
        $this->assertSame(AiAgentRun::ERROR_LENGTH, mb_strlen(strval($run->error)));
        $this->assertSame([], $run->planArray());
        $this->assertSame(1000, $run->input_tokens);
    }

    public function testTheFullTextIsKeptOnlyWhenAskedEncryptedAndForSomeDays(): void
    {
        $run = AiAgentRun::start(['source' => AiAgentRun::SOURCE_BUTTON]);
        config(['exment.ai_agent.keep_full_text' => false]);
        $run->keepFullText('the prompt with Taro Yamada', 'the answer');
        $this->assertNull($run->refresh()->prompt_text, 'not kept by default');

        config(['exment.ai_agent.keep_full_text' => true, 'exment.ai_agent.keep_full_text_days' => 30]);
        $run->keepFullText('the prompt with Taro Yamada', 'the answer');
        $stored = strval(\DB::table('ai_agent_runs')->where('id', $run->id)->value('prompt_text'));
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('Taro Yamada', $stored, 'encrypted');
        $this->assertSame(['prompt' => 'the prompt with Taro Yamada', 'answer' => 'the answer'], $run->refresh()->fullText());

        // emptied after the days
        $this->assertSame(0, AiAgentRun::purgeFullText());
        \DB::table('ai_agent_runs')->where('id', $run->id)->update(['created_at' => Carbon::now()->subDays(31)]);
        $this->assertSame(1, AiAgentRun::purgeFullText());
        $this->assertSame(['prompt' => null, 'answer' => null], $run->refresh()->fullText());
        $this->assertNotNull(AiAgentRun::query()->find($run->id), 'the run itself is kept');
    }

    public function testTheCostOfTheMonth(): void
    {
        $before = AiAgentRun::costThisMonth();
        $a = AiAgentRun::start(['source' => AiAgentRun::SOURCE_BUTTON]);
        $a->markFailed('timeout', null, ['cost' => 0.25]);
        $b = AiAgentRun::start(['source' => AiAgentRun::SOURCE_BUTTON]);
        $b->markDone([], [], ['cost' => 0.5]);
        $old = AiAgentRun::start(['source' => AiAgentRun::SOURCE_BUTTON]);
        $old->markDone([], [], ['cost' => 9]);
        \DB::table('ai_agent_runs')->where('id', $old->id)->update(['created_at' => Carbon::now()->startOfMonth()->subDay()]);
        $this->assertEqualsWithDelta($before + 0.75, AiAgentRun::costThisMonth(), 0.000001);
    }
}
