<?php

namespace Exceedone\Exment\Controllers;

use Carbon\Carbon;
use Exceedone\Exment\Model\GuestInvitation;
use Exceedone\Exment\Model\GuestProfile;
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
        $content->row(view('exment::guest.index', [
            'invitations' => GuestInvitation::query()->orderByDesc('id')->limit(200)->get(),
            'profiles' => GuestProfile::query()->orderByDesc('id')->limit(500)->get(),
            'users' => getModelName(\Exceedone\Exment\Enums\SystemTableName::USER)::query()->withoutGlobalScopes()
                ->whereIn('id', GuestProfile::query()->pluck('base_user_id'))->get()->keyBy('id'),
            'days' => GuestInvitations::DAYS,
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
            GuestInvitations::end($login);
            admin_toastr(exmtrans('guest.ended'));
        }
        return redirect()->to(admin_url('guests'));
    }
}
