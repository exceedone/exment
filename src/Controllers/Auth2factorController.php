<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\Auth2factor\Auth2factorService;
use Illuminate\Http\Request;

/**
 * For login controller 2 factor
 */
class Auth2factorController extends \ExmentAdminCore\Admin\Controllers\AuthController
{
    use AuthTrait;

    /**
     * User logout.
     */
    // @phpstan-ignore-next-line
    public function logout(Request $request)
    {
        $this->guard()->logout();

        $request->session()->invalidate();

        return redirect(config('admin.route.prefix'));
    }

    /**
     * Handle calls to missing methods on the controller.
     *
     * @param  string  $method
     * @param  array   $parameters
     * @return mixed
     *
     * @throws \BadMethodCallException
     */
    // @phpstan-ignore-next-line
    public function __call($method, $parameters)
    {
        $provider = Auth2factorService::getProvider();
        if (method_exists($provider, $method)) {
            return $provider->$method();
        }

        // a page of another provider (e.g. the registration of Google Authenticator while a code is
        // sent by mail, its library not installed): the page that asks for the code
        if (in_array($method, ['sendmail', 'register'], true)) {
            return redirect(admin_url('auth-2factor'));
        }

        parent::__call($method, $parameters);
    }
}
