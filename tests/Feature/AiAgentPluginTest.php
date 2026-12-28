<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Events\AiAgentWritten;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AiAgent\AiAgentException;
use Exceedone\Exment\Services\AiAgent\AiAgentFake;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Event;

/**
 * BYO AI (ISS03067): what a plugin uses: asking an AI worker by its id or name, the work of the AI
 * done without an AI (the tests of a plugin), the event after the AI wrote.
 */
class AiAgentPluginTest extends FeatureTestBase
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
        $this->turn(true);
        AiAgentUsers::forget();
        $this->be(LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail());
    }

    protected function tearDown(): void
    {
        $this->turn(false);
        config($this->kept);
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save([AiAgents::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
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
        $row->setValue(['text' => 'before']);
        $row->save();
        System::clearRequestSession();
        /** @var CustomValue $fresh */
        $fresh = $table->getValueModel($row->id);
        return $fresh;
    }

    public function testAPluginAsksAnAiWorkerAndTheWorkIsDone(): void
    {
        $row = $this->row();
        $agent = AiAgent::query()->create([
            'name' => 'Plugin reply draft',
            'instruction' => 'Write a draft.',
            'write_columns' => [static::TABLE . '.text'],
            'write_comment' => true,
        ]);

        $run = AiAgents::requestOf($row, 'Plugin reply draft', \Exment::user(), ['source_name' => 'test_plugin', 'instruction' => 'The ticket.']);
        $this->assertSame(AiAgentRun::PENDING, $run->status, 'the AI of a person takes it: it waits');
        $this->assertSame(intval($agent->id), intval($run->ai_agent_id));
        $this->assertSame(['columns' => ['text'], 'comment' => true, 'children' => []], $run->writeRules());
        $this->assertSame("Write a draft.\n\nThe ticket.", $run->instruction);

        $heard = [];
        Event::listen(AiAgentWritten::class, function (AiAgentWritten $event) use (&$heard) {
            $heard[] = $event;
        });
        $written = AiAgentFake::complete($run, ['values' => ['text' => 'A draft'], 'comment' => 'Summary']);
        $this->assertSame(['text'], $written['written']);
        $this->assertNotNull($written['comment_id']);
        $this->assertSame('A draft', CustomTable::getEloquent(static::TABLE)->getValueModel($row->id)->getValue('text'));
        $this->assertSame(AiAgentRun::DONE, $run->refresh()->status);

        $this->assertCount(1, $heard);
        $this->assertSame(intval($row->id), intval($heard[0]->custom_value->id));
        $this->assertSame(intval($run->id), intval($heard[0]->run->id));
        $this->assertSame(['text'], $heard[0]->columns);
        $this->assertSame($written['comment_id'], $heard[0]->comment_id);
        $this->assertSame(static::TABLE, $heard[0]->custom_table->table_name);

        // by its id too; one work at a time on a row
        $second = $this->row();
        $this->assertSame(intval($agent->id), intval(AiAgents::requestOf($second, intval($agent->id))->ai_agent_id));
        try {
            AiAgents::requestOf($second, strval($agent->id));
            $this->fail('two works on a row');
        } catch (AiAgentException $e) {
            $this->assertSame(AiAgentException::BUSY, $e->reason);
        }
    }

    public function testNoSuchAiWorker(): void
    {
        $row = $this->row();
        $agent = AiAgent::query()->create(['name' => 'Stopped worker', 'active' => false]);
        foreach (['No such worker', 'Stopped worker', intval($agent->id), ''] as $key) {
            try {
                AiAgents::requestOf($row, $key);
                $this->fail('asked: ' . $key);
            } catch (AiAgentException $e) {
                $this->assertSame(AiAgentException::NO_AI_WORKER, $e->reason);
            }
        }

        $this->turn(false);
        try {
            AiAgents::requestOf($row, 'Stopped worker');
            $this->fail('asked while the feature is off');
        } catch (AiAgentException $e) {
            $this->assertSame(AiAgentException::FEATURE_OFF, $e->reason);
        }
    }
}
