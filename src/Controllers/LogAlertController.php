<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\LogAlert;
use Exceedone\Exment\Services\LogManagement\LogAlerts;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The alerts of the logs (ISS00150, stage 1), for the system administrators while the feature is
 * on: the conditions, and the alerts made (the latest 300).
 */
class LogAlertController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('log_alerts.header'), exmtrans('log_alerts.header'), exmtrans('log_alerts.description'), 'fa-exclamation-triangle');
    }

    protected static function guard(): void
    {
        $user = \Exment::user();
        if (!isset($user) || !$user->isAdministrator() || !LogAlerts::enabled()) {
            abort(403);
        }
    }

    public function index(Request $request, Content $content): Content
    {
        static::guard();
        $alerts = LogAlert::query()->orderByDesc('id')->limit(300)->get();
        $users = getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->whereIn('id', $alerts->pluck('base_user_id')->filter()->unique()->values())->get()->keyBy('id');
        $this->AdminContent($content);
        $content->row(view('exment::log_alerts.index', [
            'settings' => LogAlerts::settings(),
            'alerts' => $alerts,
            'users' => $users,
        ]));
        return $content;
    }

    public function settings(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $request->validate([
            'export_times' => 'required|integer|min:0|max:100000',
            'read_rows' => 'required|integer|min:0|max:1000000',
            'night_from' => 'required|integer|min:0|max:23',
            'night_to' => 'required|integer|min:0|max:23',
            'fail_user' => 'required|integer|min:0|max:10000',
            'fail_ip' => 'required|integer|min:0|max:100000',
            'quiet_hours' => 'required|integer|min:1|max:168',
        ]);
        LogAlerts::save($request->only(['export_times', 'read_rows', 'night_from', 'night_to', 'fail_user', 'fail_ip', 'quiet_hours'])
            + ['weekend' => boolval($request->get('weekend', false))]);
        admin_toastr(exmtrans('common.message.success_execute'));
        return redirect()->to(admin_url('log_alerts'));
    }
}
