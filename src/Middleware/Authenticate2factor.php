<?php

namespace Exceedone\Exment\Middleware;

use Closure;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Auth2factor\Auth2factorService;
use Exceedone\Exment\Services\Auth2factor\Auth2factorSettings;
use Exceedone\Exment\Services\Auth2factor\RememberedDevices;

class Authenticate2factor extends \ExmentAdminCore\Admin\Middleware\Authenticate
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
        // not use 2 factor, go next; a guest passes two factors when the rules of the guests say so (ISS02980)
        $user = \Exment::user();
        $guest = $user instanceof \Exceedone\Exment\Model\LoginUser && \Exceedone\Exment\Services\Guest\GuestRules::requires2factor($user);
        // the switch and the start as they are now (one query): not the settings read at the start
        // of this request or kept in the cache, so that a change takes effect at once
        $current = Auth2factorSettings::current();
        if (!$guest && !Auth2factorSettings::enabled($current)) {
            return $next($request);
        }

        // check url
        $excepts = [
            admin_base_path('auth-2factor'),
            admin_base_path('auth-2factor/verify'),
            admin_base_path('auth-2factor/resend'),
            admin_base_path('auth-2factor/logout'),
            admin_base_path('auth-2factor/google/sendmail'),
            admin_base_path('auth-2factor/google/register'),
            // the grace period: "later" and "register now"
            admin_base_path('auth-2factor/later'),
            admin_base_path('auth-2factor/enroll'),
        ];
        foreach ($excepts as $except) {
            if ($except !== '/') {
                $except = trim($except, '/');
            }

            if ($request->is($except)) {
                return $next($request);
            }
        }

        // the session: passed, and still good (not before the 2-step verification was turned on,
        // not after the end of "later" in the grace period)
        if (!Auth2factorService::sessionPasses($current)) {
            if (boolval(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR))) {
                Auth2factorService::forgetSession();
            }
            // a browser the user asked to remember: the code is not asked until it is over
            if ($user instanceof LoginUser && RememberedDevices::passes($user, $request)) {
                Auth2factorService::passByRememberedDevice($user);
                return $next($request);
            }
            return redirect(admin_url('auth-2factor'));
        }

        return $next($request);
    }
}
