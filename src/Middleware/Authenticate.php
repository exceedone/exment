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
            // a guest, while the guests are off or after the guest's end date: signed out (ISS02980)
            $user = \Auth::guard(Define::AUTHENTICATE_KEY_WEB)->user();
            if ($user instanceof \Exceedone\Exment\Model\LoginUser && !\Exceedone\Exment\Services\Guest\GuestPolicy::mayEnter($user)) {
                \Auth::guard(Define::AUTHENTICATE_KEY_WEB)->logout();
                $request->session()->invalidate();
                return redirect()->guest(admin_base_path('auth/login'))->withErrors(['username' => exmtrans('guest.cannot_enter')]);
            }
        } else {
            return redirect()->guest(admin_base_path('auth/login'));
        }

        return $next($request);
    }
}
