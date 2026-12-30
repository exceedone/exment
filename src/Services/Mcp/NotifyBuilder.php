<?php

namespace Exceedone\Exment\Services\Mcp;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\FilterType;
use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifyActionTarget;
use Exceedone\Exment\Enums\NotifySavedType;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Storage\ValueKey;

/**
 * A notification of a table made from the MCP server, as a table is (TableBuilder): first the plan
 * (plan_notify: checked, nothing made), shown to the person; then add_notify with the same request
 * and the confirmation of the plan. As the notification page makes one: when a row is created or
 * updated (the trigger "data saved"), to users, organizations, a user or organization column of
 * the table, the user who made the row or everyone with permission on the table, by mail and/or in
 * the bell of the app. A condition is what the page offers for it: a view of the kind "filter"
 * (made with one filter, column = value). The subject and the body make a mail template of their
 * own (the ${...} variables of the mail templates work in them). Kept in the operation log.
 */
class NotifyBuilder
{
    /** The mail templates made here: their mail_key_name begins with it (SchemaUpdates removes them). */
    public const MAIL_KEY_PREFIX = 'mcp_notify_';

    public const TRIGGERS = [
        'create' => [NotifySavedType::CREATE],
        'update' => [NotifySavedType::UPDATE],
        'create_or_update' => [NotifySavedType::CREATE, NotifySavedType::UPDATE],
    ];

    public const CHANNELS = ['mail' => NotifyAction::EMAIL, 'navbar' => NotifyAction::SHOW_PAGE];

    /** The types of column a condition may test. */
    public const CONDITION_TYPES = ['select', 'select_valtext', 'yesno', 'text'];

    public const MAX_TARGETS = 20;

