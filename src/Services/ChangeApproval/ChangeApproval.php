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
 * and one a table that lets that table through (required false) or not. The strictest that
 * matches an item wins: a table rule over the rule of all the tables.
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
            $rule = static::ruleOf($rules, strval($item['kind'] ?? ''), strval($item['op'] ?? ''), $source, $tableId);
            if (isset($rule) && $rule->required) {
                $found[$rule->id] = $rule;
            }
        }
        return array_values($found);
    }

    /**
     * The rule of one item: a rule of its table first (the table of a new table is not there yet:
     * the rule of all the tables), then the rule of all the tables.
     *
     * @param \Illuminate\Support\Collection<int, ChangeApprovalRule> $rules
     */
    protected static function ruleOf(\Illuminate\Support\Collection $rules, string $kind, string $op, string $source, ?int $tableId): ?ChangeApprovalRule
    {
        if (isset($tableId)) {
            foreach ($rules as $rule) {
                if ($rule->scope === ChangeApprovalRule::SCOPE_TABLE && intval($rule->custom_table_id) === $tableId && $rule->matches($kind, $op, $source)) {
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

    /** The rule of all the tables for the changes of AI (made by the migration; made again when missing). */
    public static function aiRule(): ChangeApprovalRule
    {
        $rule = ChangeApprovalRule::query()->where('scope', ChangeApprovalRule::SCOPE_ALL)->orderBy('id')->first();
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
     * Whether the changes of AI on a table need an approval (the rule of the table, else the rule
     * of all the tables).
     */
    public static function tableRequired(CustomTable $table): bool
    {
        $rule = ChangeApprovalRule::query()->where('scope', ChangeApprovalRule::SCOPE_TABLE)->where('custom_table_id', $table->id)->where('active', true)->first();
        if ($rule instanceof ChangeApprovalRule) {
            return $rule->required;
        }
        $all = static::aiRule();
        return $all->active && $all->required;
    }

    /**
     * Set whether the changes of AI on a table need an approval: the same as the rule of all the
     * tables removes the rule of the table.
     */
    public static function setTableRequired(CustomTable $table, bool $required): void
    {
        $all = static::aiRule();
        $query = ChangeApprovalRule::query()->where('scope', ChangeApprovalRule::SCOPE_TABLE)->where('custom_table_id', $table->id);
        if ($required === ($all->active && $all->required)) {
            $query->delete();
            return;
        }
        $rule = $query->first() ?? new ChangeApprovalRule();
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
