<?php

namespace Exceedone\Exment\Services\Automation;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\WorkflowStatus;

/**
 * What a flow names that is not on the site (ISS00165): a table, a column of it, a status of a
 * workflow. FlowDefinition checks the form of a flow only; this is checked when a flow is kept,
 * so a flow naming a table that is not there is not saved (it would fail at each run with a
 * message that does not say why).
 */
class FlowReferences
{
    /**
     * The problems as sentences (empty: everything named is there). The flow is valid
     * (FlowDefinition::errors() empty).
     *
     * @param array<string, mixed> $flow
     * @return array<int, string>
     */
    public static function problems(array $flow): array
    {
        $problems = [];
        $trigger = (array) ($flow['trigger'] ?? []);
        $triggerTable = null;
        if (($trigger['type'] ?? null) !== 'schedule') {
            $triggerTable = static::table(strval($trigger['table'] ?? ''), $problems);
        }
        if (($trigger['type'] ?? null) === 'workflow') {
            foreach ((array) ($trigger['statuses'] ?? []) as $status) {
                if (strval($status) !== 'start' && WorkflowStatus::query()->find(intval($status)) === null) {
                    $problems[] = strval(exmtrans('automation.error.no_status', ['status' => strval($status)]));
                }
            }
        }

        foreach (array_values((array) ($flow['actions'] ?? [])) as $i => $action) {
            $here = [];
            switch ($action['type'] ?? null) {
                case 'update_value':
                    if (isset($triggerTable)) {
                        static::columns($triggerTable, (array) ($action['values'] ?? []), $here);
                    }
                    break;
                case 'create_record':
                    $table = static::table(strval($action['table'] ?? ''), $here);
                    if (isset($table)) {
                        static::columns($table, (array) ($action['values'] ?? []), $here);
                    }
                    break;
                case 'notify':
                    $here = array_merge($here, NotifyAction::problems($action, $triggerTable));
                    break;
            }
            foreach ($here as $problem) {
                $problems[] = strval(exmtrans('automation.error.action_prefix', ['n' => $i + 1, 'message' => $problem]));
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * @param array<int, string> $problems
     */
    protected static function table(string $name, array &$problems): ?CustomTable
    {
        $table = $name !== '' ? CustomTable::getEloquent($name) : null;
        if (!isset($table)) {
            $problems[] = strval(exmtrans('automation.error.no_table', ['table' => $name]));
            return null;
        }
        return $table;
    }

    /**
     * @param array<mixed> $values column => template
     * @param array<int, string> $problems
     */
    protected static function columns(CustomTable $table, array $values, array &$problems): void
    {
        foreach (array_keys($values) as $column) {
            if (CustomColumn::getEloquent(strval($column), $table) === null) {
                $problems[] = strval(exmtrans('automation.error.no_column', ['column' => strval($column), 'table' => strval($table->table_view_name)]));
            }
        }
    }
}
