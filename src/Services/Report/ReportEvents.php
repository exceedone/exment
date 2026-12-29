<?php

namespace Exceedone\Exment\Services\Report;

use Carbon\CarbonImmutable;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowValue;
use Exceedone\Exment\Services\Features;
use Illuminate\Support\Facades\DB;

final class ReportEvents
{
    /** @return array<string,string> */
    public static function choices(CustomTable $table): array
    {
        $choices = ['saved' => trans('exment::report.saved_event')];
        $workflow = Workflow::getWorkflowByTable($table);
        if ($workflow) {
            $choices['completed'] = trans('exment::report.completed_event');
            foreach ($workflow->workflow_actions_cache as $action) {
                $choices['action'.$action->id] = $action->action_name;
            }
        }
        return $choices;
    }

    /** A job belongs to the user who performed the action. It cannot send email. */
    public static function enqueue(CustomValue $record, ?WorkflowValue $transition = null): void
    {
        try {
            if (!Features::enabled(Reports::FEATURE) || !\Exment::user() || !$record->id) {
                return;
            }
            $table = $record->custom_table;
            if (!$table || !Reports::available($table)) {
                return;
            }
            $events = ['saved'];
            if ($transition) {
                $events = ['action'.$transition->workflow_action_id];
                if (!$transition->action_executed_flg && $transition->isCompleted()) {
                    $events[] = 'completed';
                }
            }
            $reports = DB::table('report_designs as d')
                ->join('report_revisions as r', static function ($join) {
                    $join->on('r.report_id', '=', 'd.id')->on('r.revision', '=', 'd.published');
                })->where('d.custom_table_id', $table->id)->whereIn('r.output_event', $events)
                ->get(['d.id', 'd.published']);
            foreach ($reports as $report) {
                ReportTasks::create((int)$report->id, (int)$report->published, [(int)$record->id], 'once', CarbonImmutable::now(), false, automatic: true);
            }
        } catch (\Throwable $e) {
            \Log::warning('Report scheduling failed', ['type' => get_class($e)]);
        }
    }
}
