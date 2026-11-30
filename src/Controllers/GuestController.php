<?php

namespace Exceedone\Exment\Controllers;

use Carbon\Carbon;
use Exceedone\Exment\Model\GuestInvitation;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\GuestSwitch;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Guest\GuestInvitations;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The guests (ISS02980, part 2) for system administrators while the feature is on: the
 * invitations (invite by mail, revoke one waiting) and the guests (their end date, stop one now).
 */
class GuestController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('guest.header'), exmtrans('guest.header'), exmtrans('guest.description'), 'fa-user-secret');
    }

    protected static function guard(): void
    {
        $user = \Exment::user();
        if (!isset($user) || !$user->isAdministrator() || GuestPolicy::is($user) || !GuestPolicy::enabled()) {
            abort(403);
        }
    }

    public function index(Request $request, Content $content): Content
    {
        static::guard();
        $this->AdminContent($content);
        $tab = in_array($request->get('tab'), ['guests', 'invitations', 'records'], true) ? strval($request->get('tab')) : 'guests';
        $records = GuestSwitch::query()->orderByDesc('id')->limit(300)->get();
        // the guests of SSO or LDAP only (no password of Exment yet): the link may be sent again
        $withPassword = LoginUser::query()->whereNull('login_provider')->whereIn('base_user_id', GuestProfile::query()->select('base_user_id'))
            ->pluck('base_user_id')->map(fn ($id) => intval($id))->all();
        $content->row(view('exment::guest.index', [
            'tab' => $tab,
            'withPassword' => $withPassword,
            'records' => $records,
            'recordUsers' => getModelName(\Exceedone\Exment\Enums\SystemTableName::USER)::query()->withoutGlobalScopes()
                ->whereIn('id', $records->pluck('base_user_id')->merge($records->pluck('switched_user_id'))->filter()->unique()->values())->get()->keyBy('id'),
            'invitations' => GuestInvitation::query()->orderByDesc('id')->limit(200)->get(),
            'profiles' => GuestProfile::query()->orderByDesc('id')->limit(500)->get(),
            'users' => getModelName(\Exceedone\Exment\Enums\SystemTableName::USER)::query()->withoutGlobalScopes()
                ->whereIn('id', GuestProfile::query()->pluck('base_user_id'))->get()->keyBy('id'),
            'days' => GuestInvitations::DAYS,
            'rules' => \Exceedone\Exment\Services\Guest\GuestRules::get(),
            'guestCount' => \Exceedone\Exment\Services\Guest\GuestRules::activeGuests(),
            'waitingCount' => \Exceedone\Exment\Services\Guest\GuestRules::waitingInvitations(),
            'maxGuests' => \Exceedone\Exment\Services\Guest\GuestRules::maxGuests(),
            'userCount' => \Exceedone\Exment\Services\Guest\GuestRules::userCount(),
        ]));
        return $content;
    }

    public function invite(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $request->validate([
            'email' => 'required|email|max:256',
            'company' => 'nullable|string|max:256',
            'purpose' => 'nullable|string|max:2000',
            'guest_until' => 'nullable|date|after:today',
        ]);
        try {
            GuestInvitations::invite(strval($request->get('email')), $request->get('company'), $request->get('purpose'), $request->get('guest_until'),
                is_null(\Exment::getUserId()) ? null : intval(\Exment::getUserId()));
            admin_toastr(exmtrans('guest.invite.sent', ['email' => strval($request->get('email'))]));
        } catch (\InvalidArgumentException $e) {
            admin_toastr($e->getMessage(), 'error');
        } catch (\Throwable $e) {
            \Log::error($e);
            admin_toastr(exmtrans('error.mailsend_failed'), 'error');
        }
        return redirect()->to(admin_url('guests'));
    }

    /**
     * The rules of the guests (ISS02980, part 4): the domains, how many, two factors.
     */
    public function rules(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $request->validate([
            'allowed_domains' => 'nullable|string|max:4000',
            'denied_domains' => 'nullable|string|max:4000',
            'max_guests' => 'nullable|integer|min:1',
            'idle_days' => 'nullable|integer|min:0|max:3650',
        ]);
        \Exceedone\Exment\Services\Guest\GuestRules::save([
            'allowed_domains' => strval($request->get('allowed_domains', '')),
            'denied_domains' => strval($request->get('denied_domains', '')),
            'max_guests' => $request->get('max_guests'),
            'require_2factor' => boolval($request->get('require_2factor', false)),
            'idle_days' => $request->get('idle_days'),
        ]);
        admin_toastr(exmtrans('common.message.success_execute'));
        return redirect()->to(admin_url('guests'));
    }

    public function revoke(string $id): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        /** @var GuestInvitation $invitation */
        $invitation = GuestInvitation::query()->findOrFail($id);
        GuestInvitations::revoke($invitation);
        admin_toastr(exmtrans('guest.invite.revoked'));
        return redirect()->to(admin_url('guests'));
    }

    public function end(string $id): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        /** @var LoginUser $login */
        $login = LoginUser::query()->findOrFail($id);
        if (GuestPolicy::is($login)) {
            GuestInvitations::end($login, static::me());
            admin_toastr(exmtrans('guest.ended'));
        }
        return redirect()->to(admin_url('guests'));
    }

    /** The link to choose a password sent again (a person of SSO or LDAP only). */
    public function passwordLink(string $id): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        /** @var LoginUser $login */
        $login = LoginUser::query()->findOrFail($id);
        try {
            \Exceedone\Exment\Services\Guest\GuestSwitches::resendPasswordLink($login, static::me());
            admin_toastr(exmtrans('guest.password.resent'));
        } catch (\InvalidArgumentException $e) {
            admin_toastr($e->getMessage(), 'error');
        }
        return redirect()->to(admin_url('guests') . '?tab=guests');
    }

    /** A later end date for a guest; one that has ended comes back (a reason, kept in the records). */
    public function extend(Request $request, string $id): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $request->validate([
            'guest_until' => 'required|date|after:today',
            'reason' => 'required|string|max:2000',
        ]);
        /** @var LoginUser $login */
        $login = LoginUser::query()->findOrFail($id);
        try {
            $back = GuestPolicy::profileOf($login)?->isExpired() ?? false;
            \Exceedone\Exment\Services\Guest\GuestSwitches::extend($login, Carbon::parse(strval($request->get('guest_until'))), strval($request->get('reason')), static::me());
            admin_toastr(exmtrans($back ? 'guest.extend.back_done' : 'guest.extend.done'));
        } catch (\InvalidArgumentException $e) {
            admin_toastr($e->getMessage(), 'error');
        }
        return redirect()->to(admin_url('guests') . '?tab=guests');
    }

    protected static function me(): ?int
    {
        $id = \Exment::getUserId();
        return is_null($id) ? null : intval($id);
    }
}
