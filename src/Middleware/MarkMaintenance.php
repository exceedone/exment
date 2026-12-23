<?php

namespace Exceedone\Exment\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * The maintenance of Laravel ("artisan down", also during an update) answers 503 before MarkResponse. With the mark of
 * Exment the screen can say that nothing was saved (form_limit.js). A 503 without the mark was given by something in
 * front of the site: Apache gives one when PHP ended in the middle of a request, and that may have been saved.
 *
 * Only the 503 of the maintenance: any other answer stays as it was.
 */
class MarkMaintenance
{
    /**
     * @param Request $request
     * @param Closure $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        if ($response instanceof \Symfony\Component\HttpFoundation\Response && $response->getStatusCode() === 503
            && app()->isDownForMaintenance()) {
            $response->headers->set(MarkResponse::HEADER, '1');
        }

        return $response;
    }
}
