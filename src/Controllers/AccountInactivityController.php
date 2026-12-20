<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AccountStatusLog;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\AccountInactivity;
use Exceedone\Exment\Services\AccountSuspensions;
use Exceedone\Exment\Services\Storage\ValueKey;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The accounts not used and the accounts stopped (ISS00151, stage 1), for the system
 * administrators while the feature is on: the settings (the days, who is not counted), stop an
 * account by hand, bring one back, and the records.
 */
class AccountInactivityController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('account_inactivity.header'), exmtrans('account_inactivity.header'), exmtrans('account_inactivity.description'), 'fa-user-times');
    }

    protected static function guard(): void
    {
        $user = \Exment::user();
        // the system administrators: the setting, and the role groups with "system" (who count for the last one)
        if (!($user instanceof LoginUser) || !AccountSuspensions::isAdministratorLogin($user) || !AccountInactivity::enabled()) {
            abort(403);
        }
    }

    protected static function me(): ?int
    {
        $id = \Exment::getUserId();
        return is_null($id) ? null : intval($id);
    }

    public function index(Request $request, Content $content): Content
    {
        static::guard();
        $this->AdminContent($content);
        $logins = LoginUser::query()->where(function ($query) {
            $query->whereNotNull('suspended_at')->orWhereNotNull('inactivity_warned_at');
        })->orderByDesc('suspended_at')->orderByDesc('inactivity_warned_at')->limit(500)->get()->unique('base_user_id');
        $logs = AccountStatusLog::query()->orderByDesc('id')->limit(300)->get();
        $leavers = AccountInactivity::leavers();
        $withoutOrganization = AccountInactivity::withoutOrganization();
        $ids = $logins->pluck('base_user_id')->merge($logs->pluck('base_user_id'))->merge($logs->pluck('by_user_id'))->merge(AccountInactivity::settings()['excluded_users'])
            ->merge(array_keys($leavers))->merge($withoutOrganization)->filter()->unique()->values();
        $users = getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->whereIn('id', $ids)->get()->keyBy('id');
        $content->row(view('exment::account_inactivity.index', [
            'settings' => AccountInactivity::settings(),
            'logins' => $logins,
            'logs' => $logs,
            'users' => $users,
            'dateColumns' => AccountInactivity::dateColumns(),
            'leavers' => $leavers,
            'withoutOrganization' => $withoutOrganization,
        ]));
        return $content;
    }

    public function settings(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $request->validate([
            'warn_days' => 'required|integer|min:1|max:3650',
            'stop_days' => 'required|integer|min:0|max:3650',
            'excluded' => 'nullable|string|max:4000',
            'leave_column' => 'nullable|string|max:100',
            'leave_action' => 'nullable|in:' . implode(',', AccountInactivity::LEAVE_ACTIONS),
        ]);
        $excluded = [];
        foreach (preg_split('/[\r\n,]+/', strval($request->get('excluded', ''))) ?: [] as $text) {
            $login = static::findUser(trim($text));
            if (isset($login)) {
                $excluded[] = intval($login->base_user_id);
            }
        }
        // stopping at the leaving dates, newly or with another column: the people stopped the next
        // night are counted and shown first; saved when the count is confirmed
        $before = AccountInactivity::settings();
        $column = strval($request->get('leave_column', ''));
        if ($request->get('leave_action') === 'stop' && $column !== ''
            && ($before['leave_action'] !== 'stop' || $before['leave_column'] !== $column)) {
            $count = count(AccountInactivity::leavers(null, $column));
            if (strval($request->get('confirm_stop', '')) !== strval($count)) {
                admin_toastr(exmtrans('account_inactivity.confirm_stop', ['count' => $count, 'max' => AccountInactivity::leaveLimit()]), 'warning');
                return redirect()->to(admin_url('account_inactivity'))->withInput()->with('account_inactivity_confirm', $count);
            }
        }
        AccountInactivity::save([
            'warn_days' => $request->get('warn_days'),
            'stop_days' => $request->get('stop_days'),
            'exclude_admins' => boolval($request->get('exclude_admins', false)),
            'exclude_api' => boolval($request->get('exclude_api', false)),
            'excluded_users' => $excluded,
            'leave_column' => $request->get('leave_column'),
            'leave_action' => $request->get('leave_action'),
        ]);
        admin_toastr(exmtrans('common.message.success_execute'));
        return redirect()->to(admin_url('account_inactivity'));
    }

    public function suspend(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $request->validate(['user' => 'required|string|max:256', 'reason' => 'required|string|max:500']);
        $login = static::findUser(strval($request->get('user')));
        if (!isset($login)) {
            admin_toastr(exmtrans('account_inactivity.not_found'), 'error');
            return redirect()->to(admin_url('account_inactivity'));
        }
        try {
            AccountSuspensions::suspend($login, strval($request->get('reason')), static::me());
            admin_toastr(exmtrans('account_inactivity.suspended'));
        } catch (\InvalidArgumentException $e) {
            admin_toastr($e->getMessage(), 'error');
        }
        return redirect()->to(admin_url('account_inactivity'));
    }

    public function restore(Request $request, string $id): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $request->validate(['reason' => 'required|string|max:500']);
        /** @var LoginUser $login */
        $login = LoginUser::query()->findOrFail($id);
        try {
            AccountSuspensions::restore($login, strval($request->get('reason', '')), static::me());
            admin_toastr(exmtrans('account_inactivity.restored'));
        } catch (\InvalidArgumentException $e) {
            admin_toastr($e->getMessage(), 'error');
        }
        return redirect()->to(admin_url('account_inactivity'));
    }

    /** A login by the mail address or the code of its user. */
    protected static function findUser(string $text): ?LoginUser
    {
        if ($text === '') {
            return null;
        }
        $model = getModelName(SystemTableName::USER);
        $user = $model::query()->withoutGlobalScopes()->where(function ($query) use ($text) {
            $query->where(ValueKey::of(SystemTableName::USER, 'email'), $text)->orWhere(ValueKey::of(SystemTableName::USER, 'user_code'), $text);
        })->first();
        if (!isset($user)) {
            return null;
        }
        /** @var LoginUser|null $login */
        $login = LoginUser::query()->where('base_user_id', $user->id)->orderBy('id')->first();
        return $login;
    }
}
