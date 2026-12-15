<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\ChangeApprovalRule;
use Exceedone\Exment\Model\ChangeSet;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\ChangeApproval\ChangeApproval;
use Exceedone\Exment\Services\ChangeApproval\ChangeSets;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The approval of the changes (ISS03149), stage 1: which rule is the rule of an item (the table,
 * the settings of no table, all the tables), which rule is the rule for AI when there are others,
 * that the rules of stage 1 change no other rule, and that a change set is taken once (of two
 * requests at the same time, of a decision and the expiry) and keeps no request once closed.
 */
class ChangeApprovalRuleTest extends ChangeApprovalTestBase
{
    /**
     * @param array<string, mixed> $values
     */
    protected function rule(array $values): ChangeApprovalRule
    {
        $rule = new ChangeApprovalRule();
        $rule->fill($values + ['scope' => ChangeApprovalRule::SCOPE_ALL, 'required' => true, 'approvers' => ['system_admin' => true], 'self_approve' => false, 'steps' => 1, 'active' => true]);
        $rule->save();
        return $rule;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, int> the ids of the rules that ask for an approval
     */
    protected function asked(array $items, string $source = ChangeApprovalRule::SOURCE_AI): array
    {
        return array_map(fn (ChangeApprovalRule $rule) => intval($rule->id), ChangeApproval::rulesFor($items, $source));
    }

    protected function table(): CustomTable
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    protected function changeSet(): ChangeSet
    {
        $set = new ChangeSet();
        $set->fill([
            'suuid' => short_uuid(),
            'title' => 'Chg rule test',
            'source' => ChangeSet::SOURCE_MCP,
            'source_detail' => 'create_table',
            'is_ai' => true,
            'author_user_id' => intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id),
            'status' => ChangeSet::DRAFT,
            'expires_at' => now()->addDays(ChangeApproval::EXPIRES_DAYS),
        ]);
        $set->setReplay(['tool' => 'create_table', 'args' => ['table' => 'chg_appr_new'], 'plan' => ['table' => 'chg_appr_new']]);
        $set->save();
        return $set;
    }

    public function testTheRuleForAiIsNotJustTheFirstRule(): void
    {
        // a rule of all the tables for people, older than the rule for AI
        ChangeApprovalRule::query()->delete();
        $people = $this->rule(['sources' => [ChangeApprovalRule::SOURCE_PEOPLE]]);
        $every = $this->rule(['sources' => null]);
        $ai = ChangeApproval::aiRule();
        $this->assertNotSame($people->id, $ai->id);
        $this->assertNotSame($every->id, $ai->id);
        $this->assertSame([ChangeApprovalRule::SOURCE_AI], $ai->sources);
        $this->assertSame($ai->id, ChangeApproval::aiRule()->id, 'the same one each time');

        // the rules of stage 1 saved: the rule for AI and the rules of the tables for AI only
        $table = $this->table();
        $tablePeople = $this->rule(['scope' => ChangeApprovalRule::SCOPE_TABLE, 'custom_table_id' => $table->id, 'sources' => [ChangeApprovalRule::SOURCE_PEOPLE]]);
        ChangeApproval::setTableRequired($table, false);
        ChangeApproval::saveAiRule(true, true);
        $this->assertTrue(ChangeApproval::aiRule()->self_approve);
        $this->assertSame([true], ChangeApprovalRule::query()->where('scope', ChangeApprovalRule::SCOPE_TABLE)->get()->filter(fn (ChangeApprovalRule $rule) => $rule->isAiOnly())->map(fn (ChangeApprovalRule $rule) => $rule->self_approve)->values()->all(), 'the table let through follows');
        foreach ([$people, $every, $tablePeople] as $other) {
            $other->refresh();
            $this->assertFalse($other->self_approve, 'another rule is not changed');
            $this->assertTrue($other->active);
        }
        ChangeApproval::saveAiRule(false, false);
        $this->assertFalse(ChangeApproval::aiRule()->active);
        $this->assertTrue($people->refresh()->active);
        $this->assertTrue($every->refresh()->active);
    }