    /**
     * The request as a plan (a ToolError says what is wrong).
     *
     * @param array<string, mixed> $args
     * @return array{table: string, name: string, trigger: string, condition: array{column: string, value: string}|null, targets: array<int, array{type: string, name: string}>, channels: array<int, string>, subject: string|null, body: string|null, notify_myself: bool}
     */
    public static function plan(CustomTable $table, array $args): array
    {
        if (in_array($table->table_name, SystemTableName::arrays(), true)) {
            throw new ToolError('Notifications are made here for the tables made by people, not for the tables of the system.');
        }
        $name = trim(strval($args['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 40) {
            throw new ToolError('name: 1 to 40 characters.');
        }
        if (Notify::query()->where('target_id', $table->id)->where('notify_view_name', $name)->exists()) {
            throw new ToolError("The table has a notification \"$name\" already: give the new one another name.");
        }
        $trigger = strval($args['trigger'] ?? '');
        if (!array_key_exists($trigger, static::TRIGGERS)) {
            throw new ToolError('trigger: one of ' . implode(', ', array_keys(static::TRIGGERS)) . '.');
        }
        $channels = array_values(array_unique(array_map('strval', (array) ($args['channels'] ?? []))));
        if (count($channels) === 0 || count(array_diff($channels, array_keys(static::CHANNELS))) > 0) {
            throw new ToolError('channels: one or both of mail, navbar (the bell of the app).');
        }
        sort($channels);

        $subject = isset($args['subject']) ? trim(strval($args['subject'])) : '';
        $body = isset($args['body']) ? trim(strval($args['body'])) : '';
        if (($subject === '') !== ($body === '')) {
            throw new ToolError('subject and body: both (a mail template of this notification), or neither (the mail template of the site for saved data).');
        }
        if (mb_strlen($subject) > 200 || mb_strlen($body) > 2000) {
            throw new ToolError('subject: at most 200 characters; body: at most 2000.');
        }

        return [
            'table' => strval($table->table_name),
            'name' => $name,
            'trigger' => $trigger,
            'condition' => static::condition($table, $args['condition'] ?? null, $name),
            'targets' => static::targets($table, (array) ($args['targets'] ?? [])),
            'channels' => $channels,
            'subject' => $subject === '' ? null : $subject,
            'body' => $body === '' ? null : $body,
            'notify_myself' => boolval($args['notify_myself'] ?? false),
        ];
    }

    /**
     * Who gets it, checked.
     *
     * @param array<string, mixed> $targets
     * @return array<int, array{type: string, name: string}>
     */
    protected static function targets(CustomTable $table, array $targets): array
    {
        if (count((array) ($targets['role_groups'] ?? [])) > 0) {
            throw new ToolError('targets.role_groups: the notifications of Exment are not sent to a role group by name. Use has_roles (everyone with permission on the table), users or organizations.');
        }
        $out = [];
        foreach (array_values((array) ($targets['users'] ?? [])) as $j => $user) {
            $out[] = ['type' => 'user', 'name' => WorkflowBuilder::userCode($user, "targets.users[$j]")];
        }
        foreach (array_values((array) ($targets['organizations'] ?? [])) as $j => $organization) {
            $out[] = ['type' => 'organization', 'name' => WorkflowBuilder::organizationCode($organization, "targets.organizations[$j]")];
        }
        foreach (array_values((array) ($targets['columns'] ?? [])) as $j => $column) {
            $out[] = ['type' => 'column', 'name' => WorkflowBuilder::userColumn($table, $column, "targets.columns[$j]")];
        }
        foreach ([NotifyActionTarget::CREATED_USER, NotifyActionTarget::HAS_ROLES] as $flag) {
            if (boolval($targets[$flag] ?? false)) {
                $out[] = ['type' => $flag, 'name' => $flag];
            }
        }
        $out = array_values(array_unique($out, SORT_REGULAR));
        if (count($out) === 0 || count($out) > static::MAX_TARGETS) {
            throw new ToolError('targets: 1 to ' . static::MAX_TARGETS . ' who get it: users, organizations, columns, created_user or has_roles.');
        }
        return $out;
    }

    /**
     * The condition: one column of the table equal to a value (a select choice, yes / no, a
     * text), made as a view of the kind "filter", which the notification is limited to.
     *
     * @param mixed $condition
     * @return array{column: string, value: string}|null
     */
    protected static function condition(CustomTable $table, $condition, string $name): ?array
    {
        if (!isset($condition) || $condition === [] || $condition === '') {
            return null;
        }
        if (!is_array($condition)) {
            throw new ToolError('condition: {"column": a column of the table, "value": the value it equals}.');
        }
        $columnName = strval($condition['column'] ?? '');
        $column = $columnName === '' ? null : CustomColumn::getEloquent($columnName, $table);
        if (!$column instanceof CustomColumn || AiDataFilter::columnExcluded($column) || !in_array($column->column_type, static::CONDITION_TYPES, true)) {
            throw new ToolError('condition.column: a column of the table of type ' . implode(', ', static::CONDITION_TYPES) . '.');
        }
        $value = $condition['value'] ?? null;
        if (!is_scalar($value)) {
            throw new ToolError('condition.value: one value.');
        }
        if ($column->column_type === ColumnType::YESNO) {
            $value = in_array(strtolower(strval($value)), ['1', 'true', 'yes'], true) || $value === true ? '1' : '0';
        } elseif (in_array($column->column_type, [ColumnType::SELECT, ColumnType::SELECT_VALTEXT], true)) {
            $choices = $column->createSelectOptions();
            $value = strval($value);
            // a choice by its key, or by its text
            if (!array_key_exists($value, $choices)) {
                $key = array_search($value, array_map('strval', $choices), true);
                if ($key === false) {
                    throw new ToolError("condition.value: one of the choices of \"$columnName\" (" . implode(', ', array_map('strval', $choices)) . ').');
                }
                $value = strval($key);
            }
        } else {
            $value = trim(strval($value));
            if ($value === '' || mb_strlen($value) > 200) {
                throw new ToolError('condition.value: 1 to 200 characters.');
            }
        }
        if (CustomView::query()->where('custom_table_id', $table->id)->where('view_view_name', static::viewName($name))->exists()) {
            throw new ToolError('The table has a view "' . static::viewName($name) . '" already (the condition of a notification of that name).');
        }
        return ['column' => $columnName, 'value' => strval($value)];
    }

    /** The name of the view of the condition of a notification. */
    public static function viewName(string $name): string
    {
        return mb_substr($name, 0, 30) . ' (notify)';
    }

    /**
     * Make the notification of a plan (its mail template and the view of its condition), and
     * keep it in the operation log.
     *
     * @param array{table: string, name: string, trigger: string, condition: array{column: string, value: string}|null, targets: array<int, array{type: string, name: string}>, channels: array<int, string>, subject: string|null, body: string|null, notify_myself: bool} $plan
     */
    public static function add(CustomTable $table, array $plan, LoginUser $user): Notify
    {
        $notify = new Notify();
        $view = null;
        \DB::transaction(function () use ($table, $plan, $notify, &$view) {
            $mailTemplateId = null;
            if (isset($plan['subject'], $plan['body'])) {
                $template = CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->getValueModel();
                $template->setValue([
                    'mail_key_name' => static::MAIL_KEY_PREFIX . short_uuid(),
                    'mail_view_name' => $plan['name'],
                    'mail_template_type' => 'body',
                    'mail_subject' => $plan['subject'],
                    'mail_body' => $plan['body'],
                ]);
                $template->save();
                $mailTemplateId = $template->id;
            } else {
                $mailTemplateId = getModelName(SystemTableName::MAIL_TEMPLATE)::query()
                    ->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), \Exceedone\Exment\Enums\MailKeyName::DATA_SAVED_NOTIFY)->value('id');
            }
            if (isset($plan['condition'])) {
                $view = static::conditionView($table, $plan['name'], $plan['condition']);
            }

            $actionTargets = [];
            $users = [];
            $organizations = [];
            foreach ($plan['targets'] as $target) {
                switch ($target['type']) {
                    case 'user':
                        $users[] = intval(getModelName(SystemTableName::USER)::query()->where(ValueKey::of(SystemTableName::USER, 'user_code'), $target['name'])->value('id'));
                        break;
                    case 'organization':
                        $organizations[] = intval(getModelName(SystemTableName::ORGANIZATION)::query()->where(ValueKey::of(SystemTableName::ORGANIZATION, 'organization_code'), $target['name'])->value('id'));
                        break;
                    case 'column':
                        $column = CustomColumn::getEloquent($target['name'], $table);
                        if ($column instanceof CustomColumn) {
                            $actionTargets[] = strval($column->id);
                        }
                        break;
                    default:
                        $actionTargets[] = $target['type'];
                }
            }
            if (count($users) > 0) {
                $actionTargets[] = NotifyActionTarget::FIXED_USER;
            }
            if (count($organizations) > 0) {
                $actionTargets[] = NotifyActionTarget::FIXED_ORGANIZATION;
            }
            $actions = [];
            foreach ($plan['channels'] as $channel) {
                $setting = ['notify_action' => static::CHANNELS[$channel], 'notify_action_target' => $actionTargets];
                if (count($users) > 0) {
                    $setting['target_users'] = $users;
                }
                if (count($organizations) > 0) {
                    $setting['target_organizations'] = $organizations;
                }
                $actions[] = $setting;
            }

            $notify->notify_view_name = $plan['name'];
            $notify->target_id = $table->id;
            $notify->notify_trigger = NotifyTrigger::CREATE_UPDATE_DATA;
            $notify->active_flg = true;
            $notify->mail_template_id = $mailTemplateId;
            $notify->custom_view_id = isset($view) ? $view->id : null;
            $notify->trigger_settings = [
                'notify_saved_trigger' => static::TRIGGERS[$plan['trigger']],
                'notify_myself' => $plan['notify_myself'],
            ];
            $notify->action_settings = $actions;
            $notify->save();
        });
        System::clearCache();
        TableBuilder::log('mcp/add_notify', ['table' => $plan['table'], 'notify' => $plan['name'], 'trigger' => $plan['trigger'], 'channels' => $plan['channels']], $user);
        \Exceedone\Exment\Services\SchemaUpdates::record(TableBuilder::OWNER, ['notifies' => [strval($notify->suuid)], 'views' => isset($view) ? [strval($view->suuid)] : []]);
        return $notify;
    }

    /**
     * The view of the kind "filter" of a condition (the notification page offers the filter
     * views of the table): one filter, column = value.
     *
     * @param array{column: string, value: string} $condition
     */
    protected static function conditionView(CustomTable $table, string $name, array $condition): CustomView
    {
        $column = CustomColumn::getEloquent($condition['column'], $table);
        $view = new CustomView();
        $view->custom_table_id = $table->id;
        $view->view_view_name = static::viewName($name);
        $view->view_type = ViewType::SYSTEM;
        $view->view_kind_type = ViewKindType::FILTER;
        $view->save();

        $filterType = $column->column_item->getViewFilterType();
        $filter = new CustomViewFilter();
        $filter->custom_view_id = $view->id;
        $filter->view_column_type = ConditionType::COLUMN;
        $filter->view_column_table_id = $table->id;
        $filter->view_column_target_id = $column->id;
        if ($filterType === FilterType::SELECT) {
            $filter->view_filter_condition = FilterOption::SELECT_EXISTS;
            $filter->view_filter_condition_value = [$condition['value']];
        } else {
            $filter->view_filter_condition = FilterOption::EQ;
            $filter->view_filter_condition_value = $condition['value'];
        }
        $filter->save();
        return $view;
    }
}
