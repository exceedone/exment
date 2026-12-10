<?php

namespace Exceedone\Exment\Services\Login\Saml;

/**
 * The SAML auth of aacotroneo/laravel-saml2, whose response (assertion consumer service) is
 * accepted once (SamlResponseOnce).
 */
class SamlAuthOnce extends \Aacotroneo\Saml2\Saml2Auth
{
    /** Where the session of the response is kept in the request (see keepSession). */
    public const REQUEST_KEY = 'exment_saml_session';

    /**
     * The session the processed response gave (after acs): what the IdP asks back at the logout.
     *
     * @return array{sessionIndex: string|null, nameId: string|null, nameIdFormat: string|null}
     */
    public function sessionOfResponse(): array
    {
        $text = fn ($value) => is_string($value) && $value !== '' ? $value : null;
        // (aacotroneo/laravel-saml2 documents its auth with the old class name of onelogin)
        /** @var \OneLogin\Saml2\Auth $auth */
        $auth = $this->auth;
        return [
            'sessionIndex' => $text($auth->getSessionIndex()),
            'nameId' => $text($auth->getNameId()),
            'nameIdFormat' => $text($auth->getNameIdFormat()),
        ];
    }

    /**
     * Keep the session of the processed response in the request. The response is processed where
     * the user is looked up (SamlService::loginCallback), by this object; the controller that
     * keeps it for the logout has another one, which has seen no response.
     */
    public function keepSession(\Illuminate\Http\Request $request): void
    {
        $request->attributes->set(static::REQUEST_KEY, $this->sessionOfResponse());
    }

    /**
     * The session kept in the request by keepSession, or null.
     *
     * @return array{sessionIndex: string|null, nameId: string|null, nameIdFormat: string|null}|null
     */
    public static function keptSession(\Illuminate\Http\Request $request): ?array
    {
        $kept = $request->attributes->get(static::REQUEST_KEY);
        return is_array($kept) ? ['sessionIndex' => $kept['sessionIndex'] ?? null, 'nameId' => $kept['nameId'] ?? null, 'nameIdFormat' => $kept['nameIdFormat'] ?? null] : null;
    }

    /**
     * Starts the logout at the IdP for the session kept at the login (redirects, unless $stay):
     * its NameID, in the format the IdP gave it in (or the one of the setting), and its
     * SessionIndex.
     *
     * @param array<string, mixed>|null $session what sessionOfResponse gave at the login
     * @return string|null the URL when $stay
     */
    public function logoutSession(?string $returnTo, ?array $session, ?string $nameIdFormat = null, bool $stay = false)
    {
        $text = fn ($value) => is_string($value) && $value !== '' ? $value : null;
        $nameId = $text($session['nameId'] ?? null);
        return $this->logout($returnTo, $nameId, $text($session['sessionIndex'] ?? null), isset($nameId) ? ($text($session['nameIdFormat'] ?? null) ?? $nameIdFormat) : $nameIdFormat, $stay);
    }

    /**
     * The onelogin object (the single logout reads its settings and its last request).
     */
    public function oneLogin(): \OneLogin\Saml2\Auth
    {
        // (aacotroneo/laravel-saml2 documents its auth with the old class name of onelogin)
        /** @var \OneLogin\Saml2\Auth $auth */
        $auth = $this->auth;
        return $auth;
    }

    /**
     * The response of the IdP. Null when the user is authenticated, or the errors.
     *
     * @return array<string, mixed>|null
     */
    public function acs()
    {
        // a short check of the response before onelogin processes it (SamlResponseCheck)
        $reason = SamlResponseCheck::check($_POST['SAMLResponse'] ?? request()->input('SAMLResponse'));
        if (!is_null($reason)) {
            \Log::warning('SAML: the response was refused before it was processed (' . $reason . ').');
            return ['error' => 'invalid_response', 'last_error_reason' => 'The SAML response was refused before it was processed (' . $reason . ').'];
        }

        $errors = parent::acs();
        if (!empty($errors)) {
            return $errors;
        }
        // a response is accepted once
        // (aacotroneo/laravel-saml2 documents its auth with the old class name of onelogin)
        // @phpstan-ignore argument.type
        if (!SamlResponseOnce::accept($this->auth)) {
            return ['error' => 'Could not authenticate', 'last_error_reason' => 'This SAML response was used already. Sign in again from the start.'];
        }
        return null;
    }
}
