<?php

namespace Exceedone\Exment\Middleware;

use Exceedone\Exment\Auth\Permission;
use ExmentAdminCore\Admin\Facades\Admin;
use ExmentAdminCore\Admin\Middleware\Permission as AdminCorePermission;
use Illuminate\Http\Request;

/**
 * The permission of the routes of the admin pages (admin.permission), as admin-core's, but a
 * page refused is the page of Exment (Auth\Permission::error(): the message, whom to ask and the
 * way back home), not a red bar alone.
 */
class AdminPermission extends AdminCorePermission
{
    /**
     * @param \Illuminate\Http\Request $request
     * @param \Closure                 $next
     * @param array<mixed>             $args
     *
     * @return mixed
     */
    public function handle(Request $request, \Closure $next, ...$args)
    {
        if (config('admin.check_route_permission') === false) {
            return $next($request);
        }

        if (!Admin::user() || !empty($args) || $this->shouldPassThrough($request)) {
            return $next($request);
        }

        if ($this->checkRoutePermission($request)) {
            return $next($request);
        }

        if (!Admin::user()->allPermissions()->first(function ($permission) use ($request) {
            return $permission->shouldPassThrough($request);
        })) {
            Permission::error();
        }

        return $next($request);
    }
}
