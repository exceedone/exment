<?php

namespace Exceedone\Exment\Services\ChangeApproval;

use Exceedone\Exment\Model\ChangeApprovalRule;
use Exceedone\Exment\Model\ChangeSet;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Features;

/**
 * The approval of the changes of the settings (ISS03149): the feature, and the rules that say
 * which changes wait for an approval.
 *
 * Stage 1 (8.0.x): the changes MCP makes (the 7 tools that make tables, columns, views, menus,
 * relations, workflows and notifications) become a draft (a change set) while the feature is on
 * and a rule asks for it; a system administrator approves or rejects it on the pages of Exment.
 * While the feature is off, nothing changes: MCP makes them at once, as before.
 *
 * The rules: one for all the tables (the changes of AI need an approval; made by the migration),
 * and one a table that lets that table through (required false) or not. The nearest that matches
 * an item wins: a rule of its table over a rule of all the tables (ruleOf()).
 */
class ChangeApproval
{
    public const FEATURE = 'change_approval';

    /** How long a draft waits for a decision (days). */
    public const EXPIRES_DAYS = 14;

    public static function enabled(): bool
    {
        return Features::enabled(static::FEATURE) && ChangeSet::tableExists();
    }

    /**
     * The rules that ask for an approval of these items (none: the change is made at once).
     *
     * @param array<int, array<string, mixed>> $items each with kind, op, table_name
     * @param string $source ai, people, import
     * @return array<int, ChangeApprovalRule>
     */
    public static function rulesFor(array $items, string $source): array
    {
        if (!static::enabled()) {
            return [];
        }
        $rules = ChangeApprovalRule::query()->where('active', true)->orderBy('id')->get();
        $tableIds = [];
        foreach ($items as $item) {
            $name = $item['table_name'] ?? null;
            if (is_string($name) && $name !== '' && !array_key_exists($name, $tableIds)) {
                $table = CustomTable::getEloquent($name);
                $tableIds[$name] = $table instanceof CustomTable ? intval($table->id) : null;
            }
        }
        $found = [];
        foreach ($items as $item) {
            $name = $item['table_name'] ?? null;
            $tableId = is_string($name) ? ($tableIds[$name] ?? null) : null;
            $system = !is_string($name) || $name === '';
            $rule = static::ruleOf($rules, strval($item['kind'] ?? ''), strval($item['op'] ?? ''), $source, $tableId, $system);
            if (isset($rule) && $rule->required) {
                $found[$rule->id] = $rule;
            }
        }
        return array_values($found);
    }

    /**
     * The rule of one item, the nearest first: a rule of its table (the table of a new table is not
     * there yet: the rules of all the tables), a rule of the settings of no table when the item is
     * of no table, then a rule of all the tables. Among the rules of one scope: the oldest that
     * matches (the rules come sorted by id).
     *
     * @param \Illuminate\Support\Collection<int, ChangeApprovalRule> $rules
     * @param bool $system the item is of no table (a setting of the system)
     */
    protected static function ruleOf(\Illuminate\Support\Collection $rules, string $kind, string $op, string $source, ?int $tableId, bool $system = false): ?ChangeApprovalRule
    {
        $rules = $rules->sortBy('id')->values();
        if (isset($tableId)) {
            foreach ($rules as $rule) {
                if ($rule->scope === ChangeApprovalRule::SCOPE_TABLE && intval($rule->custom_table_id) === $tableId && $rule->matches($kind, $op, $source)) {
                    return $rule;
                }
            }
        }
        if ($system) {
            foreach ($rules as $rule) {
                if ($rule->scope === ChangeApprovalRule::SCOPE_SYSTEM && $rule->matches($kind, $op, $source)) {
                    return $rule;
                }
            }
        }
        foreach ($rules as $rule) {
            if ($rule->scope === ChangeApprovalRule::SCOPE_ALL && $rule->matches($kind, $op, $source)) {
                return $rule;
            }
        }
        return null;
    }

    /**
     * The rule of all the tables for the changes of AI (made by the migration; made again when
     * missing): the oldest rule of all the tables that is for AI only (not just the first rule of
     * all the tables: a rule for people or imports is another one).
     */
    public static function aiRule(): ChangeApprovalRule
    {
        $rule = ChangeApprovalRule::query()->where('scope', ChangeApprovalRule::SCOPE_ALL)->orderBy('id')->get()
            ->first(fn (ChangeApprovalRule $rule) => $rule->isAiOnly());
        if ($rule instanceof ChangeApprovalRule) {
            return $rule;
        }
        $rule = new ChangeApprovalRule();
        $rule->fill([
            'scope' => ChangeApprovalRule::SCOPE_ALL,
            'required' => true,
            'sources' => [ChangeApprovalRule::SOURCE_AI],
            'approvers' => ['system_admin' => true],
            'self_approve' => false,
            'steps' => 1,
            'active' => true,
        ]);
        $rule->save();
        return $rule;
    }