    public function testTheRuleOfATableForAiLeavesItsOtherRules(): void
    {
        $table = $this->table();
        $item = [['kind' => 'column', 'op' => 'create', 'table_name' => $table->table_name]];
        $all = ChangeApproval::aiRule();
        $people = $this->rule(['scope' => ChangeApprovalRule::SCOPE_TABLE, 'custom_table_id' => $table->id, 'sources' => [ChangeApprovalRule::SOURCE_PEOPLE]]);
        $this->assertTrue(ChangeApproval::tableRequired($table), 'a rule of the table for people says nothing of AI');
        $this->assertSame([$all->id], $this->asked($item));
        $this->assertSame([], ChangeApproval::exemptTableIds());

        ChangeApproval::setTableRequired($table, false);
        $this->assertFalse(ChangeApproval::tableRequired($table));
        $this->assertSame([intval($table->id)], ChangeApproval::exemptTableIds());
        $this->assertSame([], $this->asked($item));
        $this->assertSame([$people->id], $this->asked($item, ChangeApprovalRule::SOURCE_PEOPLE));

        // back as all the tables: the rule for AI of the table goes, the other stays
        ChangeApproval::setTableRequired($table, true);
        $this->assertTrue(ChangeApproval::tableRequired($table));
        $this->assertSame([$people->id], ChangeApprovalRule::query()->where('scope', ChangeApprovalRule::SCOPE_TABLE)->pluck('id')->all());
        $this->assertSame([$all->id], $this->asked($item));

        // the rule of all the tables off: a table not let through gets no rule that still asks
        $all->update(['active' => false]);
        ChangeApproval::setTableRequired($table, true);
        $this->assertFalse(ChangeApproval::tableRequired($table));
        $this->assertSame([], $this->asked($item));
        $this->assertSame([$people->id], ChangeApprovalRule::query()->where('scope', ChangeApprovalRule::SCOPE_TABLE)->pluck('id')->all());
        // a table let through stays so (for when the rule is on again)
        ChangeApproval::setTableRequired($table, false);
        $all->update(['active' => true]);
        $this->assertFalse(ChangeApproval::tableRequired($table));
        $this->assertSame([], $this->asked($item));
    }

    public function testTheRuleOfTheSettingsOfNoTable(): void
    {
        $all = ChangeApproval::aiRule();
        $table = $this->table();
        $menu = [['kind' => 'menu', 'op' => 'create', 'table_name' => null]];
        $new = [['kind' => 'table', 'op' => 'create', 'table_name' => 'chg_appr_new']];
        $column = [['kind' => 'column', 'op' => 'create', 'table_name' => $table->table_name]];
        $this->assertSame([$all->id], $this->asked($menu), 'no rule of the settings of no table: the rule of all the tables');

        // a rule of the settings of no table lets them through: nearer than the rule of all the tables
        $system = $this->rule(['scope' => ChangeApprovalRule::SCOPE_SYSTEM, 'required' => false, 'sources' => [ChangeApprovalRule::SOURCE_AI]]);
        $this->assertSame([], $this->asked($menu));
        $this->assertSame([$all->id], $this->asked($new), 'a new table is of a table (not there yet)');
        $this->assertSame([$all->id], $this->asked($column));
        $this->assertSame([$all->id], $this->asked(array_merge($menu, $column)));

        // and asks for one where all the tables do not
        $system->update(['required' => true]);
        $all->update(['active' => false]);
        $this->assertSame([$system->id], $this->asked($menu));
        $this->assertSame([], $this->asked($column));
        $this->assertSame([], $this->asked($menu, ChangeApprovalRule::SOURCE_PEOPLE));
    }

    public function testAChangeSetIsTakenOnce(): void
    {
        $set = $this->changeSet();
        /** @var ChangeSet $first */
        $first = ChangeSet::query()->findOrFail($set->id);
        /** @var ChangeSet $second */
        $second = ChangeSet::query()->findOrFail($set->id);
        $this->assertTrue($first->claim(ChangeSet::OPEN, ['status' => ChangeSet::REJECTED, 'decision_note' => 'first', 'replay' => null]));
        // the other request still holds the draft it read
        $this->assertSame(ChangeSet::DRAFT, $second->status);
        $this->assertFalse($second->claim(ChangeSet::OPEN, ['status' => ChangeSet::APPROVED, 'decision_note' => 'second']));
        $this->assertSame(ChangeSet::REJECTED, $second->status, 'as the row now');
        $row = ChangeSet::query()->findOrFail($set->id);
        $this->assertSame(ChangeSet::REJECTED, $row->status);
        $this->assertSame('first', $row->decision_note);
        $this->assertNull($row->getRawOriginal('replay'));
        $this->assertSame([], $row->replayData());
    }

    public function testTheExpiryTakesOnlyWhatStillWaits(): void
    {
        // what waited too long before the test
        ChangeSets::expire();
        $waiting = $this->changeSet();
        $decided = $this->changeSet();
        $fresh = $this->changeSet();
        ChangeSet::query()->whereIn('id', [$waiting->id, $decided->id])->update(['expires_at' => now()->subDay()]);
        $this->assertTrue($waiting->refresh()->overdue());
        $this->assertFalse($fresh->overdue());
        // decided by a person in between
        $this->assertTrue($decided->claim(ChangeSet::OPEN, ['status' => ChangeSet::WITHDRAWN, 'replay' => null]));

        $this->assertSame(1, ChangeSets::expire());
        $this->assertSame(0, ChangeSets::expire());
        $waiting->refresh();
        $this->assertSame(ChangeSet::EXPIRED, $waiting->status);
        $this->assertNull($waiting->getRawOriginal('replay'), 'the request is not kept once it is closed');
        $this->assertSame(ChangeSet::WITHDRAWN, $decided->refresh()->status);
        $fresh->refresh();
        $this->assertSame(ChangeSet::DRAFT, $fresh->status);
        $this->assertSame('create_table', $fresh->replayData()['tool'], 'kept while it waits');
        // an expired one is not taken by a decision that read it before
        $this->assertFalse($waiting->claim(ChangeSet::OPEN, ['status' => ChangeSet::APPROVED]));
    }
}
