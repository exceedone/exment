<?php

namespace Exceedone\Exment\Services\Automation;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;

/**
 * The words of the automations for the screens (ISS00165): the flow as lines of text (the
 * diagram beside the editor), the errors of a definition, why a run was skipped or stopped, and
 * the error of an action. In the language of the reader (exmtrans 'automation.*').
 *
 * Every name shown comes from the site (the names of the tables and the columns) or from the
 * definition; the screens escape them (this class gives plain text).
 */
class FlowText
{
    /**
     * The flow as lines: the trigger, then each action (with what it gives to the next ones).
     *
     * @param array<string, mixed> $flow
     * @return array<int, string>
     */
    public static function describe(array $flow): array
    {
        $lines = [];
        $trigger = is_array($flow['trigger'] ?? null) ? $flow['trigger'] : [];
        $type = strval($trigger['type'] ?? '');
        if (in_array($type, FlowDefinition::TRIGGERS, true)) {
            $detail = $type === 'schedule'
                ? (is_string($trigger['cron'] ?? null) ? \Exceedone\Exment\Services\ScheduledJobs\CronWords::describe($trigger['cron']) : '')
                : static::tableName(strval($trigger['table'] ?? ''));
            if ($type === 'record_saved' && is_array($trigger['events'] ?? null)) {
                $events = array_map(fn ($e) => exmtrans('automation.event.' . $e), array_values(array_intersect(FlowDefinition::EVENTS, $trigger['events'])));
                $detail .= count($events) > 0 ? ' (' . implode(' / ', $events) . ')' : '';
            }
            $lines[] = exmtrans('automation.line_trigger', ['trigger' => exmtrans('automation.trigger.' . $type), 'detail' => $detail]);
        }

        foreach (array_values(is_array($flow['actions'] ?? null) ? $flow['actions'] : []) as $i => $action) {
            if (!is_array($action) || !in_array($action['type'] ?? null, FlowDefinition::ACTIONS, true)) {
                continue;
            }
            $type = $action['type'];
            $triggerTable = strval($trigger['table'] ?? '');
            switch ($type) {
                case 'update_value':
                    $detail = exmtrans('automation.detail_update', ['columns' => static::columnNames($triggerTable, $action['values'] ?? [])]);
                    $gives = ['id', 'table', 'status'];
                    break;
                case 'create_record':
                    $table = strval($action['table'] ?? '');
                    $detail = exmtrans('automation.detail_create', ['table' => static::tableName($table), 'columns' => static::columnNames($table, $action['values'] ?? [])]);
                    $gives = ['id', 'table', 'status'];
                    break;
                case 'notify':
                    $template = NotifyAction::template(strval($action['template'] ?? ''));
                    $detail = exmtrans('automation.detail_notify', [
                        'template' => isset($template) ? strval($template->getLabel()) : strval($action['template'] ?? ''),
                        'to' => implode(', ', array_map(fn ($to) => static::recipient(strval($to), $triggerTable), (array) ($action['to'] ?? []))),
                    ]);
                    $gives = ['sent'];
                    break;
                default:
                    $detail = exmtrans('automation.detail_webhook', ['target' => strval($action['target'] ?? ''), 'keys' => implode(', ', array_map('strval', array_keys(is_array($action['body'] ?? null) ? $action['body'] : [])))]);
                    $gives = ['status'];
            }
            $line = exmtrans('automation.line_action', ['n' => $i + 1, 'action' => exmtrans('automation.action.' . $type), 'detail' => $detail]);
            if (($action['on_error'] ?? 'stop') === 'continue') {
                $line .= ' (' . exmtrans('automation.on_error_continue') . ')';
            }
            $lines[] = $line;
            // what an action gives to the next ones; an update of the record of the trigger gives
            // nothing more than the trigger itself (${id}), so nothing is shown for it
            if ($type !== 'update_value') {
                $lines[] = '   ' . exmtrans('automation.gives', ['keys' => implode(', ', array_map(fn ($k) => '${action.' . ($i + 1) . ':' . $k . '}', $gives))]);
            }
        }

        return $lines;
    }

    /**
     * The errors of FlowDefinition::errors() as sentences.
     *
     * @param array<int, string> $codes
     * @return array<int, string>
     */
    public static function errors(array $codes): array
    {
        $max = [
            'actions_max' => FlowDefinition::MAX_ACTIONS,
            'values_max' => FlowDefinition::MAX_VALUES, 'body_max' => FlowDefinition::MAX_VALUES,
            'values_template' => FlowDefinition::MAX_TEMPLATE, 'body_template' => FlowDefinition::MAX_TEMPLATE,
        ];
        $out = [];
        foreach ($codes as $code) {
            $n = null;
            if (preg_match('/^actions\.(\d+)\.(.+)$/', $code, $m) === 1) {
                $n = intval($m[1]) + 1;
                $code = $m[2];
            }
            $key = str_replace('.', '_', $code);
            $message = exmtrans('automation.error.' . $key, ['max' => $max[$key] ?? '']);
            $out[] = $n === null ? $message : exmtrans('automation.error.action_prefix', ['n' => $n, 'message' => $message]);
        }
        return array_values(array_unique($out));
    }

    /** Why a run was skipped or stopped (FlowRunner's reason). */
    public static function reason(string $reason): string
    {
        if ($reason === '') {
            return '';
        }
        $max = ['depth' => RunLimits::MAX_DEPTH, 'runs' => RunLimits::MAX_RUNS];
        return exmtrans('automation.reason.' . $reason, ['max' => $max[$reason] ?? '']);
    }

    /** The error of an action (FlowRunner's actions[].error). */
    public static function actionError(string $error): string
    {
        if ($error === '') {
            return '';
        }
        $key = 'automation.action_error.' . $error;
        $text = exmtrans($key);
        // an HTTP status or a message of the connection is shown as it is
        return $text === 'exment::exment.' . $key || $text === $key ? $error : $text;
    }

    /**
     * The encrypted columns left out of a webhook.
     *
     * @param array<int, string> $placeholders ${value:column}
     */
    public static function leftOut(array $placeholders): string
    {
        if (count($placeholders) === 0) {
            return '';
        }
        return exmtrans('automation.left_out', ['columns' => implode(', ', $placeholders)]);
    }

    /** A recipient of a notify action, in words. */
    protected static function recipient(string $to, string $tableName): string
    {
        if ($to === 'created_user' || $to === 'updated_user') {
            return exmtrans('automation.recipient.' . $to);
        }
        if (str_starts_with($to, 'column:')) {
            return static::columnNames($tableName, [substr($to, 7) => '']);
        }
        [$kind, $id] = array_pad(explode(':', $to, 2), 2, '');
        $model = in_array($kind, ['user', 'organization'], true) ? getModelName($kind)::find(intval($id)) : null;
        return isset($model) ? strval($model->getLabel()) : $to;
    }

    protected static function tableName(string $name): string
    {
        $table = $name !== '' ? CustomTable::getEloquent($name) : null;
        return isset($table) ? strval($table->table_view_name) : $name;
    }

    /** @param mixed $values */
    protected static function columnNames(string $tableName, $values): string
    {
        if (!is_array($values)) {
            return '';
        }
        $table = $tableName !== '' ? CustomTable::getEloquent($tableName) : null;
        return implode(', ', array_map(function ($column) use ($table) {
            $model = isset($table) ? CustomColumn::getEloquent(strval($column), $table) : null;
            return isset($model) ? strval($model->column_view_name) : strval($column);
        }, array_keys($values)));
    }
}