    /**
     * The rules of a table (or of all the tables with a rule of their own) for the changes of AI
     * only, the oldest first: the tables let through of stage 1.
     *
     * @return \Illuminate\Support\Collection<int, ChangeApprovalRule>
     */
    protected static function aiTableRules(?CustomTable $table = null): \Illuminate\Support\Collection
    {
        $query = ChangeApprovalRule::query()->where('scope', ChangeApprovalRule::SCOPE_TABLE)->orderBy('id');
        if (isset($table)) {
            $query->where('custom_table_id', $table->id);
        }
        return $query->get()->filter(fn (ChangeApprovalRule $rule) => $rule->isAiOnly())->values();
    }

    /**
     * Whether the changes of AI on a table need an approval (the rule of the table for AI, else the
     * rule of all the tables).
     */
    public static function tableRequired(CustomTable $table): bool
    {
        $rule = static::aiTableRules($table)->first(fn (ChangeApprovalRule $rule) => $rule->active);
        if ($rule instanceof ChangeApprovalRule) {
            return $rule->required;
        }
        $all = static::aiRule();
        return $all->active && $all->required;
    }

    /**
     * Set whether the changes of AI on a table need an approval: the same as the rule of all the
     * tables removes the rule of the table. Only the rule of the table for AI: its other rules stay.
     * While the rule of all the tables is off, a table gets no rule of its own that asks for an
     * approval (it would go on asking, with the approval of the changes of AI turned off).
     */
    public static function setTableRequired(CustomTable $table, bool $required): void
    {
        $all = static::aiRule();
        $own = static::aiTableRules($table);
        // one rule a table: the oldest is kept
        $rule = $required === $all->required ? null : ($own->shift() ?? new ChangeApprovalRule());
        foreach ($own as $other) {
            $other->delete();
        }
        if (!isset($rule)) {
            return;
        }
        $rule->fill([
            'scope' => ChangeApprovalRule::SCOPE_TABLE,
            'custom_table_id' => $table->id,
            'required' => $required,
            'sources' => [ChangeApprovalRule::SOURCE_AI],
            'approvers' => ['system_admin' => true],
            'self_approve' => $all->self_approve,
            'steps' => 1,
            'active' => true,
        ]);
        $rule->save();
    }

    /**
     * The tables let through: the changes of AI on them need no approval.
     *
     * @return array<int, int> the ids of the tables
     */
    public static function exemptTableIds(): array
    {
        return static::aiTableRules()->filter(fn (ChangeApprovalRule $rule) => $rule->active && !$rule->required)
            ->map(fn (ChangeApprovalRule $rule) => intval($rule->custom_table_id))->unique()->values()->all();
    }

    /**
     * Save the rule of all the tables for the changes of AI (the page of the rules): whether they
     * need an approval, and whether the one who asked may approve too. The rules of the tables for
     * AI follow the choice of who approves; no other rule is changed.
     */
    public static function saveAiRule(bool $active, bool $selfApprove): ChangeApprovalRule
    {
        $rule = static::aiRule();
        $rule->active = $active;
        $rule->required = true;
        $rule->self_approve = $selfApprove;
        $rule->save();
        foreach (static::aiTableRules() as $own) {
            if ($own->self_approve !== $selfApprove) {
                $own->self_approve = $selfApprove;
                $own->save();
            }
        }
        return $rule;
    }

    /**
     * Whether the one who asked for a change set may approve it too: every rule that asked for
     * the approval allows it.
     */
    public static function selfApproveAllowed(ChangeSet $set): bool
    {
        $ids = array_map('intval', (array) ($set->rule_ids ?? []));
        if (count($ids) === 0) {
            return static::aiRule()->self_approve;
        }
        $rules = ChangeApprovalRule::query()->whereIn('id', $ids)->get();
        if ($rules->isEmpty()) {
            return static::aiRule()->self_approve;
        }
        return $rules->every(fn (ChangeApprovalRule $rule) => $rule->self_approve);
    }
}
