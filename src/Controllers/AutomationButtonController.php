<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Automation\Automations;
use Exceedone\Exment\Services\Automation\Destinations;
use Exceedone\Exment\Services\Automation\FlowText;
use Exceedone\Exment\Services\Automation\RunContext;
use Exceedone\Exment\Services\Automation\Triggers;
use Illuminate\Http\Request;

/**
 * The button of an automation pressed on the data page (ISS00165): the flow of trigger "button"
 * runs on the record, as its maker (checked at the run). Only while the feature is used, only a
 * flow turned on for this table, only for a person who may change the record (the same check as
 * the button: Triggers::buttonsFor).
 *
 * Run here, not by the queue worker (ISS03086): the person pressed it and waits for it, and the
 * page shows its result (done, or why not) and the record as the flow left it. The saves made by
 * its actions start the next flows in the same chain, here too (Triggers::queued()).
 */
class AutomationButtonController extends AdminControllerBase
{
    /**
     * @return \Illuminate\Http\RedirectResponse
     */
    public function press(Request $request, string $tableKey, string|int $id, string|int $flowId)
    {
        $table = CustomTable::getEloquent($tableKey);
        $record = isset($table) && is_numeric($id) ? $table->getValueModel(intval($id)) : null;
        if (!isset($record)) {
            abort(404);
        }
        $flow = Triggers::buttonsFor($record)->first(fn ($flow) => $flow->id === intval($flowId));
        if (!isset($flow)) {
            abort(404);
        }

        $result = \Exceedone\Exment\Services\Automation\RunLimits::chain(fn () => Automations::run($flow, new RunContext($record, 'button'), Destinations::all()));
        if ($result['status'] === 'success' && $result['reason'] === '') {
            admin_toastr(exmtrans('automation.screen.button_done', ['name' => $flow->name]));
        } else {
            $reason = FlowText::reason($result['reason']);
            admin_toastr(exmtrans('automation.screen.button_failed', ['name' => $flow->name]) . ($reason !== '' ? ' ' . $reason : ''), 'error');
        }
        return redirect()->to($record->getUrl());
    }
}
