<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Exceptions\SsoLoginErrorException;
use Exceedone\Exment\Services\Login\Saml\SamlLogout;
use Illuminate\Http\Request;

/**
 * For login saml controller
 */
class AuthSamlController extends \ExmentAdminCore\Admin\Controllers\AuthController
{
    use AuthTrait;

    public function __construct()
    {
        $this->maxAttempts = \Exceedone\Exment\Services\Login\LoginThrottle::maxAttempts();
        $this->decayMinutes = \Exceedone\Exment\Services\Login\LoginThrottle::decayMinutes();

        $this->throttle = config("exment.throttle", true);
    }

    /**
     * metadata
     *
     * @param Request $request
     * @param $provider_name
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory|\Illuminate\Http\Response
     * @throws \Exception
     */
    // @phpstan-ignore-next-line
    public function metadata(Request $request, $provider_name)
    {
        $saml2Auth = LoginSetting::getSamlAuth($provider_name);
        if (!isset($saml2Auth)) {
            abort(404);
        }

        $metadata = $saml2Auth->getMetadata();

        return response($metadata, 200, ['Content-Type' => 'text/xml']);
    }

    /**
     * Login page using provider (SSO).
     *
     * @param Request $request
     * @param $provider_name
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector|void
     */
    // @phpstan-ignore-next-line
    public function login(Request $request, $provider_name)
    {
        if ($this->guard()->check()) {
            return redirect($this->redirectPath());
        }
        $error_url = admin_url('auth/login');
        try {
            $saml2Auth = LoginSetting::getSamlAuth($provider_name);
            if (!isset($saml2Auth)) {
                abort(404);
            }

            $saml2Auth->login();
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
     * Process an incoming saml2 assertion request.
     * Fires 'Saml2LoginEvent' event if a valid user is found.
     *
     * @param Request $request
     * @param $provider_name
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    // @phpstan-ignore-next-line
    public function acs(Request $request, $provider_name)
    {
        if ($this->guard()->check()) {
            return redirect($this->redirectPath());
        }

        $error_url = admin_url('auth/login');
        try {
            $credentials = [
                'login_type' => LoginType::SAML,
                'login_setting' => LoginSetting::getSamlSetting($provider_name),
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

                // the NameID and the SessionIndex of the response, for the logout: kept by the
                // object that processed it (SamlService::loginCallback). Another one made here
                // has seen no response, and gives null.
                session([Define::SYSTEM_KEY_SESSION_SAML_SESSION => \Exceedone\Exment\Services\Login\Saml\SamlAuth::keptSession(request())]);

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

    /**
     * Process an incoming saml2 logout request.
     * Fires 'Saml2LogoutEvent' event if its valid.
     * This means the user logged out of the SSO infrastructure, you 'should' log them out locally too.
     *
     * @param Request $request
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function sls(Request $request)
    {
        $this->guard()->logout();
        $request->session()->invalidate();
        // the login page then clears what this browser kept for the user (auth/layout)
        $request->session()->flash('exment_logged_out', true);

        // The IdP comes here with its LogoutResponse (the answer to the logout this site started)
        // or with its LogoutRequest (a logout started at the IdP), with the HTTP-Redirect binding
        // (GET) or the HTTP-POST binding. The session of this site is ended in any case; a message
        // that is not valid is not taken as a finished logout at the IdP.
        $result = SamlLogout::receive($request);

        if (!$result['valid']) {
            \Log::warning('SAML single logout: the ' . ($result['type'] === SamlLogout::TYPE_REQUEST ? 'LogoutRequest' : 'LogoutResponse') . ' of the IdP (' . $request->method() . ') was not accepted. ' . $result['reason']);

            return redirect(\URL::route('exment.login'))->withErrors(
                ['sso_error' => exmtrans('login.saml_logout_not_confirmed')]
            );
        }

        // a logout started at the IdP: the LogoutResponse of this site goes back to it
        if (isset($result['redirect'])) {
            return redirect()->away($result['redirect']);
        }

        return redirect(\URL::route('exment.login')); //may be set a configurable default
    }
}
