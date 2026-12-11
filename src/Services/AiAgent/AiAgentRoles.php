<?php

namespace Exceedone\Exment\Services\AiAgent;

use Exceedone\Exment\Enums\ConditionTypeDetail;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\WorkflowAuthority;

/**
 * Who may do what with the AI workers (BYO AI, ISS03067, stage 2), with the permissions of the role
 * groups:
 *
 * - manage (the system administrators, and "BYO AI: manage the AI workers"): make, change, stop and
 *   resume the AI workers, see their works, choose them as the workers of a workflow
 * - see the works (those, and Audit): the list of the works of the AI workers
 *
 * Who may act for an AI worker, and who may undo or stop its work on a row, are in the settings of
 * each AI worker (AiAgent::mayAct(), AiAgent::mayReview()).
 */
class AiAgentRoles
{
    /**
     * Whether a user manages the AI workers (the login user by default).
     *
     * @param LoginUser|null $user
     */
    public static function canManage($user = null): bool
    {
        $user = $user ?? \Exment::user();
        if (!isset($user)) {
            return false;
        }
        return boolval($user->hasPermission(Permission::SYSTEM)) || boolval($user->hasPermission(Permission::AI_AGENT_MANAGE));
    }

    /**
     * Whether a user sees the works of the AI workers: who manages them, and Audit.
     *
     * @param LoginUser|null $user
     */
    public static function canSeeRuns($user = null): bool
    {
        return static::canManage($user) || Permission::canAudit($user);
    }

    /**
     * The users of AI workers chosen as the workers of an action of a workflow (as it is posted)
     * who were not workers of it before.
     *
     * @param array<string, mixed> $action the action posted: its id (none when new) and its work_targets
     * @return array<int, int> base user ids
     */
    public static function newAgentUsers(array $action): array
    {
        $targets = jsonToArray(array_get($action, 'work_targets'));
        $key = ConditionTypeDetail::USER()->lowerKey();
        $ids = [];
        foreach ((array)array_get($targets, $key, []) as $id) {
            if (is_numeric($id) && AiAgentUsers::isUser(intval($id))) {
                $ids[] = intval($id);
            }
        }
        if (count($ids) === 0) {
            return [];
        }
        $actionId = array_get($action, 'id');
        $before = [];
        if (is_numeric($actionId)) {
            $before = array_map('intval', WorkflowAuthority::query()->where('workflow_action_id', intval($actionId))
                ->where('related_type', $key)->pluck('related_id')->all());
        }
        return array_values(array_unique(array_diff($ids, $before)));
    }
}
