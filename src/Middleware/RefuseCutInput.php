<?php

namespace Exceedone\Exment\Middleware;

use Closure;
use Exceedone\Exment\Services\InputCut;
use Illuminate\Http\Request;

/**
 * Refuse a request of which PHP dropped a part (max_input_vars), before anything is written.
 * Before the token is checked: the token is one of the last fields, so it is dropped as well.
 */
class RefuseCutInput
{
    /**
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        return InputCut::isCut($request) ? \Exment::inputCutResponse($request) : $next($request);
    }
}
