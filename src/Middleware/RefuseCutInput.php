<?php

namespace Exceedone\Exment\Middleware;

use Closure;
use Exceedone\Exment\Services\InputCut;
use Illuminate\Http\Request;

/**
 * Refuse a request of which PHP dropped a part (max_input_vars, max_file_uploads), before anything is written.
 * Before the token is checked: the token is one of the last fields, so it is dropped as well.
 */
class RefuseCutInput
{
    /**
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $cause = InputCut::cause($request);
        return is_null($cause) ? $next($request) : \Exment::inputCutResponse($request, function () use ($request, $cause) {
            return InputCut::message($request, $cause);
        }, $cause === InputCut::FIELDS);
    }
}
