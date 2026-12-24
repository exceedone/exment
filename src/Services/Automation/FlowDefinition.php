<?php

namespace Exceedone\Exment\Services\Automation;

/**
 * The definition of an automation (a flow): one trigger, then actions in order (ISS00165).
 *
 * A flow is an array (stored as JSON later):
 * - name: string
 * - trigger: ['type' => record_saved | workflow | schedule | button, 'table' => table name,
 *   'events' => [created, updated] (record_saved), 'statuses' => [workflow status ids, "start"]
 *   (workflow, optional: every step when left out), 'cron' => five fields (schedule)]
 * - actions: a list of
 *   - ['type' => 'update_value', 'target' => 'trigger', 'values' => [column => template]]
 *   - ['type' => 'create_record', 'table' => table name, 'values' => [column => template]]
 *   - ['type' => 'notify', 'template' => mail template key, 'channels' => [mail, navbar],
 *     'to' => [created_user, updated_user, user:<id>, organization:<id>, column:<name>]] (NotifyAction)
 *   - ['type' => 'webhook', 'target' => name of a destination an administrator allowed,
 *     'body' => [key => template]]
 *   each with 'on_error' => stop (default) | continue
 *
 * errors() says what is wrong (codes), so nothing half valid is saved or run.
 */
class FlowDefinition
{
    public const TRIGGERS = ['record_saved', 'workflow', 'schedule', 'button'];
    public const ACTIONS = ['update_value', 'create_record', 'webhook', 'notify'];
    public const EVENTS = ['created', 'updated'];
    public const ON_ERROR = ['stop', 'continue'];

    /** At most this many actions in a flow. */
    public const MAX_ACTIONS = 20;

    /** At most this many values set by one action. */
    public const MAX_VALUES = 100;

    /** The longest template. */
    public const MAX_TEMPLATE = 5000;

    /**
     * @param mixed $flow
     * @return array<int, string> codes of what is wrong (empty: valid)
     */
    public static function errors($flow): array
    {
        if (!is_array($flow)) {
            return ['flow'];
        }
        $errors = [];
        $name = $flow['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 200) {
            $errors[] = 'name';
        }

        $trigger = $flow['trigger'] ?? null;
        if (!is_array($trigger) || !in_array($trigger['type'] ?? null, static::TRIGGERS, true)) {
            $errors[] = 'trigger.type';
        } else {
            if ($trigger['type'] !== 'schedule' && !static::isName($trigger['table'] ?? null)) {
                $errors[] = 'trigger.table';
            }
            if ($trigger['type'] === 'schedule') {
                $cron = $trigger['cron'] ?? null;
                if (!is_string($cron) || !\Cron\CronExpression::isValidExpression($cron) || count(preg_split('/\s+/', trim($cron)) ?: []) !== 5) {
                    $errors[] = 'trigger.cron';
                }
            }
            if ($trigger['type'] === 'button' && isset($trigger['label']) && (!is_string($trigger['label']) || mb_strlen($trigger['label']) > 50)) {
                $errors[] = 'trigger.label';
            }
            if ($trigger['type'] === 'workflow' && isset($trigger['statuses'])) {
                $statuses = $trigger['statuses'];
                $bad = fn ($s) => !(is_int($s) || (is_string($s) && ($s === 'start' || ctype_digit($s))));
                if (!is_array($statuses) || !array_is_list($statuses) || count(array_filter($statuses, $bad)) > 0) {
                    $errors[] = 'trigger.statuses';
                }
            }
            if ($trigger['type'] === 'record_saved') {
                $events = $trigger['events'] ?? null;
                if (!is_array($events) || count($events) === 0 || count(array_diff($events, static::EVENTS)) > 0) {
                    $errors[] = 'trigger.events';
                }
            }
        }

        $actions = $flow['actions'] ?? null;
        if (!is_array($actions) || count($actions) === 0 || !array_is_list($actions)) {
            $errors[] = 'actions';
            return $errors;
        }
        if (count($actions) > static::MAX_ACTIONS) {
            $errors[] = 'actions.max';
        }
        foreach ($actions as $i => $action) {
            foreach (static::actionErrors($action, $trigger) as $error) {
                $errors[] = "actions.$i.$error";
            }
        }

        return $errors;
    }

    /**
     * @param mixed $action
     * @param mixed $trigger
     * @return array<int, string>
     */
    protected static function actionErrors($action, $trigger): array
    {
        if (!is_array($action) || !in_array($action['type'] ?? null, static::ACTIONS, true)) {
            return ['type'];
        }
        $errors = [];
        if (isset($action['on_error']) && !in_array($action['on_error'], static::ON_ERROR, true)) {
            $errors[] = 'on_error';
        }
        switch ($action['type']) {
            case 'update_value':
                if (($action['target'] ?? 'trigger') !== 'trigger') {
                    $errors[] = 'target';
                }
                // a schedule has no record of its own to update
                if (is_array($trigger) && ($trigger['type'] ?? null) === 'schedule') {
                    $errors[] = 'target.schedule';
                }
                $errors = array_merge($errors, static::valuesErrors($action['values'] ?? null, 'values'));
                break;
            case 'create_record':
                if (!static::isName($action['table'] ?? null)) {
                    $errors[] = 'table';
                }
                $errors = array_merge($errors, static::valuesErrors($action['values'] ?? null, 'values'));
                break;
            case 'webhook':
                if (!is_string($action['target'] ?? null) || trim($action['target']) === '') {
                    $errors[] = 'target';
                }
                $errors = array_merge($errors, static::valuesErrors($action['body'] ?? null, 'body'));
                break;
            case 'notify':
                $template = $action['template'] ?? null;
                if (!is_string($template) || trim($template) === '' || mb_strlen($template) > 100) {
                    $errors[] = 'template';
                }
                if (isset($action['channels']) && (!is_array($action['channels']) || count($action['channels']) === 0 || count(array_diff($action['channels'], NotifyAction::CHANNELS)) > 0)) {
                    $errors[] = 'channels';
                }
                $to = $action['to'] ?? null;
                if (!is_array($to) || count($to) === 0 || count($to) > 50 || count(array_filter($to, fn ($t) => !NotifyAction::validRecipient($t))) > 0) {
                    $errors[] = 'to';
                }
                break;
        }

        return $errors;
    }

    /**
     * @param mixed $values
     * @return array<int, string>
     */
    protected static function valuesErrors($values, string $key): array
    {
        if (!is_array($values) || count($values) === 0) {
            return [$key];
        }
        if (count($values) > static::MAX_VALUES) {
            return ["$key.max"];
        }
        foreach ($values as $name => $template) {
            if (!static::isName($name)) {
                return ["$key.name"];
            }
            if (!is_scalar($template) && $template !== null) {
                return ["$key.template"];
            }
            if (mb_strlen(strval($template)) > static::MAX_TEMPLATE) {
                return ["$key.template"];
            }
        }

        return [];
    }

    /** A table or column name (Define::RULES_REGEX_SYSTEM_NAME), or a key of a body: letters, digits, _ and - (no path, no space). */
    public static function isName(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,99}$/D', $value) === 1;
    }
}
