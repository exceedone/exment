<?php

namespace Exceedone\Exment\Middleware;

use Illuminate\Foundation\Application;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as BaseVerifier;

class VerifyCsrfToken extends BaseVerifier
{
    /**
     * Create a new middleware instance.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @param  \Illuminate\Contracts\Encryption\Encrypter  $encrypter
     * @return void
     */
    public function __construct(Application $app, Encrypter $encrypter)
    {
        $this->except = [
            admin_base_path('login_setting/*/testcallback'),
            admin_base_path('saml/login/*/acs'),
            // the single logout of the IdP with the HTTP-POST binding (it has no token of this site)
            admin_base_path('saml/logout'),
            admin_base_path('safety/answer'),
        ];

        parent::__construct($app, $encrypter);
    }
}
