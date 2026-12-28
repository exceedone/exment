<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\AiAgent\AiAgentFake;
use Exceedone\Exment\Services\AiAgent\AiAgentPlans;
use Exceedone\Exment\Services\AiAgent\AiAgentReview;
use Exceedone\Exment\Services\AiAgent\AiAgentRunner;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\McpClients;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;

/**
 * BYO AI (ISS03067): what people see of the works of the AI workers: the box on the page of the
 * data (before and after, undo, stop), the list of the works (masked), the name of the AI app,
 * the warning on the settings page.
 */
class AiAgentReviewTest extends FeatureTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS;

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
        AiMasking::reset();
        $this->be($this->admin());
    }

    protected function tearDown(): void
    {
        Features::save([AiAgents::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        Features::reset();
        config($this->kept);
        parent::tearDown();
    }

    protected function admin(): LoginUser
    {
        return LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail();
    }

    /** A row every user may edit (the user of the AI too). */
    protected function row(): CustomValue
    {
        $table = CustomTable::getEloquent(static::TABLE);
        $table->setOption('all_user_editable_flg', '1');
        $table->setOption('all_user_viewable_flg', '1');
        $table->save();
        System::clearCache();
        $row = $table->getValueModel();
        $row->setValue(['text' => 'before', 'select' => 'foo']);
        $row->save();
        System::clearRequestSession();
        /** @var CustomValue $fresh */
        $fresh = $table->getValueModel($row->id);
        return $fresh;
    }

    protected function newRun(CustomValue $row, LoginUser $agent): AiAgentRun
    {
        return AiAgentRun::start([
            'source' => AiAgentRun::SOURCE_PLUGIN,
            'table_name' => static::TABLE,
            'record_id' => intval($row->id),
            'requested_user_id' => intval($this->admin()->base_user_id),
            'agent_user_id' => intval($agent->base_user_id),
            'mode' => AiAgentRun::MODE_MCP,
            'write_rules' => ['columns' => ['text'], 'comment' => false],
        ]);
    }

    public function testTheBoxTheListAndUndo(): void
    {
        $row = $this->row();
        $agent = AiAgentUsers::create('AI agent (review)');
        $run = $this->newRun($row, $agent);
        $run->claim(intval($this->admin()->base_user_id), 'Test client 1.0');
        AiAgentRunner::actingAs($agent, function () use ($run, $row) {
            $record = AiAgentRunner::record($run);
            $this->assertNotNull($record);
            $plan = AiAgentPlans::check($run, $record, [
                'values' => ['text' => 'Call 090-1234-5678'],
                'notes' => ['Check the date'],
                'references' => [['table' => static::TABLE, 'id' => $row->id]],
                'updated_at' => $record->updated_at?->format('Y-m-d H:i:s'),
            ]);
            AiAgentPlans::keep($run, $plan);
        });
        AiAgentPlans::write($run->refresh(), $agent);
        System::clearRequestSession();

        // the box on the page of the data: the values as they are (who looks reads the row)
        $page = $this->get(admin_urls('data', static::TABLE, $row->id));
        $page->assertOk();
        $page->assertSee(strval(exmtrans('ai_agent.run.box')));
        $page->assertSee('Call 090-1234-5678');
        $page->assertSee('Check the date');
        $page->assertSee('Test client 1.0');
        $page->assertSee(strval(exmtrans('ai_agent.run.undo')));

        $view = AiAgentReview::view($run->refresh(), $row, false);
        $this->assertTrue($view['can_undo']);
        $this->assertFalse($view['can_cancel']);
        $this->assertNotNull($view['references'][0]['url'], 'a row who looks may read: a link');

        // the list of the works: masked
        $this->get(admin_url('ai_agent_runs'))->assertOk();
        $one = $this->get(admin_url('ai_agent_runs/' . $run->id));
        $one->assertOk();
        $one->assertDontSee('090-1234-5678');
        $one->assertSee(AiMasking::MASK);

        // undo from the page
        $this->post(admin_urls('data', static::TABLE, $row->id, 'ai_runs', $run->id, 'undo'))->assertRedirect();
        $this->assertNotNull($run->refresh()->undone_at);
        $this->assertSame('before', CustomTable::getEloquent(static::TABLE)->getValueModel($row->id)->getValue('text'));
        $this->assertFalse(AiAgentReview::view($run, $row, false)['can_undo'], 'undone once');
    }

    public function testAWorkIsStopped(): void
    {
        $row = $this->row();
        $agent = AiAgentUsers::create('AI agent (stop)');
        $run = $this->newRun($row, $agent);
        $this->assertTrue(AiAgentReview::view($run, $row, false)['can_cancel']);
        $this->post(admin_urls('data', static::TABLE, $row->id, 'ai_runs', $run->id, 'cancel'))->assertRedirect();
        $run->refresh();
        $this->assertSame(AiAgentRun::FAILED, $run->status);
        $this->assertSame(AiAgentReview::CANCELLED, $run->reason);

        // a work of another row is not found through this row
        $other = $this->row();
        $this->post(admin_urls('data', static::TABLE, $other->id, 'ai_runs', $run->id, 'undo'))->assertNotFound();
    }

    public function testNothingWhileTheFeatureIsOff(): void
    {
        $row = $this->row();
        $run = $this->newRun($row, AiAgentUsers::create('AI agent (off)'));
        Features::save([AiAgents::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        $this->assertFalse(AiAgentReview::enabled());
        $this->assertCount(0, AiAgentReview::runsOf($row));
        $this->post(admin_urls('data', static::TABLE, $row->id, 'ai_runs', $run->id, 'cancel'), [], ['X-Requested-With' => 'XMLHttpRequest'])->assertNotFound();
        $this->assertSame(AiAgentRun::PENDING, $run->refresh()->status);
    }

    public function testTheNameOfTheAiApp(): void
    {
        $this->assertSame('Claude 1.2', McpClients::nameOf(['name' => 'claude-ai', 'title' => 'Claude', 'version' => '1.2']));
        $this->assertSame('app 1', McpClients::nameOf(['name' => "app\x07", 'version' => '1']));
        $this->assertNull(McpClients::nameOf('text'));
        $this->assertNull(McpClients::nameOf(['version' => '1']));

        McpClients::remember($this->admin(), ['name' => 'my-ai', 'version' => '0.9']);
        $this->assertSame('my-ai 0.9', McpClients::of($this->admin()));
    }

    public function testTheWarningWhenTheUserOfTheAiReadsMore(): void
    {
        $this->row();
        // a person who reads nothing: the user of the AI reads the table opened to all users
        $agent = AiAgent::query()->create(['name' => 'Wider', 'act_users' => [99999999]]);
        $this->assertContains(static::TABLE, $agent->widerTables([static::TABLE]));
        $this->get(admin_url('ai_agents/' . $agent->id . '/edit'))->assertOk()->assertSee('alert-warning', false);

        // nobody chosen by name: no warning
        $agent->act_users = [];
        $agent->save();
        $this->assertSame([], $agent->widerTables([static::TABLE]));
    }

    /**
     * A column empty before the AI wrote is empty again after the undo, saved (a revision) as the
     * person who pressed it; a column a person changed since is left.
     */
    public function testUndoOfAColumnEmptyBefore(): void
    {
        $table = CustomTable::getEloquent(static::TABLE);
        $table->setOption('all_user_editable_flg', '1');
        $table->setOption('all_user_viewable_flg', '1');
        $table->save();
        System::clearCache();
        $made = $table->getValueModel();
        $made->setValue(['select' => 'foo']);
        $made->save();
        System::clearRequestSession();
        $agent = AiAgentUsers::create('AI agent (empty before)');
        $agentUserId = intval($agent->base_user_id);

        /** @var CustomValue $row */
        $row = $table->getValueModel($made->id);
        $this->assertNull($row->getValue('text'));
        $run = $this->newRun($row, $agent);
        AiAgentFake::complete($run, ['values' => ['text' => 'A draft by the AI']]);
        $run->refresh();
        $this->assertSame(['text' => null], $run->beforeValues());

        // the AI worker wrote it: the row and the revision are of its user
        $written = $this->fresh($row);
        $this->assertSame('A draft by the AI', $written->getValue('text'));
        $this->assertSame($agentUserId, intval($written->updated_user_id));
        $this->assertSame($agentUserId, intval($this->lastRevision($written)?->getAttribute('create_user_id')));

        $revisions = $written->revisionHistory()->count();
        $undone = AiAgentPlans::undo($run, $this->admin());
        $this->assertSame(['text'], $undone['restored']);
        $back = $this->fresh($row);
        $this->assertNull($back->getValue('text'), 'empty again');
        $this->assertGreaterThan($revisions, $back->revisionHistory()->count(), 'the undo is a revision');
        $this->assertSame(intval($this->admin()->base_user_id), intval($this->lastRevision($back)?->getAttribute('create_user_id')), 'as the person who pressed it');
        $this->assertSame(intval($this->admin()->base_user_id), intval($back->updated_user_id));

        // a column a person changed after the AI wrote is left
        $second = $this->newRun($back, $agent);
        AiAgentFake::complete($second, ['values' => ['text' => 'Another draft']]);
        $edited = $this->fresh($row);
        $edited->setValue('text', 'Changed by a person');
        $edited->save();
        $left = AiAgentPlans::undo($second->refresh(), $this->admin());
        $this->assertSame([], $left['restored']);
        $this->assertSame(['text'], $left['skipped']);
        $this->assertSame('Changed by a person', $this->fresh($row)->getValue('text'));
    }

    protected function fresh(CustomValue $row): CustomValue
    {
        System::clearRequestSession();
        /** @var CustomValue $fresh */
        $fresh = CustomTable::getEloquent(static::TABLE)->getValueModel()->newQueryWithoutScopes()->where('id', $row->id)->firstOrFail();
        return $fresh;
    }

    protected function lastRevision(CustomValue $row): ?\Exceedone\Exment\Revisionable\Revision
    {
        /** @var \Exceedone\Exment\Revisionable\Revision|null $revision */
        $revision = $row->revisionHistory()->orderByDesc('id')->first();
        return $revision;
    }
}
