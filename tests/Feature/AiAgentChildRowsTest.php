<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\FakeAiProvider;
use Exceedone\Exment\Services\AiAgent\AiAgentChildren;
use Exceedone\Exment\Services\AiAgent\AiAgentPlans;
use Exceedone\Exment\Services\AiAgent\AiAgentReview;
use Exceedone\Exment\Services\AiAgent\AiAgentRunner;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\AiAgent\AiPlanException;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Queue;

/**
 * BYO AI (ISS03067, stage 3): an AI worker adds rows to a child table of the row of its work. The
 * parent and the tables are those Exment decides (the child tables, one to many, of the columns the
 * AI worker may write); the rows are checked as the other values of a plan, saved as drafts (nobody
 * told until a person saves them), and undo deletes those still drafts.
 */
class AiAgentChildRowsTest extends FeatureTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    protected const PARENT = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
    protected const CHILD = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;
    protected const CHILD_2 = 'child_table_2';

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->initAllTest();
        $this->kept = ['exment.features_locked' => config('exment.features_locked'), 'exment.ai_enable' => config('exment.ai_enable'), 'exment.ai_agent' => config('exment.ai_agent')];
        config(['exment.features_locked' => '', 'exment.ai_enable' => true]);
        Features::save([AiAgents::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        AiAgentUsers::forget();
        AiMasking::reset();
        AiProviders::reset();
        $this->be($this->admin());
    }

    protected function tearDown(): void
    {
        AiProviders::reset();
        Features::save([AiAgents::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        Features::reset();
        config($this->kept);
        parent::tearDown();
    }

    protected function admin(): LoginUser
    {
        return LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail();
    }

    /** The first row of the parent table; the parent and child tables opened to all users (the transaction puts them back). */
    protected function parentRow(): CustomValue
    {
        foreach ([static::PARENT, static::CHILD, static::CHILD_2] as $name) {
            $table = CustomTable::getEloquent($name);
            $table->setOption('all_user_editable_flg', '1');
            $table->setOption('all_user_viewable_flg', '1');
            $table->save();
        }
        System::clearCache();
        System::clearRequestSession();
        /** @var CustomValue $row */
        $row = CustomTable::getEloquent(static::PARENT)->getValueModel()->query()->orderBy('id')->firstOrFail();
        return $row;
    }

    /**
     * @param array<string, mixed> $rules
     */
    protected function newRun(CustomValue $row, LoginUser $agent, array $rules): AiAgentRun
    {
        return AiAgentRun::start([
            'source' => AiAgentRun::SOURCE_PLUGIN,
            'table_name' => static::PARENT,
            'record_id' => intval($row->id),
            'requested_user_id' => intval($this->admin()->base_user_id),
            'agent_user_id' => intval($agent->base_user_id),
            'mode' => AiAgentRun::MODE_MCP,
            'write_rules' => $rules + ['columns' => [], 'comment' => false],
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
            return AiAgentPlans::check($run, $record, $proposal + ['values' => [], 'updated_at' => $record->updated_at?->format('Y-m-d H:i:s')]);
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

    /**
     * @return \Illuminate\Support\Collection<int, CustomValue>
     */
    protected function childrenOf(CustomValue $row)
    {
        return CustomTable::getEloquent(static::CHILD)->getValueModel()->newQueryWithoutScopes()
            ->where('parent_id', $row->id)->where('parent_type', static::PARENT)->whereNull('deleted_at')->orderBy('id')->get();
    }

    public function testTheChildTablesAreThoseOfTheColumnsChosen(): void
    {
        $agent = AiAgent::query()->create([
            'name' => 'Children',
            'write_columns' => [static::PARENT . '.text', static::CHILD . '.text', static::CHILD . '.odd_even', TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE_MANY_TO_MANY . '.text', TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL . '.text'],
        ]);
        $rules = $agent->rulesFor(static::PARENT);
        $this->assertSame(['text'], $rules['columns']);
        // only the child tables of a relation one to many (not n:n, not another table)
        $this->assertSame([static::CHILD => ['text', 'odd_even']], $rules['children']);
        $this->assertSame([], $agent->rulesFor(static::CHILD)['children'], 'a child has no children here');

        // a child table closed to AI is not one
        $child = CustomTable::getEloquent(static::CHILD);
        $child->setOption(AiDataFilter::TABLE_OPTION, AiDataFilter::ACCESS_NONE);
        $child->save();
        System::clearCache();
        $this->assertFalse(AiAgentChildren::isChildTable(static::PARENT, static::CHILD));
        $this->assertSame([], $agent->rulesFor(static::PARENT)['children']);
    }

    public function testRowsAreAddedAsDraftsAndUndone(): void
    {
        $row = $this->parentRow();
        $agent = AiAgentUsers::create('AI agent (children)');
        $run = $this->newRun($row, $agent, ['children' => [static::CHILD => ['text', 'odd_even']]]);
        $before = $this->childrenOf($row)->count();

        $plan = $this->check($run, $agent, ['children' => [
            ['values' => [['column' => 'text', 'value' => 'Reply draft 1'], ['column' => 'odd_even', 'value' => 'odd']]],
            ['table' => static::CHILD, 'values' => ['text' => 'Reply draft 2']],
        ]]);
        $this->assertSame(static::CHILD, $plan['children'][0]['table']);
        $this->assertSame([['column' => 'text', 'label' => 'text', 'value' => 'Reply draft 1'], ['column' => 'odd_even', 'label' => 'odd_even', 'value' => 'odd']], $plan['children'][0]['values']);
        $this->assertSame([], $plan['values']);

        AiAgentPlans::keep($run, $plan, intval($this->admin()->base_user_id));
        $written = AiAgentPlans::write($run->refresh(), $agent);
        $this->assertCount(2, $written['added']);

        $children = $this->childrenOf($row);
        $this->assertSame($before + 2, $children->count());
        /** @var CustomValue $first */
        $first = $children->firstWhere('id', $written['added'][0]['id']);
        $this->assertSame('Reply draft 1', $first->getValue('text'));
        // the parent is the row of the work; made by the user of the AI: a draft
        $this->assertSame(intval($row->id), intval($first->parent_id));
        $this->assertSame(intval($agent->base_user_id), intval($first->created_user_id));
        $this->assertTrue(AiAgentChildren::isDraft($first));
        // the ids are kept in the plan of the run
        $run->refresh();
        $this->assertSame(AiAgentRun::DONE, $run->status);
        $this->assertSame($written['added'], AiAgentPlans::addedOf($run->planArray()));

        // shown on the page of the row, marked as drafts
        $view = AiAgentReview::view($run, $row, false);
        $this->assertCount(2, $view['children']);
        $this->assertTrue($view['children'][0]['draft']);
        $this->assertTrue($view['can_undo']);

        // a person saves the second: no longer a draft, and that saving is told as a new row
        /** @var CustomValue $second */
        $second = CustomTable::getEloquent(static::CHILD)->getValueModel($written['added'][1]['id']);
        $proceeded = null;
        // read when the row is saved (updated_user_id is the person now, the values before still there)
        $second::updating(function ($model) use (&$proceeded) {
            $proceeded ??= AiAgentChildren::proceeded($model);
        });
        $second->setValue('text', 'Reply checked');
        $second->save();
        $this->assertTrue($proceeded, 'the first saving of a person after the AI');
        $this->assertFalse(AiAgentChildren::isDraft(CustomTable::getEloquent(static::CHILD)->getValueModel($second->id)));

        // undo: the draft deleted, the row a person saved kept
        $undone = AiAgentPlans::undo($run->refresh(), $this->admin());
        $this->assertSame([static::CHILD . ' #' . $written['added'][0]['id']], $undone['deleted']);
        $this->assertSame([static::CHILD . ' #' . $written['added'][1]['id']], $undone['kept']);
        $this->assertNull(CustomTable::getEloquent(static::CHILD)->getValueModel($written['added'][0]['id']));
        $this->assertNotNull(CustomTable::getEloquent(static::CHILD)->getValueModel($written['added'][1]['id']));
        $this->assertSame([static::CHILD . ' #' . $written['added'][1]['id']], AiAgentReview::view($run->refresh(), $row, false)['undo_kept']);
    }

    public function testADraftTellsNobody(): void
    {
        $row = $this->parentRow();
        $child = CustomTable::getEloquent(static::CHILD)->getValueModel();
        $child->setValue('text', 'quiet');
        $child->parent_id = $row->id;
        $child->parent_type = static::PARENT;
        $child->ai_draft(true);
        // the notification of the saving is off for a draft
        $this->assertFalse((function () {
            return $this->saved_notify;
        })->call($child));
        $child->save();
        $this->assertNotNull($child->id);
        // made by a person: not a draft of an AI
        $this->assertFalse(AiAgentChildren::isDraft($child));
    }

    public function testWhatIsNotAdded(): void
    {
        $row = $this->parentRow();
        $agent = AiAgentUsers::create('AI agent (refused children)');
        $text = CustomColumn::getEloquent('index_text', static::CHILD);
        $text->setOption(AiDataFilter::COLUMN_OPTION, '1');
        $text->save();
        System::clearCache();
        $run = $this->newRun($row, $agent, ['children' => [static::CHILD => ['text', 'odd_even', 'index_text']]]);
        $two = $this->newRun($row, $agent, ['children' => [static::CHILD => ['text'], static::CHILD_2 => ['text']]]);
        $none = $this->newRun($row, $agent, ['columns' => ['text']]);

        $cases = [
            'this work does not add rows' => [$none, ['children' => [['values' => ['text' => 'x']]]]],
            'not one of the tables this work adds rows to' => [$run, ['children' => [['table' => static::CHILD_2, 'values' => ['text' => 'x']]]]],
            'children[0].table: one of' => [$two, ['children' => [['values' => ['text' => 'x']]]]],
            'at most ' . AiAgentChildren::MAX_ROWS . ' rows' => [$run, ['children' => array_fill(0, AiAgentChildren::MAX_ROWS + 1, ['values' => ['text' => 'x']])]],
            'not one of the columns this work may write' => [$run, ['children' => [['values' => ['text' => 'x', 'integer' => 1]]]]],
            'the table has no such column' => [$run, ['children' => [['values' => ['text' => 'x', 'index_text' => 'y']]]]],
            'a masked value' => [$run, ['children' => [['values' => ['text' => 'tel ' . AiMasking::MASK]]]]],
            'children[0].values.text' => [$run, ['children' => [['values' => ['odd_even' => 'odd']]]]],
            'children[0].values: a list' => [$run, ['children' => [['values' => []]]]],
            'children: a list' => [$run, ['children' => ['table' => static::CHILD]]],
        ];
        foreach ($cases as $expected => [$theRun, $proposal]) {
            $this->assertStringContainsString($expected, $this->errorsOf($theRun, $agent, $proposal), $expected);
        }

        // a child table closed to AI since the work was made, or opened to be read only
        foreach ([AiDataFilter::ACCESS_NONE, AiDataFilter::ACCESS_READ] as $level) {
            $child = CustomTable::getEloquent(static::CHILD);
            $child->setOption(AiDataFilter::TABLE_OPTION, $level);
            $child->save();
            System::clearCache();
            $rows = ['children' => [['table' => static::CHILD, 'values' => ['text' => 'x']]]];
            $this->assertStringContainsString('this work does not add rows', $this->errorsOf($run, $agent, $rows), $level);
            $this->assertStringContainsString('not one of the tables this work adds rows to', $this->errorsOf($two, $agent, $rows), $level);
        }

        // nothing was added
        $this->assertSame(0, CustomTable::getEloquent(static::CHILD)->getValueModel()->newQueryWithoutScopes()->where('created_user_id', $agent->base_user_id)->count());
    }

    public function testTheServerAddsRowsToo(): void
    {
        Queue::fake();
        $row = $this->parentRow();
        $agent = AiAgentUsers::create('AI agent (server children)');
        $run = AiAgents::request($row, intval($agent->base_user_id), $this->admin(), ['mode' => AiAgentRun::MODE_SERVER, 'columns' => [], 'children' => [static::CHILD => ['text'], TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL => ['text']]]);
        $this->assertSame([static::CHILD => ['text']], $run->writeRules()['children'], 'only the child tables of the row');
        $fake = new FakeAiProvider([FakeAiProvider::answer([
            'summary' => 'A reply.',
            'values' => [],
            'comment' => '',
            'notes' => [],
            'children' => [['table' => static::CHILD, 'values' => [['column' => 'text', 'value' => 'Dear customer, ...']]]],
        ])]);
        AiProviders::fake($fake);

        AiAgentRunner::run($run->id);
        $run->refresh();
        $this->assertSame(AiAgentRun::DONE, $run->status, strval($run->reason) . ' ' . strval($run->error));
        $added = AiAgentPlans::addedOf($run->planArray());
        $this->assertCount(1, $added);
        /** @var CustomValue $child */
        $child = CustomTable::getEloquent(static::CHILD)->getValueModel($added[0]['id']);
        $this->assertSame('Dear customer, ...', $child->getValue('text'));
        $this->assertTrue(AiAgentChildren::isDraft($child));

        $request = $fake->requests[0];
        $this->assertSame(AiAgentRunner::outputSchema(true), $request->outputSchema);
        $this->assertStringContainsString('- table ' . static::CHILD, $request->system);
    }
}
