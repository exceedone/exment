<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\AiAgent\AiAgentPlans;
use Exceedone\Exment\Services\AiAgent\AiAgentReview;
use Exceedone\Exment\Services\AiAgent\AiAgentRunner;
use Exceedone\Exment\Services\AiAgent\AiPlanException;
use Exceedone\Exment\Services\UserTimezone;
use ExmentAdminCore\Admin\Grid;
use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Widgets\Box;
use Illuminate\Http\Request;

/**
 * The works of the AI workers (BYO AI, ISS03067).
 * - The list and one work: the system administrators and Audit. The values are masked (who looks
 *   may not read the rows); the rows referred to are checked with their permissions.
 * - Undo what an AI wrote, stop a work that waits: from the page of the data, by who may edit it.
 * Everything answers "not found" while the feature is off.
 */
class AiAgentRunController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('ai_agent.run.header'), exmtrans('ai_agent.run.header'), exmtrans('ai_agent.run.description'), 'fa-android');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        $this->allowList();
        return $this->AdminContent($content)->body($this->grid());
    }

    /**
     * @param mixed $id
     * @return Content
     */
    public function show(Request $request, Content $content, $id)
    {
        $this->allowList();
        $run = AiAgentRun::query()->where('id', intval($id))->first();
        if (!$run instanceof AiAgentRun) {
            abort(404);
        }
        $record = AiAgentRunner::record($run);
        $view = AiAgentReview::view($run, $record, true);
        // who may see the works but not read the row (Audit, "manage the AI workers"): not its values, the words of
        // the plan and the rows it refers to either; the system administrators read every row
        if (!isset($record) && !\Exment::user()?->isAdministrator()) {
            $view = AiAgentReview::withoutValues($view);
        }
        $html = view('exment::ai_agent._run', ['run' => $view, 'actions' => false])->render();
        $facts = [
            exmtrans('ai_agent.mode') => $view['mode'],
            exmtrans('ai_agent.run.row') => strval($run->table_name) . ' #' . intval($run->record_id),
            exmtrans('ai_agent.run.written_at') => $view['written_at'],
            exmtrans('ai_agent.run.undone_at') => $view['undone_at'],
            exmtrans('ai_agent.run.masked') => $run->masked,
            exmtrans('ai_agent.run.cost') => isset($run->cost) ? strval($run->cost) : null,
        ];
        $html .= '<dl class="dl-horizontal">';
        foreach ($facts as $label => $value) {
            if (isset($value) && $value !== '') {
                $html .= '<dt>' . e($label) . '</dt><dd>' . e($value) . '</dd>';
            }
        }
        $html .= '</dl>';
        if (isset($view['url'])) {
            $html .= '<a class="btn btn-sm btn-default" href="' . e($view['url']) . '#ai-agent-runs">' . e(exmtrans('ai_agent.run.open_row')) . '</a> ';
        }
        $html .= '<a class="btn btn-sm btn-default" href="' . e(admin_url('ai_agent_runs')) . '">' . e(trans('admin.list')) . '</a>';
        return $this->AdminContent($content)->body((new Box('#' . intval($run->id), $html))->style('info'));
    }

    /**
     * Undo what the AI wrote on the row (the columns a person changed since are left).
     *
     * @param mixed $tableKey
     * @param mixed $id
     * @param mixed $runId
     * @return \Illuminate\Http\RedirectResponse
     */
    public function undo(Request $request, $tableKey, $id, $runId)
    {
        [$run, $record] = $this->runOfRow($tableKey, $id, $runId);
        // the person as the button: who may edit the row, and only who the AI worker names to undo or stop its work;
        // the state of the work (undone already, nothing written) is said by the undo itself
        if (!AiAgentReview::mayHandle($run, $record) || $record->enableEdit() !== true) {
            abort(403);
        }
        try {
            $result = AiAgentPlans::undo($run, \Exment::user());
            admin_toastr(strval(exmtrans('ai_agent.run.undone', ['count' => count($result['restored'])])));
            if (count($result['deleted']) > 0) {
                admin_toastr(strval(exmtrans('ai_agent.run.undone_rows', ['count' => count($result['deleted'])])));
            }
            if (count($result['skipped']) > 0) {
                admin_toastr(strval(exmtrans('ai_agent.run.undo_skipped', ['columns' => implode(', ', $result['skipped'])])), 'warning');
            }
            if (count($result['kept']) > 0) {
                admin_toastr(strval(exmtrans('ai_agent.run.undo_kept', ['rows' => implode(', ', $result['kept'])])), 'warning');
            }
        } catch (AiPlanException $e) {
            admin_toastr(implode(' ', $e->errors), 'error');
        }
        return redirect(admin_urls('data', $record->custom_table_name, $record->id) . '#ai-agent-runs');
    }

    /**
     * Stop a work that waits or runs: a person handles it.
     *
     * @param mixed $tableKey
     * @param mixed $id
     * @param mixed $runId
     * @return \Illuminate\Http\RedirectResponse
     */
    public function cancel(Request $request, $tableKey, $id, $runId)
    {
        [$run, $record] = $this->runOfRow($tableKey, $id, $runId);
        $view = AiAgentReview::view($run, $record, false);
        if (!$view['can_cancel']) {
            abort(403);
        }
        try {
            AiAgentReview::cancel($run, \Exment::user());
            admin_toastr(strval(exmtrans('ai_agent.run.cancelled')));
        } catch (AiPlanException $e) {
            admin_toastr(implode(' ', $e->errors), 'error');
        }
        return redirect(admin_urls('data', $record->custom_table_name, $record->id) . '#ai-agent-runs');
    }

    /**
     * @return Grid
     */
    protected function grid()
    {
        $grid = new Grid(new AiAgentRun());
        $grid->column('id', 'ID')->sortable();
        // the time as stored, in the time zone of the user (the model writes its dates as ISO 8601 in UTC)
        $grid->column('created_at', trans('admin.created_at'))->sortable()->display(function ($value, $column, AiAgentRun $run) {
            return e(strval(UserTimezone::display($run->getRawOriginal('created_at') ?? $value, 'Y-m-d H:i:s') ?? ''));
        });
        $agents = AiAgent::tableExists() ? AiAgent::query()->pluck('name', 'id')->all() : [];
        $grid->column('ai_agent_id', exmtrans('ai_agent.run.agent'))->display(function ($agentId) use ($agents) {
            return e(strval($agents[$agentId] ?? ''));
        });
        $grid->column('table_name', exmtrans('ai_agent.run.row'))->display(function ($tableName) {
            $table = CustomTable::getEloquent(strval($tableName));
            return e(isset($table) ? strval($table->table_view_name) : strval($tableName));
        });
        $grid->column('record_id', '#');
        $grid->column('mode', exmtrans('ai_agent.mode'))->display(function ($mode) {
            return e(strval(exmtrans('ai_agent.mode_options.' . (in_array($mode, AiAgentRun::MODES, true) ? $mode : AiAgentRun::MODE_SERVER))));
        });
        $grid->column('status', exmtrans('ai_agent.run.status'))->display(function ($status) {
            return e(strval(exmtrans('ai_agent.run.statuses.' . (in_array($status, AiAgentRun::STATUSES, true) ? $status : AiAgentRun::PENDING))));
        });
        $grid->column('reason', exmtrans('ai_agent.run.reason'))->display(function ($reason) {
            return AiAgentRun::reasonHtml(is_string($reason) ? $reason : null);
        })->escape(false);
        $grid->column('requested_user_id', exmtrans('ai_agent.run.requested_by'))->display(function ($userId) {
            return is_numeric($userId) ? e(strval(getUserName(strval($userId)))) : '';
        });
        $grid->column('claimed_by', exmtrans('ai_agent.run.acted_by'))->display(function ($userId) {
            return is_numeric($userId) ? e(strval(getUserName(strval($userId)))) : '';
        });
        $grid->column('client_name', exmtrans('ai_agent.run.client'));
        // done with an AI app not in the list of the apps allowed (BYO AI)
        $grid->column('client_flagged', exmtrans('ai_guard.allow.flagged'))->display(function ($flagged) {
            return boolval($flagged) ? '<span class="label label-warning">' . e(strval(exmtrans('ai_guard.allow.flagged'))) . '</span>' : '';
        })->escape(false);
        $grid->column('cost', exmtrans('ai_agent.run.cost'));
        $grid->model()->orderByDesc('id');
        $grid->disableCreateButton();
        $grid->disableExport();
        $grid->disableRowSelector();
        $grid->actions(function (Grid\Displayers\Actions $actions) {
            $actions->disableEdit();
            $actions->disableDelete();
        });
        $grid->filter(function ($filter) use ($agents) {
            $filter->disableIdFilter();
            $filter->equal('ai_agent_id', exmtrans('ai_agent.run.agent'))->select($agents);
            $statuses = [];
            foreach (AiAgentRun::STATUSES as $status) {
                $statuses[$status] = exmtrans('ai_agent.run.statuses.' . $status);
            }
            $filter->equal('status', exmtrans('ai_agent.run.status'))->select($statuses);
            $filter->equal('table_name', exmtrans('ai_agent.run.row'))->select(CustomTable::allRecords()->mapWithKeys(fn ($t) => [$t->table_name => strval($t->table_view_name)])->all());
        });
        return $grid;
    }

    protected function allowList(): void
    {
        if (!AiAgentReview::enabled()) {
            abort(404);
        }
        if (!\Exceedone\Exment\Services\AiAgent\AiAgentRoles::canSeeRuns()) {
            abort(403);
        }
    }

    /**
     * The work of a row, the row read with the permissions of who asks.
     *
     * @param mixed $tableKey
     * @param mixed $id
     * @param mixed $runId
     * @return array{0: AiAgentRun, 1: CustomValue}
     */
    protected function runOfRow($tableKey, $id, $runId): array
    {
        if (!AiAgentReview::enabled()) {
            abort(404);
        }
        $table = CustomTable::getEloquent(strval($tableKey));
        if (!isset($table) || $table->enableAccess() !== true) {
            abort(403);
        }
        /** @var CustomValue|null $record */
        $record = $table->getValueQuery()->where('id', intval($id))->first();
        if (!isset($record) || $record->enableAccess() !== true) {
            abort(404);
        }
        $run = AiAgentRun::query()->where('id', intval($runId))
            ->where('table_name', strval($table->table_name))->where('record_id', intval($record->id))->first();
        if (!$run instanceof AiAgentRun) {
            abort(404);
        }
        return [$run, $record];
    }
}
