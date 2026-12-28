<?php

namespace Exceedone\Exment\Services\Mcp;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\WorkflowCommentType;
use Exceedone\Exment\Enums\WorkflowNextType;
use Exceedone\Exment\Enums\WorkflowTargetSystem;
use Exceedone\Exment\Enums\WorkflowType;
use Exceedone\Exment\Enums\WorkflowWorkTargetType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowTable;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Storage\ValueKey;

/**
 * A workflow of one table made from the MCP server, as a table is (TableBuilder): first the plan
 * (plan_workflow: checked, nothing made), shown to the person; then add_workflow with the same
 * request and the confirmation of the plan. The statuses in order (the first is the start), an
 * action from each status to the next and, from the statuses in the middle, one back to the
 * start; who acts on each status: users, organizations, a user or organization column of the
 * table, or the user who made the row. Made as a template carries a workflow (Workflow::importTemplate)
 * and active for the table. Kept in the operation log.
 */
class WorkflowBuilder
{
    public const MIN_STEPS = 2;
    public const MAX_STEPS = 10;
    public const MAX_ACTORS = 20;

    /**
     * The request as a plan (a ToolError says what is wrong).
     *
     * @param array<string, mixed> $args
     * @return array{table: string, name: string, approve: string, return: string, steps: array<int, array{name: string, actors: array<int, array{type: string, name: string}>}>}
     */
    public static function plan(CustomTable $table, array $args): array
    {
        if (in_array($table->table_name, SystemTableName::arrays(), true)) {
            throw new ToolError('Workflows are made here for the tables made by people, not for the tables of the system.');
        }
        if (WorkflowTable::query()->where('custom_table_id', $table->id)->where('active_flg', true)->exists()) {
            throw new ToolError("The table \"{$table->table_name}\" has an active workflow already: a table has one, and a workflow that is there is not changed here.");
        }
        $name = trim(strval($args['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 40) {
            throw new ToolError('name: 1 to 40 characters.');
        }
        if (Workflow::withTrashed()->where('workflow_view_name', $name)->exists()) {
            throw new ToolError("There is a workflow \"$name\" already: give the new workflow another name.");
        }
        $ja = \App::getLocale() === 'ja';
        $approve = static::label($args['approve_label'] ?? null, $ja ? '進める' : 'Approve', 'approve_label');
        $return = static::label($args['return_label'] ?? null, $ja ? '差し戻す' : 'Return', 'return_label');
        if ($approve === $return) {
            throw new ToolError('approve_label and return_label: two different names.');
        }

        $steps = $args['steps'] ?? null;
        if (!is_array($steps) || count($steps) < static::MIN_STEPS || count($steps) > static::MAX_STEPS) {
            throw new ToolError('steps: ' . static::MIN_STEPS . ' to ' . static::MAX_STEPS . ' statuses in order (the first is the start).');
        }
        $steps = array_values($steps);
        $out = [];
        $last = count($steps) - 1;
        foreach ($steps as $i => $step) {
            $step = is_array($step) ? $step : [];
            $stepName = trim(str_replace(["\r", "\n"], ' ', strval($step['name'] ?? '')));
            if ($stepName === '' || mb_strlen($stepName) > 30 || $stepName === Define::WORKFLOW_START_KEYNAME) {
                throw new ToolError("steps[$i].name: 1 to 30 characters (not \"" . Define::WORKFLOW_START_KEYNAME . '").');
            }
            if (in_array($stepName, array_column($out, 'name'), true)) {
                throw new ToolError("steps[$i].name: \"$stepName\" twice: each status has its own name.");
            }
            if (array_key_exists('role_groups', $step) && count((array) $step['role_groups']) > 0) {
                throw new ToolError("steps[$i].role_groups: the workflows of Exment are not given to role groups: name users, organizations or a user / organization column of the table.");
            }
            // the last status ends the workflow: nobody acts on it
            $actors = $i === $last ? [] : static::actors($table, $step, "steps[$i]");
            if ($i !== $last && count($actors) === 0) {
                throw new ToolError("steps[$i]: who acts on this status: users, organizations, columns or created_user.");
            }
            $out[] = ['name' => $stepName, 'actors' => $actors];
        }
        return ['table' => strval($table->table_name), 'name' => $name, 'approve' => $approve, 'return' => $return, 'steps' => $out];
    }

    /**
     * @param mixed $value
     */
    protected static function label($value, string $default, string $key): string
    {
        $label = trim(strval($value ?? ''));
        if ($label === '') {
            return $default;
        }
        if (mb_strlen($label) > 30) {
            throw new ToolError("$key: 1 to 30 characters.");
        }
        return $label;
    }

    /**
     * Who acts on a status, checked: users (by user_code or email), organizations (by
     * organization_code or name), columns of the table of type user or organization, the user
     * who made the row.
     *
     * @param array<string, mixed> $step
     * @return array<int, array{type: string, name: string}>
     */
    protected static function actors(CustomTable $table, array $step, string $key): array
    {
        $actors = [];
        foreach (array_values((array) ($step['users'] ?? [])) as $j => $user) {
            $actors[] = ['type' => 'user', 'name' => static::userCode($user, "$key.users[$j]")];
        }
        foreach (array_values((array) ($step['organizations'] ?? [])) as $j => $organization) {
            $actors[] = ['type' => 'organization', 'name' => static::organizationCode($organization, "$key.organizations[$j]")];
        }
        foreach (array_values((array) ($step['columns'] ?? [])) as $j => $column) {
            $actors[] = ['type' => 'column', 'name' => static::userColumn($table, $column, "$key.columns[$j]")];
        }
        if (boolval($step['created_user'] ?? false)) {
            $actors[] = ['type' => 'created_user', 'name' => 'created_user'];
        }
        if (count($actors) > static::MAX_ACTORS) {
            throw new ToolError("$key: at most " . static::MAX_ACTORS . ' who act on one status.');
        }
        return array_values(array_unique($actors, SORT_REGULAR));
    }

    /**
     * The user_code of a user named by its user_code or email.
     *
     * @param mixed $value
     */
    public static function userCode($value, string $key): string
    {
        $name = trim(strval(is_scalar($value) ? $value : ''));
        $user = $name === '' ? null : getModelName(SystemTableName::USER)::query()
            ->where(function ($query) use ($name) {
                $query->where(ValueKey::of(SystemTableName::USER, 'user_code'), $name)->orWhere(ValueKey::of(SystemTableName::USER, 'email'), $name);
            })->first();
        if (!isset($user)) {
            throw new ToolError("$key: no user \"$name\" (a user_code or an email of a user).");
        }
        return strval($user->getValue('user_code'));
    }

    /**
     * The organization_code of an organization named by its code or name.
     *
     * @param mixed $value
     */
    public static function organizationCode($value, string $key): string
    {
        $name = trim(strval(is_scalar($value) ? $value : ''));
        $organization = $name === '' ? null : getModelName(SystemTableName::ORGANIZATION)::query()
            ->where(function ($query) use ($name) {
                $query->where(ValueKey::of(SystemTableName::ORGANIZATION, 'organization_code'), $name)->orWhere(ValueKey::of(SystemTableName::ORGANIZATION, 'organization_name'), $name);
            })->first();
        if (!isset($organization)) {
            throw new ToolError("$key: no organization \"$name\" (an organization_code or a name of an organization).");
        }
        return strval($organization->getValue('organization_code'));
    }

    /**
     * The name of a column of the table of type user or organization.
     *
     * @param mixed $value
     */
    public static function userColumn(CustomTable $table, $value, string $key): string
    {
        $name = trim(strval(is_scalar($value) ? $value : ''));
        $column = $name === '' ? null : CustomColumn::getEloquent($name, $table);
        if (!$column instanceof CustomColumn || AiDataFilter::columnExcluded($column) || !in_array($column->column_type, [ColumnType::USER, ColumnType::ORGANIZATION], true)) {
            throw new ToolError("$key: the table has no column \"$name\" of type user or organization.");
        }
        return strval($column->column_name);
    }

    /**
     * Make the workflow of a plan, as a template carries it, active for its table, and keep it
     * in the operation log.
     *
     * @param array{table: string, name: string, approve: string, return: string, steps: array<int, array{name: string, actors: array<int, array{type: string, name: string}>}>} $plan
     */
    public static function add(CustomTable $table, array $plan, LoginUser $user): Workflow
    {
        $suuid = short_uuid();
        $steps = $plan['steps'];
        $last = count($steps) - 1;
        $statuses = [];
        foreach (array_slice($steps, 1) as $i => $step) {
            $done = $i + 1 === $last;
            $statuses[] = ['status_type' => '0', 'order' => strval($i), 'status_name' => $step['name'], 'datalock_flg' => $done ? '1' : '0', 'completed_flg' => $done ? '1' : '0'];
        }
        $actions = [];
        foreach ($steps as $i => $step) {
            if ($i === $last) {
                break;
            }
            $from = $i === 0 ? Define::WORKFLOW_START_KEYNAME : $step['name'];
            $authorities = array_map(fn ($actor) => static::authority($table, $actor), $step['actors']);
            $actions[] = static::action($plan['approve'], $from, $steps[$i + 1]['name'], $authorities);
            // back to the start, from a status in the middle
            if ($i > 0) {
                $actions[] = static::action($plan['return'], $from, Define::WORKFLOW_START_KEYNAME, $authorities);
            }
        }
        $json = [
            'suuid' => $suuid,
            'workflow_type' => WorkflowType::TABLE,
            'workflow_view_name' => $plan['name'],
            'start_status_name' => $steps[0]['name'],
            'setting_completed_flg' => '1',
            'options' => null,
            'workflow_tables' => [['active_flg' => '1', 'active_start_date' => null, 'active_end_date' => null, 'table_name' => $table->table_name]],
            'workflow_statuses' => $statuses,
            'workflow_actions' => $actions,
        ];
        \DB::transaction(function () use ($json) {
            Workflow::importTemplate($json, false);
        });
        System::clearCache();
        $workflow = Workflow::query()->where('suuid', $suuid)->first();
        if (!$workflow instanceof Workflow || !WorkflowTable::query()->where('workflow_id', $workflow->id)->where('active_flg', true)->exists()) {
            throw new ToolError('The workflow could not be made.');
        }
        TableBuilder::log('mcp/add_workflow', ['table' => $plan['table'], 'workflow' => $plan['name'], 'steps' => array_column($steps, 'name')], $user);
        \Exceedone\Exment\Services\SchemaUpdates::record(TableBuilder::OWNER, ['workflows' => [$suuid]]);
        return $workflow;
    }

    /**
     * An action as a template carries it: who does it (fixed), and the status it goes to.
     *
     * @param array<int, array<string, string>> $authorities
     * @return array<string, mixed>
     */
    protected static function action(string $name, string $from, string $to, array $authorities): array
    {
        $options = [
            'comment_type' => WorkflowCommentType::NULLABLE,
            'flow_next_type' => WorkflowNextType::SOME,
            'flow_next_count' => '1',
            'work_target_type' => WorkflowWorkTargetType::FIX,
        ];
        return [
            'action_name' => $name,
            'ignore_work' => '0',
            'options' => $options,
            'workflow_authorities' => $authorities,
            'workflow_condition_headers' => [[
                'status_to' => $to,
                'enabled_flg' => '1',
                'options' => null,
                'condition_join' => null,
                'condition_reverse' => null,
                'workflow_conditions' => [],
            ]],
            'status_from_name' => $from,
            // as a template carries them too (accessors of the options; work_target_type is in the options only)
            'comment_type' => $options['comment_type'],
            'flow_next_type' => $options['flow_next_type'],
            'flow_next_count' => $options['flow_next_count'],
        ];
    }

    /**
     * Who does an action, as a template carries it (a code or "table.column", turned back into
     * the id of this site by WorkflowAuthority::importReplaceJson).
     *
     * @param array{type: string, name: string} $actor
     * @return array<string, string>
     */
    protected static function authority(CustomTable $table, array $actor): array
    {
        switch ($actor['type']) {
            case 'user':
                return ['related_type' => 'user', 'related_ref' => $actor['name']];
            case 'organization':
                return ['related_type' => 'organization', 'related_ref' => $actor['name']];
            case 'column':
                return ['related_type' => 'column', 'related_ref' => $table->table_name . '.' . $actor['name']];
        }
        return ['related_type' => 'system', 'related_id' => WorkflowTargetSystem::CREATED_USER];
    }
}
