<?php

namespace Exceedone\Exment\Services\Login\Saml;

/**
 * The SAML auth of aacotroneo/laravel-saml2, whose response (assertion consumer service) is
 * accepted once (SamlResponseOnce).
 */
class SamlAuthOnce extends \Aacotroneo\Saml2\Saml2Auth
{
    /**
     * The response of the IdP. Null when the user is authenticated, or the errors.
     *
     * @return array<string, mixed>|null
     */
    public function acs()
    {
        $errors = parent::acs();
        if (!empty($errors)) {
            return $errors;
        }
        // a response is accepted once
        if (!SamlResponseOnce::accept($this->auth)) {
            return ['error' => 'Could not authenticate', 'last_error_reason' => 'This SAML response was used already. Sign in again from the start.'];
        }
        return null;
    }
}
