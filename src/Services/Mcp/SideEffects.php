<?php

namespace Exceedone\Exment\Services\Mcp;

use Exceedone\Exment\Enums\CustomOperationType;
use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifySavedType;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\PluginEventType;
use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Services\Automation\Triggers;

/**
 * What a save sets off besides the row, for the plan the person sees: the notifications, the
 * workflow, the plugins, the data update settings and the automations of the table. "May": a
 * condition can leave it out.
 */
class SideEffects
{
    /**
     * @return array<int, string>
     */
    public static function of(CustomTable $table, string $operation): array
    {
        $out = [];
        $saved = $operation === McpWriting::CREATE ? NotifySavedType::CREATE : NotifySavedType::UPDATE;
        $channels = [];
        $count = 0;
        foreach ($table->notifies as $notify) {
            if (!boolval($notify->active_flg) || strval($notify->notify_trigger) !== NotifyTrigger::CREATE_UPDATE_DATA
                || !in_array($saved, array_map('strval', (array)array_get($notify, 'trigger_settings.notify_saved_trigger', [])), true)) {
                continue;
            }
            $count++;
            foreach ((array)$notify->action_settings as $action) {
                $kind = NotifyAction::getEnum(array_get($action, 'notify_action'));
                if (isset($kind)) {
                    $channels[] = strtolower($kind->getKey());
                }
            }
        }
        if ($count > 0) {
            $out[] = "Up to $count notification(s) may be sent" . (count($channels) > 0 ? ' (' . implode(', ', array_unique($channels)) . ')' : '') . '. A message sent cannot be taken back.';
        }
        $workflow = $operation === McpWriting::CREATE ? Workflow::getWorkflowByTable($table) : null;
        if (isset($workflow)) {
            $out[] = 'The new row starts the workflow "' . $workflow->workflow_view_name . '".';
        }
        $plugins = 0;
        foreach (Plugin::getPluginsByTable($table, false) as $plugin) {
            if ($plugin->matchPluginType(PluginType::PLUGIN_TYPE_EVENT())
                && count(array_intersect([PluginEventType::SAVING, PluginEventType::SAVED], (array)stringToArray(array_get($plugin, 'options.event_triggers', [])))) > 0) {
                $plugins++;
            }
        }
        if ($plugins > 0) {
            $out[] = "$plugins plugin(s) of the table run when it is saved.";
        }
        $type = $operation === McpWriting::CREATE ? CustomOperationType::CREATE : CustomOperationType::UPDATE;
        $operations = $table->operations->filter(fn ($row) => $row->active_flg && $row->matchOperationType([$type]))->count();
        if ($operations > 0) {
            $out[] = "Up to $operations data update setting(s) of the table may change values of the row when it is saved.";
        }
        $flows = Triggers::savedFlows(strval($table->table_name), $operation === McpWriting::CREATE ? 'created' : 'updated');
        if ($flows->count() > 0) {
            $actions = $flows->flatMap(fn ($flow) => array_column((array)($flow->flow()['actions'] ?? []), 'type'))->unique()->implode(', ');
            $out[] = "Up to {$flows->count()} automation(s) may run ($actions). What they send or change elsewhere is not taken back with the row.";
        }
        return $out;
    }
}
