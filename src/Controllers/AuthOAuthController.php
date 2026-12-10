<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\Login\LoginService;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Exceptions\SsoLoginErrorException;
use Illuminate\Http\Request;

/**
 * For login oauth controller
 */
class AuthOAuthController extends \ExmentAdminCore\Admin\Controllers\AuthController
{
    use AuthTrait;

    public function __construct()
    {
        $this->maxAttempts = \Exceedone\Exment\Services\Login\LoginThrottle::maxAttempts();
        $this->decayMinutes = \Exceedone\Exment\Services\Login\LoginThrottle::decayMinutes();

        $this->throttle = config("exment.throttle", true);
    }

    /**
     * Login page using provider (SSO).
     *
     * @return \Illuminate\Contracts\View\Factory|\Illuminate\Http\RedirectResponse|\Illuminate\View\View
     */
    // @phpstan-ignore-next-line
    public function getLoginProvider(Request $request, $login_provider)
    {
        if ($this->guard()->check()) {
            return redirect($this->redirectPath());
        }

        $error_url = admin_url('auth/login');
        try {
            // provider check
            $socialiteProvider = LoginSetting::getSocialiteProvider($login_provider);
            if (!isset($socialiteProvider)) {
                abort(404);
            }
            return $socialiteProvider->redirect();
        }
        // Sso exception
        catch (SsoLoginErrorException $ex) {
            if ($ex->hasAdminError()) {
                \Log::error($ex);
            }

            return redirect($error_url)->withInput()->withErrors(
                ['sso_error' => $ex->getSsoErrorMessage()]
            );
        } catch (\Exception $ex) {
            \Log::error($ex);
            return redirect($error_url)->withInput()->withErrors(
                ['sso_error' => exmtrans('login.sso_provider_error')]
            );
        }
    }

    /**
     * callback login provider and login exment
     *
     * @param Request $request
     * @param $provider_name
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    // @phpstan-ignore-next-line
    public function callback(Request $request, $provider_name)
    {
        if ($this->guard()->check()) {
            return redirect($this->redirectPath());
        }

        $error_url = admin_url('auth/login');
        try {
            $credentials = [
                'login_type' => LoginType::OAUTH,
                'login_setting' => LoginSetting::getOAuthSetting($provider_name),
                'provider_name' => $provider_name,
                'islogin_from_provider' => true,
            ];

            if ($this->guard()->attempt($credentials)) {
                // a stopped account: the reason under the buttons of the providers
                if (($refused = $this->refuseLogin($request, 'sso_error')) !== null) {
                    return $refused;
                }
                // the provider checked the user: no code asked (as before); the time kept with it
                \Exceedone\Exment\Services\Auth2factor\Auth2factorService::markSession(null, true);

                // set session access key
                LoginService::setToken();

                // @phpstan-ignore-next-line
                return $this->sendLoginResponse($request);
            }

            // If the login attempt was unsuccessful we will increment the number of attempts
            // to login and redirect the user back to the login form. Of course, when this
            // user surpasses their maximum number of attempts they will get locked out.
            $this->incrementLoginAttempts($request);

            return back()->withInput()->withErrors([
                'sso_error' => $this->getFailedLoginMessage(),
            ]);
        }
        // Sso exception
        catch (SsoLoginErrorException $ex) {
            if ($ex->hasAdminError()) {
                \Log::error($ex);
            }

            return redirect($error_url)->withInput()->withErrors(
                ['sso_error' => $ex->getSsoErrorMessage()]
            );
        } catch (\Exception $ex) {
            \Log::error($ex);
            return redirect($error_url)->withInput()->withErrors(
                ['sso_error' => exmtrans('login.sso_provider_error')]
            );
        }
    }
}
