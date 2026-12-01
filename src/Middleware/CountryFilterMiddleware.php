<?php

namespace Exceedone\Exment\Middleware;

use Exceedone\Exment\Enums\ErrorCode;
use Exceedone\Exment\Services\CountryFilter\CountryFilter;
use Illuminate\Http\Request;

/**
 * The access by country (ISS00103): a request from a country not chosen is stopped, before the
 * login. The parameter is the place: "web" (the pages of a login user), "login" (the login pages),
 * "api". The address is $request->ip(): X-Forwarded-For counts only through the proxies Laravel
 * trusts (TrustProxies), so it cannot be written by the one who asks.
 */
class CountryFilterMiddleware
{
    /**
     * @param \Closure(Request): mixed $next
     * @return mixed
     */
    public function handle(Request $request, \Closure $next, string $where = 'web')
    {
        try {
            // turned off on the server: the lines of .htaccess go too
            \Exceedone\Exment\Services\CountryFilter\Htaccess::removeWhenDisabled();
            if (!CountryFilter::active() || !CountryFilter::covers($where)) {
                return $next($request);
            }
            if (CountryFilter::passes($request->ip(), CountryFilter::settings(), strval($request->server->get('REMOTE_ADDR', '')))) {
                return $next($request);
            }
        } catch (\Throwable $e) {
            // the filter broken: as without it (the IP filter and the login still work)
            \Log::warning('[CountryFilter] ' . get_class($e));
            return $next($request);
        }
        CountryFilter::count();
        if ($where === 'api') {
            return abortJson(403, ErrorCode::DISAPPROVAL_IP());
        }
        return response(view('exment::exception.ipfilter'), 403);
    }
}
