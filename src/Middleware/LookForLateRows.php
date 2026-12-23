<?php

namespace Exceedone\Exment\Middleware;

use Exceedone\Exment\Services\Storage\LateRows;
use Illuminate\Http\Request;

/**
 * After the response of a web request: the converted tables whose time has come are looked at for rows written late
 * (LateRows), a part of a second at a time. So a site without a cron and without a queue has it too. Nobody waits for it
 * where PHP gives the answer to the browser before (PHP-FPM, LiteSpeed); elsewhere (mod_php) the browser may wait for the
 * end of the request, and it takes a fifth of a second (and a second more, when another save holds a row; it is tried again
 * ten minutes later then). It never changes the answer and never fails it.
 */
class LookForLateRows
{
    /** Seconds, when the browser has its answer already. */
    public const AFTER_THE_ANSWER = 1.0;
    /** Seconds, when the browser may wait for the end of the request. */
    public const WHILE_IT_WAITS = 0.2;

    /**
     * @return mixed
     */
    public function handle(Request $request, \Closure $next)
    {
        return $next($request);
    }

    /**
     * @param Request $request
     * @param mixed $response
     */
    public function terminate($request, $response): void
    {
        try {
            if (LateRows::due()) {
                LateRows::lookDue(static::seconds(), true);
            }
        } catch (\Throwable $e) {
            // the database is down, or Exment is not installed yet: the page had its own answer
            try {
                \Log::debug('storage: no look for rows written late: ' . $e->getMessage());
            } catch (\Throwable $ignored) {
                // no log either
            }
        }
    }

    public static function seconds(): float
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request') ? self::AFTER_THE_ANSWER : self::WHILE_IT_WAITS;
    }
}
