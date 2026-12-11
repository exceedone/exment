<?php

namespace Exceedone\Exment\Services\AiAgent;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowAction;
use Exceedone\Exment\Model\WorkflowStatus;
use Exceedone\Exment\Model\WorkflowValue;

/**
 * The AI workers in the workflows (BYO AI, ISS03067). An AI worker is chosen as a worker of a step
 * as a person is (its user). When a row comes to the step, its work is made (a run, with the
 * description of the action as the instruction after the one of the AI worker); the people who may
 * act for it are told with the bell. The AI never runs an action: the people do, after checking.
 *
 * While the row is at the step, the AI worker may write the columns it is allowed to even when the
 * step locks the data: it is one of the workers of the step (actorOfStep()).
 */
class AiAgentWorkflow
{
    /** @var string|null what kept the last step from making the work (for the log and the tests) */
    public static ?string $lastError = null;

    /**
     * A row came to a step (after the action and its notifications): make the work of each AI worker
     * among the workers of the actions of the step.
     *
     * @param mixed $statusTo the status of the step
     * @return array<int, AiAgentRun> the runs made
     */
    public static function stepEntered(CustomValue $record, WorkflowAction $action, ?WorkflowValue $workflowValue, $statusTo): array
    {
        if (!AiAgents::enabled() || !AiAgent::tableExists()) {
            static::$lastError = 'off';
            return [];
        }
        $runs = [];
        static::$lastError = null;
        try {
            $workflow = Workflow::getEloquent($action->workflow_id);
            if (!isset($workflow)) {
                return [];
            }
            $agents = AiAgent::query()->where('active', true)->orderBy('id')->get();
            if ($agents->count() === 0) {
                static::$lastError = 'no AI worker';
                return [];
            }
            $record->load(['workflow_value', 'workflow_value.workflow_value_authorities']);
            $actions = WorkflowStatus::getActionsByFrom($statusTo, $workflow, true);
            foreach ($agents as $agent) {
                $user = static::baseUser(intval($agent->agent_user_id));
                if (!isset($user)) {
                    continue;
                }
                // the actions of the step it is a worker of; the description of the first that has one
                $next = null;
                foreach ($actions as $action) {
                    if ($action->hasAuthority($record, $user) && (!isset($next) || ($next->workDescription() === null && $action->workDescription() !== null))) {
                        $next = $action;
                    }
                }
                if (!isset($next)) {
                    static::$lastError = 'the AI worker ' . $agent->id . ' is not a worker of the ' . $actions->count() . ' actions of the status ' . strval($statusTo);
                }
                if (isset($next)) {
                    try {
                        $run = AiAgents::request($record, intval($agent->agent_user_id), \Exment::user(), [
                            'source' => AiAgentRun::SOURCE_WORKFLOW,
                            'ai_agent_id' => $agent->id,
                            'workflow_action_id' => intval($next->id),
                            'workflow_value_id' => isset($workflowValue) ? intval($workflowValue->id) : null,
                            'instruction' => $next->workDescription() ?? '',
                        ]);
                        $runs[] = $run;
                        if ($run->mode === AiAgentRun::MODE_MCP && $run->status === AiAgentRun::PENDING) {
                            static::tell($agent, $record);
                        }
                    } catch (AiAgentException $e) {
                        // another run works on the row, or the feature was turned off: the people do the step
                        static::$lastError = 'no run of the AI worker ' . $agent->id . ': ' . $e->reason;
                        \Log::info('[AiAgentWorkflow] ' . static::$lastError);
                    }
                }
            }
        } catch (\Throwable $e) {
            // the action is done: the work of the AI is never what stops it
            static::$lastError = get_class($e) . ' ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
            \Log::warning('[AiAgentWorkflow] ' . static::$lastError);
        }
        return $runs;
    }

    /**
     * Whether the user of now is a worker of the step the row is at (one of the actions from its
     * status may be run by them).
     */
    public static function actorOfStep(CustomValue $record, ?LoginUser $login = null): bool
    {
        $workflow = Workflow::getWorkflowByTable($record->custom_table);
        $login = $login ?? \Exment::user();
        if (!isset($workflow) || !$login instanceof LoginUser || !isset($record->workflow_value)) {
            return false;
        }
        $user = $login->base_user;
        if (!isset($user)) {
            return false;
        }
        $status = $record->workflow_status;
        foreach (WorkflowStatus::getActionsByFrom(isset($status) ? $status->id : null, $workflow, true) as $action) {
            if ($action->hasAuthority($record, $user)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The bell to the users chosen to act for an AI worker: a work is waiting for their AI.
     */
    protected static function tell(AiAgent $agent, CustomValue $record): void
    {
        $subject = strval(exmtrans('ai_agent.notify_subject', ['name' => $agent->name]));
        $body = strval(exmtrans('ai_agent.notify_body', ['name' => $agent->name, 'table' => $record->custom_table->table_view_name]))
            . "\n" . admin_urls('data', $record->custom_table_name, $record->id) . '#ai-agent-runs';
        foreach (array_unique(array_map('intval', array_filter((array)$agent->act_users, 'is_numeric'))) as $userId) {
            try {
                $navbar = new NotifyNavbar();
                $navbar->fill([
                    'notify_id' => 0,
                    'parent_id' => $record->id,
                    'parent_type' => $record->custom_table_name,
                    'target_user_id' => $userId,
                    'notify_subject' => mb_substr($subject, 0, 200),
                    'notify_body' => mb_substr($body, 0, 2000),
                    'trigger_user_id' => \Exment::getUserId(),
                ]);
                $navbar->save();
            } catch (\Throwable $e) {
                \Log::warning('[AiAgentWorkflow] the bell to user ' . $userId . ': ' . get_class($e));
            }
        }
    }

    protected static function baseUser(int $userId): ?CustomValue
    {
        // read whoever runs the action (the users are not limited by the one who acts)
        $user = getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->find($userId);
        return $user instanceof CustomValue ? $user : null;
    }
}
