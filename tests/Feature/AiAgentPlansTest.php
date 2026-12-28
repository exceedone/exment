<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\AiAgent\AiAgentPlans;
use Exceedone\Exment\Services\AiAgent\AiAgentRunner;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\AiAgent\AiPlanException;
use Exceedone\Exment\Services\AiVia;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\LogManagement\LogWriter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;

/**
 * BYO AI (ISS03067): the plan of a run of an AI agent, the same for the AI of a person (MCP) and
 * the AI the server calls: checked (the columns allowed, the choices, the rules of the columns,
 * nothing masked, one comment, the row not changed since read), kept with the confirmation of the
 * person, written as the user of the AI (marked "ai", the values before kept, the comment linked,
 * who asked in the operation log), and undone.
 */
class AiAgentPlansTest extends FeatureTestBase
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

    /** A row every user may edit (the user of the AI too): its table opened to all users (the transaction puts it back). */
    protected function row(): CustomValue
    {
        $table = CustomTable::getEloquent(static::TABLE);
        $table->setOption('all_user_editable_flg', '1');
        $table->setOption('all_user_viewable_flg', '1');
        $table->save();
        System::clearCache();
        $row = $table->getValueModel();
        $row->setValue(['text' => 'before', 'select' => 'foo', 'integer' => 1]);
        $row->save();
        System::clearRequestSession();
        /** @var CustomValue $fresh */
        $fresh = $table->getValueModel($row->id);
        return $fresh;
    }

    /**
     * @param array<string, mixed> $rules
     */
    protected function newRun(CustomValue $row, LoginUser $agent, array $rules): AiAgentRun
    {
        return AiAgentRun::start([
            'source' => AiAgentRun::SOURCE_PLUGIN,
            'table_name' => static::TABLE,
            'record_id' => intval($row->id),
            'requested_user_id' => intval($this->admin()->base_user_id),
            'agent_user_id' => intval($agent->base_user_id),
            'mode' => AiAgentRun::MODE_MCP,
            'write_rules' => $rules,
        ]);
    }

    /**
     * @param array<string, mixed> $proposal
     * @return array<string, mixed>
     */
    protected function check(AiAgentRun $run, LoginUser $agent, array $proposal): array
    {
        return AiAgentRunner::actingAs($agent, function () use ($run, $proposal) {
            $record = AiAgentRunner::record($run);
            $this->assertNotNull($record, 'the user of the AI reads the row');
            return AiAgentPlans::check($run, $record, $proposal + ['updated_at' => $record->updated_at?->format('Y-m-d H:i:s')]);
        });
    }

    /**
     * @param array<string, mixed> $proposal
     */
    protected function errorsOf(AiAgentRun $run, LoginUser $agent, array $proposal): string
    {
        try {
            $this->check($run, $agent, $proposal);
        } catch (AiPlanException $e) {
            return $e->getMessage();
        }
        $this->fail('the plan was taken: ' . json_encode($proposal));
    }

    public function testAPlanIsCheckedKeptWrittenAndUndone(): void
    {
        $row = $this->row();
        $agent = AiAgentUsers::create('AI agent (plans)');
        $run = $this->newRun($row, $agent, ['columns' => ['text', 'select'], 'comment' => true]);

        $plan = $this->check($run, $agent, [
            'values' => [['column' => 'text', 'value' => 'a draft'], ['column' => 'select', 'value' => 'bar']],
            'comment' => '★引き継ぎ★ 確かめること：日付',
            'summary' => 'A summary',
            'references' => [['table' => static::TABLE, 'id' => $row->id]],
        ]);
        $this->assertSame([
            ['column' => 'text', 'label' => 'text', 'before' => 'before', 'after' => 'a draft'],
            ['column' => 'select', 'label' => 'select', 'before' => 'foo', 'after' => 'bar'],
        ], $plan['values']);

        // kept with the confirmation of the person: another plan, another confirmation
        $admin = intval($this->admin()->base_user_id);
        $confirmation = AiAgentPlans::keep($run, $plan, $admin);
        $this->assertSame(AiAgentPlans::confirmationOf($run, $plan, $admin), $confirmation);
        $this->assertNotSame($confirmation, AiAgentPlans::confirmationOf($run, ['values' => []] + $plan, $admin));
        $this->assertNotSame($confirmation, AiAgentPlans::confirmationOf($run, $plan, $admin + 1));

        $operationLogs = \DB::table(strval(config('admin.database.operation_log_table') ?: 'admin_operation_log'));
        $lastLog = intval((clone $operationLogs)->max('id'));
        $written = AiAgentPlans::write($run->refresh(), $agent);
        $this->assertSame(['text', 'select'], $written['written']);
        $this->assertNotNull($written['comment_id']);

        $fresh = CustomTable::getEloquent(static::TABLE)->getValueModel($row->id);
        $this->assertSame('a draft', $fresh->getValue('text'));
        $this->assertSame('bar', $fresh->getValue('select'));
        $run->refresh();
        $this->assertSame(AiAgentRun::DONE, $run->status);
        $this->assertSame(['text' => 'before', 'select' => 'foo'], $run->beforeValues());
        $this->assertNotNull($run->written_at);
        $this->assertSame($written['comment_id'], $run->comment_id);

        // the comment: by the user of the AI, on the row
        $comment = getModelName(SystemTableName::COMMENT)::query()->find($run->comment_id);
        $this->assertNotNull($comment);
        $this->assertSame(intval($row->id), intval($comment->parent_id));
        $this->assertSame('★引き継ぎ★ 確かめること：日付', $comment->getValue('comment_detail'));
        $this->assertSame(intval($agent->base_user_id), intval($comment->created_user_id));

        // marked "ai": the change history, the operation log (with who asked)
        if (AiVia::tableHasColumn('revisions')) {
            $revision = \DB::table('revisions')->where('revisionable_type', $fresh->getMorphClass())->where('revisionable_id', $row->id)->orderByDesc('id')->first();
            if (isset($revision)) {
                $this->assertSame(AiVia::AI, $revision->via);
            }
        }
        LogWriter::flush();
        $log = (clone $operationLogs)->where('id', '>', $lastLog)->where('path', 'ai_agent/runs/' . $run->id . '/write')->first();
        $this->assertNotNull($log);
        $input = json_decode(strval($log->input), true);
        $this->assertSame($admin, $input['requested_user_id']);
        $this->assertSame(['text', 'select'], $input['columns']);
        $this->assertStringNotContainsString('a draft', strval($log->input), 'never the values');
        // the request is not marked any more
        $this->assertNull(AiVia::of());

        // written once
        try {
            AiAgentPlans::write($run, $agent);
            $this->fail('written twice');
        } catch (AiPlanException $e) {
            $this->assertSame('finished', $e->reason);
        }

        // a person changed one column meanwhile: the undo leaves it
        $fresh->setValue('select', 'baz');
        $fresh->save();
        $undone = AiAgentPlans::undo($run->refresh(), $this->admin());
        $this->assertSame(['text'], $undone['restored']);
        $this->assertSame(['select'], $undone['skipped']);
        $back = CustomTable::getEloquent(static::TABLE)->getValueModel($row->id);
        $this->assertSame('before', $back->getValue('text'));
        $this->assertSame('baz', $back->getValue('select'));
        $this->assertNotNull($run->refresh()->undone_at);
        try {
            AiAgentPlans::undo($run, $this->admin());
            $this->fail('undone twice');
        } catch (AiPlanException $e) {
            $this->assertSame('undone', $e->reason);
        }
    }

    public function testWhatIsNotWritten(): void
    {
        $row = $this->row();
        $agent = AiAgentUsers::create('AI agent (refused plans)');
        $textarea = CustomColumn::getEloquent('textarea', static::TABLE);
        $textarea->setOption(AiDataFilter::COLUMN_OPTION, '1');
        $textarea->save();
        System::clearCache();
        $run = $this->newRun($row, $agent, ['columns' => ['text', 'select', 'integer', 'textarea', 'select_table'], 'comment' => false]);

        $cases = [
            'not one of the columns this work may write' => ['values' => ['decimal' => 1]],
            'the table has no such column' => ['values' => ['textarea' => 'x']],
            'is not one of its choices' => ['values' => ['select' => 'qux']],
            'a masked value' => ['values' => ['text' => 'tel ' . AiMasking::MASK]],
            'is not written by an AI' => ['values' => ['select_table' => 1]],
            'this work does not write a comment' => ['values' => ['text' => 'x'], 'comment' => 'hello'],
            'one comment at most' => ['values' => ['text' => 'x'], 'comments' => ['a', 'b']],
            'Nothing to write' => ['values' => []],
            'values.integer' => ['values' => ['integer' => 'not a number']],
        ];
        foreach ($cases as $expected => $proposal) {
            $this->assertStringContainsString($expected, $this->errorsOf($run, $agent, $proposal), $expected);
        }

        // a long comment, when the work may write one
        $withComment = $this->newRun($row, $agent, ['columns' => [], 'comment' => true]);
        $this->assertStringContainsString('at most ' . AiAgentPlans::COMMENT_LENGTH, $this->errorsOf($withComment, $agent, ['comment' => str_repeat('a', AiAgentPlans::COMMENT_LENGTH + 1)]));

        // the row changed after it was read
        try {
            AiAgentRunner::actingAs($agent, function () use ($run) {
                $record = AiAgentRunner::record($run);
                return AiAgentPlans::check($run, $record, ['values' => ['text' => 'x'], 'updated_at' => '2000-01-01 00:00:00']);
            });
            $this->fail('a row changed since read was written');
        } catch (AiPlanException $e) {
            $this->assertSame('changed', $e->reason);
        }

        // nothing was written
        $this->assertSame('before', CustomTable::getEloquent(static::TABLE)->getValueModel($row->id)->getValue('text'));
    }

    public function testTheAiAgentMustBeAllowedToEditTheRow(): void
    {
        $row = $this->row();
        $agent = AiAgentUsers::create('AI agent (read only)');
        $table = CustomTable::getEloquent(static::TABLE);
        $table->setOption('all_user_editable_flg', '0');
        $table->save();
        System::clearCache();
        $run = $this->newRun($row, $agent, ['columns' => ['text'], 'comment' => false]);
        try {
            $this->check($run, $agent, ['values' => ['text' => 'x']]);
            $this->fail('a row the AI may not edit was planned');
        } catch (AiPlanException $e) {
            $this->assertSame('no_permission', $e->reason);
        }
    }
}
