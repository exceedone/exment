<?php

namespace Exceedone\Exment\Services\Automation;

use Exceedone\Exment\Model\AutomationFlow;
use Exceedone\Exment\Model\AutomationRun;

/**
 * The automations kept in the database (ISS00165, PR 2): run a stored flow and keep the record.
 * The triggers that call run() (a record saved, a workflow, a schedule, a button) come with the
 * next PRs, with the screens and the feature (off at first).
 */
class Automations
{
    /** The feature of the automations (Features): off at first, the system administrators only. */
    public const FEATURE = 'automations';

    /**
     * Run a flow and keep the record of the run (a test run too: the record says so).
     *
     * @param array<string, array{url: string, secret?: string|null}> $destinations
     * @return array{status: string, reason: string, dry_run: bool, actions: array<int, array<string, mixed>>, left_out: array<int, string>, run_id: int}
     */
    public static function run(AutomationFlow $flow, RunContext $context, array $destinations = [], bool $dryRun = false): array
    {
        $started = microtime(true);
        if (!$flow->enabled && !$dryRun) {
            $result = ['status' => 'skipped', 'reason' => 'disabled', 'dry_run' => false, 'actions' => [], 'left_out' => []];
        } else {
            $result = FlowRunner::run($flow->flow(), $flow->key(), $flow->created_user_id, $context, $destinations, $dryRun);
        }
        // the save made by an action of the flow itself, on the record it runs on (RunLimits
        // "again"): not a run of its own, not recorded
        if ($result['status'] === 'skipped' && $result['reason'] === 'again') {
            return $result + ['run_id' => 0];
        }
        $run = AutomationRun::record($flow, $context, $result, intval(round((microtime(true) - $started) * 1000)));

        return $result + ['run_id' => $run->id];
    }
}
