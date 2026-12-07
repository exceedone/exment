<?php

namespace Exceedone\Exment\Middleware;

use Closure;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Tuning\UsageMeter;

/**
 * Counts how the pages are used for the performance advice (ISS03041), while its feature is on:
 * the time and the queries of each request (UsageMeter). Off, it reads the setting only.
 */
class TuningUsage
{
    /**
     * @param \Illuminate\Http\Request $request
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        if (!Features::enabled(UsageMeter::FEATURE)) {
            return $next($request);
        }
        $queries = 0;
        \DB::listen(function () use (&$queries) {
            $queries++;
        });
        $start = microtime(true);
        $response = $next($request);
        try {
            $key = UsageMeter::keyOf($request);
            if ($key !== null) {
                UsageMeter::record($key, (microtime(true) - $start) * 1000, $queries);
            }
        } catch (\Throwable $e) {
            // the count is not the page: never stop it
        }
        return $response;
    }
}
