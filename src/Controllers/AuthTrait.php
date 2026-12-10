<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Auth\ThrottlesLogins;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Symfony\Component\HttpFoundation\Response;

/**
 * Auth trait, use from Auth Controller.
 *
 * @method string redirectPath()
 */
trait AuthTrait
{
    use ThrottlesLogins;

    // @phpstan-ignore-next-line
    protected $maxAttempts;
    // @phpstan-ignore-next-line
    protected $decayMinutes;
    // @phpstan-ignore-next-line
    protected $throttle;

    // @phpstan-ignore-next-line
    public function getLoginPageData($array = [])
    {
        $array['site_name'] = System::site_name();
        $array['background_color'] = System::login_background_color();

        $val = System::site_logo();
        /** @phpstan-ignore-next-line */
        if (!boolval(config('exment.disable_login_header_logo', false)) && !is_nullorempty($val)) {
            $array['header_image'] = admin_url('auth/file/header');
        }
        $val = System::login_page_image();
        /** @phpstan-ignore-next-line */
        if (!is_nullorempty($val)) {
            $array['background_image'] = admin_url('auth/file/background');
        }
        $val = System::login_page_image_type();
        /** @phpstan-ignore-next-line */
        if (!is_nullorempty($val)) {
            $array['background_image_type'] = $val;
        }

        // if sso_disabled is true
        /** @phpstan-ignore-next-line */
        if (boolval(config('exment.custom_login_disabled', false))) {
            $array['login_providers'] = [];
            $array['form_providers'] = [];
            $array['show_default_login_provider'] = true;
        } else {
            // get login settings
            $array['login_providers'] = LoginSetting::getSSOSettings()->mapWithKeys(function ($login_setting) {
                return [$login_setting->provider_name => $login_setting->getLoginButton()];
            })->toArray();
            $array['form_providers'] = LoginSetting::getLdapSettings()->mapWithKeys(function ($login_setting) {
                return [$login_setting->provider_name => $login_setting->getLoginButton()];
            })->toArray();

            $array['show_default_login_provider'] = LoginSetting::isUseDefaultLoginForm();
        }

        $array['show_default_form'] = $array['show_default_login_provider'] || count($array['form_providers']) > 0;

        return $array;
    }

    // @phpstan-ignore-next-line
    protected function logoutSso(Request $request, $login_user, $options = [])
    {
        switch ($login_user->login_type) {
            case LoginType::SAML:
                return $this->logoutSaml($request, $login_user->login_provider, $options);
            case LoginType::OAUTH:
                $provider_name = $login_user->login_provider;
                $oauth_setting = LoginSetting::getOAuthSetting($provider_name);

                // Only if oauth provider type is 'other'
                // ( Because no other provider type has 'getLogoutUrl' )
                /** @phpstan-ignore-next-line */
                if ( $oauth_setting->getOption('oauth_provider_type') == 'other' ) {
                    $socialite_provider = LoginSetting::getSocialiteProvider($provider_name);
                    /** @phpstan-ignore-next-line */
                    if ( $oauth_setting->getOption('oauth_option_single_logout') == 1 && method_exists($socialite_provider, 'getLogoutUrl')  ) {
                        /** @phpstan-ignore-next-line */
                        return redirect( $socialite_provider->getLogoutUrl( \URL::route('exment.login') ) );
                    }
                }
                break;
            default:
                break;
        }

        /** @phpstan-ignore-next-line */
        return redirect(\URL::route('exment.login'));
    }

    /**
     * Initiate a logout request across all the SSO infrastructure.
     *
     * @param Request $request
     * @param $provider_name
     * @param $options
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector|void
     * @throws \OneLogin\Saml2\Error
     */
    // @phpstan-ignore-next-line
    protected function logoutSaml(Request $request, $provider_name, $options = [])
    {
        $login_setting = LoginSetting::getSamlSetting($provider_name);

        // if not set ssout_url, return login
        /** @phpstan-ignore-next-line */
        if (!isset($login_setting) || is_nullorempty($login_setting->getOption('saml_idp_ssout_url'))) {
            /** @phpstan-ignore-next-line */
            return redirect(\URL::route('exment.login'));
        }

        $saml2Auth = LoginSetting::getSamlAuth($provider_name);

        $returnTo = route('exment.saml_sls');
        // the NameID and the SessionIndex the IdP gave at the login (AuthSamlController::acs)
        $url = $saml2Auth->logoutSession($returnTo, array_get($options, Define::SYSTEM_KEY_SESSION_SAML_SESSION), $login_setting->name_id_format_string, true); //will actually end up in the sls endpoint
        // the answer of the IdP has to name this request (AuthSamlController::sls)
        \Exceedone\Exment\Services\Login\Saml\SamlLogout::sent($saml2Auth->oneLogin()->getLastRequestID(), $provider_name);

        return redirect()->away(is_string($url) ? $url : \URL::route('exment.login'));
    }

    /**
     * A login that may not come in now (a stopped account, a guest out of its time:
     * Services\AccountGate): signed out at once, and back to the login page with the reason and
     * what was typed. Checked right after the login, so the reason is not lost on the way (the
     * pages would sign the user out too: Middleware\Authenticate). Null when it may come in.
     *
     * @param Request $request
     * @param string $errorKey where the login page shows the reason ("username" under the form, "sso_error" under the buttons of the providers)
     * @param array<string, mixed> $input what to show again in the form
     * @return \Illuminate\Http\RedirectResponse|null
     */
    protected function refuseLogin(Request $request, string $errorKey, array $input = [])
    {
        $guard = \Auth::guard(Define::AUTHENTICATE_KEY_WEB);
        $user = $guard->user();
        $refusal = $user instanceof \Exceedone\Exment\Model\LoginUser ? \Exceedone\Exment\Services\AccountGate::refusal($user) : null;
        if ($refusal === null) {
            return null;
        }
        $guard->logout();
        return redirect(admin_url('auth/login'))->withInput($input)->withErrors([$errorKey => $refusal]);
    }

    /**
     * Send the response after the user was authenticated.
     *
     * @param Request $request
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse|\Illuminate\Http\Response
     */
    protected function sendLoginResponse(Request $request)
    {
        // clear throttle counter on successful login (mirrors parent SendsPasswordResetEmails behaviour)
        if (method_exists($this, 'clearLoginAttempts')) {
            $this->clearLoginAttempts($request);
        }

        /** @phpstan-ignore-next-line */
        admin_toastr(trans('admin.login_successful'));

        $request->session()->regenerate();

        return redirect()->intended($this->redirectPath());
    }

    /**
     * @return string|\Symfony\Component\Translation\TranslatorInterface
     */
    protected function getFailedLoginMessage()
    {
        if (Lang::has('exment::exment.error.login_failed')) {
            /** @phpstan-ignore-next-line */
            return exmtrans('error.login_failed');
        }
        /* TODO:used in a class that does not implement `getFailedLoginMessage` in the parent. */
        /* @phpstan-ignore-next-line */
        return parent::getFailedLoginMessage();
    }
}
