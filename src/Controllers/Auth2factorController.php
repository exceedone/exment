<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Auth2factor\Auth2factorService;
use Exceedone\Exment\Services\Auth2factor\Auth2factorSettings;
use Exceedone\Exment\Services\Auth2factor\Providers\Email;
use Illuminate\Http\Request;

/**
 * For login controller 2 factor
 */
class Auth2factorController extends \ExmentAdminCore\Admin\Controllers\AuthController
{
    use AuthTrait;

    /**
     * User logout.
     */
    // @phpstan-ignore-next-line
    public function logout(Request $request)
    {
        $this->guard()->logout();

        $request->session()->invalidate();

        return redirect(config('admin.route.prefix'));
    }

    /**
     * The page that asks for the code; in the grace period, the page that asks the user to register
     * (with "later" and "register now").
     *
     * @return mixed
     */
    public function index()
    {
        $user = \Exment::user();
        if ($user instanceof LoginUser && !boolval(session(Auth2factorService::SESSION_ENROLLING)) && Auth2factorSettings::inGrace($user)) {
            $deadline = Auth2factorSettings::graceDeadline($user);
            return view('exment::auth.2factor.2factor-grace', $this->getLoginPageData([
                'grace_message' => exmtrans('2factor.message.grace', ['date' => $deadline ? $deadline->format('Y/m/d') : '']),
            ]));
        }

        return Auth2factorService::getProvider()->index();
    }

    /**
     * "Later": in the grace period, the user goes on without the 2-step verification this time.
     *
     * @return mixed
     */
    public function later(Request $request)
    {
        $user = \Exment::user();
        if (!$user instanceof LoginUser || !Auth2factorSettings::inGrace($user)) {
            return redirect(admin_url('auth-2factor'));
        }
        $deadline = Auth2factorSettings::graceDeadline($user);
        // good until the end of the grace period: after it, the code is asked again
        Auth2factorService::markSession($deadline);
        $request->session()->regenerate();
        Auth2factorService::writeLog($user, 'later', ['deadline' => $deadline ? $deadline->format('Y-m-d H:i:s') : null]);

        return redirect(admin_url(''));
    }

    /**
     * "Register now": the page of the provider (the mail of the registration of the authenticator
     * app, or a code by mail).
     *
     * @return mixed
     */
    public function enroll(Request $request)
    {
        $user = \Exment::user();
        if (!$user instanceof LoginUser) {
            return redirect(admin_url('auth-2factor'));
        }
        session([Auth2factorService::SESSION_ENROLLING => true]);
        $provider = Auth2factorService::getProvider();
        // the code by mail is sent now (it was not sent at the login in the grace period)
        if ($provider instanceof \Exceedone\Exment\Services\Auth2factor\Providers\Email) {
            // one mail in a while: the code of the mail sent before is still valid
            if (!Auth2factorService::enrollMailAllowed($user, 'email')) {
                return redirect(admin_url('auth-2factor'))->with('status', Auth2factorService::enrollMailWaitMessage($user, 'email'));
            }
            $provider->insertVerify();
        }
        return redirect(admin_url('auth-2factor'));
    }

    /**
     * "Send the code again": a new code by mail, at most once in a while for a user.
     *
     * @return mixed
     */
    public function resend(Request $request)
    {
        $user = \Exment::user();
        $provider = Auth2factorService::getProvider();
        $grace = $user instanceof LoginUser && !boolval(session(Auth2factorService::SESSION_ENROLLING)) && Auth2factorSettings::inGrace($user);
        if (!$user instanceof LoginUser || !$provider instanceof Email || $grace) {
            return redirect(admin_url('auth-2factor'));
        }

        $wait = $provider->sendFromPage($user);
        if ($wait > 0) {
            return redirect(admin_url('auth-2factor'))
                ->with(Email::SESSION_RESEND_WAIT, exmtrans('2factor.message.code_resend_wait', ['seconds' => $wait]));
        }
        return redirect(admin_url('auth-2factor'))
            ->with(Email::SESSION_RESENT, exmtrans('2factor.message.code_resent'));
    }

    /**
     * Handle calls to missing methods on the controller.
     *
     * @param  string  $method
     * @param  array   $parameters
     * @return mixed
     *
     * @throws \BadMethodCallException
     */
    // @phpstan-ignore-next-line
    public function __call($method, $parameters)
    {
        $provider = Auth2factorService::getProvider();
        if (method_exists($provider, $method)) {
            return $provider->$method();
        }

        // a page of another provider (e.g. the registration of Google Authenticator while a code is
        // sent by mail, its library not installed): the page that asks for the code
        if (in_array($method, ['sendmail', 'register'], true)) {
            return redirect(admin_url('auth-2factor'));
        }

        parent::__call($method, $parameters);
    }
}
