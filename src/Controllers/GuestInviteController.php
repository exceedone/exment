<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\Guest\GuestInvitations;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * The link of an invitation (ISS02980, part 2), without signing in: the person chooses a name and a
 * password and accepts the terms; then they sign in as a guest. Nothing while the feature is off; a
 * used, expired or revoked link only says so.
 */
class GuestInviteController extends Controller
{
    /**
     * The data of the pages of the login (the name, the logo, the background of the site).
     *
     * @param array<string, mixed> $array
     * @return array<string, mixed>
     */
    protected static function loginPageData(array $array): array
    {
        return app(AuthController::class)->getLoginPageData($array);
    }

    /**
     * @return \Illuminate\Contracts\View\View
     */
    public function show(string $token)
    {
        $invitation = GuestPolicy::enabled() ? GuestInvitations::find($token) : null;
        if (!isset($invitation)) {
            return view('exment::auth.guest_invite', static::loginPageData(['token' => null, 'email' => null, 'company' => null, 'passwordOnly' => false]));
        }
        return view('exment::auth.guest_invite', static::loginPageData([
            'token' => $token,
            'email' => $invitation->email,
            'company' => $invitation->company,
            // a person already a guest: only the password
            'passwordOnly' => isset($invitation->for_user_id),
        ]));
    }

    /**
     * @return \Illuminate\Http\RedirectResponse
     */
    public function accept(Request $request, string $token)
    {
        $invitation = GuestPolicy::enabled() ? GuestInvitations::find($token) : null;
        if (!isset($invitation)) {
            return redirect()->to(GuestInvitations::url($token));
        }
        $passwordOnly = isset($invitation->for_user_id);
        $request->validate(($passwordOnly ? [] : ['user_name' => 'required|string|max:256']) + [
            'password' => get_password_rule(true, null),
            'terms' => 'accepted',
        ]);
        try {
            if ($passwordOnly) {
                GuestInvitations::acceptPassword($invitation, strval($request->get('password')));
            } else {
                GuestInvitations::accept($invitation, strval($request->get('user_name')), strval($request->get('password')));
            }
        } catch (\InvalidArgumentException $e) {
            return redirect()->to(GuestInvitations::url($token))->withErrors(['user_name' => $e->getMessage()]);
        }
        admin_toastr(exmtrans('guest.invite.accepted'));
        return redirect()->to(admin_url('auth/login'));
    }
}
