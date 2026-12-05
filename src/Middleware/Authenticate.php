<?php

namespace Exceedone\Exment\Middleware;

use Closure;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Define;

class Authenticate extends \ExmentAdminCore\Admin\Middleware\Authenticate
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure                 $next
     *
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        // Get System config
        $shouldPassThrough = shouldPassThrough(false);
        if ($shouldPassThrough) {
            return $next($request);
        }

        // Get System config
        $initialized = System::initialized();
        // if path is not "initialize" and not installed, then redirect to initialize
        if (!shouldPassThrough(true) && !$initialized) {
            $request->session()->invalidate();
            return redirect()->guest(admin_base_path('initialize'));
        }

        if (\Auth::guard(Define::AUTHENTICATE_KEY_WEB)->check()) {
            \Exment::setGuard(Define::AUTHENTICATE_KEY_WEB);
            // a stopped account (ISS00151), a guest while the guests are off or after its end date
            // (ISS02980): signed out (Services\AccountGate, the same for every door)
            $user = \Auth::guard(Define::AUTHENTICATE_KEY_WEB)->user();
            $refusal = $user instanceof \Exceedone\Exment\Model\LoginUser ? \Exceedone\Exment\Services\AccountGate::refusal($user) : null;
            if (isset($refusal)) {
                \Auth::guard(Define::AUTHENTICATE_KEY_WEB)->logout();
                $request->session()->invalidate();
                return redirect()->guest(admin_base_path('auth/login'))->withErrors(['username' => $refusal]);
            }
            // a user switched to a guest (or back): the sessions signed in before end (ISS02980)
            if ($user instanceof \Exceedone\Exment\Model\LoginUser && isset($user->sessions_valid_from)) {
                $signedInAt = $request->session()->get(\Exceedone\Exment\Services\UserApiKeys::SESSION_SIGNED_IN_AT);
                if (!\Exceedone\Exment\Services\Guest\GuestSwitches::sessionValid($user, is_numeric($signedInAt) ? intval($signedInAt) : null)) {
                    \Auth::guard(Define::AUTHENTICATE_KEY_WEB)->logout();
                    $request->session()->invalidate();
                    return redirect()->guest(admin_base_path('auth/login'));
                }
            }
        } else {
            return redirect()->guest(admin_base_path('auth/login'));
        }

        return $next($request);
    }
}
