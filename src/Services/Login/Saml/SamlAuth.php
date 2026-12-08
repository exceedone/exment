<?php

namespace Exceedone\Exment\Services\Login\Saml;

use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Error;

/**
 * SAML login and logout on onelogin/php-saml (ISS00170), in place of aacotroneo/laravel-saml2
 * (stopped since 2019). Exment used only its wrapper of \OneLogin\Saml2\Auth; this is that wrapper,
 * with the same methods and the same calls to onelogin.
 *
 * A site needs `onelogin/php-saml` (a site that has aacotroneo/laravel-saml2 has it already).
 */
class SamlAuth
{
    public function __construct(protected Auth $auth)
    {
    }

    /**
     * Whether the library is installed.
     */
    public static function available(): bool
    {
        return class_exists(Auth::class);
    }

    /**
     * Whether a valid user was taken from the assertion of this request.
     */
    public function isAuthenticated(): bool
    {
        return $this->auth->isAuthenticated();
    }

    /**
     * The user of the assertion.
     */
    public function getSaml2User(): SamlAuthUser
    {
        return new SamlAuthUser($this->auth);
    }

    /**
     * Starts the login at the IdP (redirects, unless $stay).
     *
     * @param array<string, mixed> $parameters
     * @return string|null the URL when $stay
     */
    public function login(?string $returnTo = null, array $parameters = [], bool $forceAuthn = false, bool $isPassive = false, bool $stay = false, bool $setNameIdPolicy = true)
    {
        return $this->auth->login($returnTo, $parameters, $forceAuthn, $isPassive, $stay, $setNameIdPolicy);
    }

    /**
     * Starts the logout at the IdP (redirects, unless $stay).
     *
     * @return string|null the URL when $stay
     * @throws Error
     */
    public function logout(?string $returnTo = null, ?string $nameId = null, ?string $sessionIndex = null, ?string $nameIdFormat = null, bool $stay = false, ?string $nameIdNameQualifier = null)
    {
        return $this->auth->logout($returnTo, [], $nameId, $sessionIndex, $stay, $nameIdFormat, $nameIdNameQualifier);
    }

    /**
     * The response of the IdP (assertion consumer service). Null when the user is authenticated, or
     * the errors.
     *
     * @return array{error: mixed, last_error_reason: string|null}|null
     */
    public function acs(): ?array
    {
        $this->auth->processResponse();

        $errors = $this->auth->getErrors();
        if (!empty($errors)) {
            return ['error' => $errors, 'last_error_reason' => $this->auth->getLastErrorReason()];
        }
        if (!$this->auth->isAuthenticated()) {
            return ['error' => 'Could not authenticate', 'last_error_reason' => $this->auth->getLastErrorReason()];
        }
        // a response is accepted once
        if (!SamlResponseOnce::accept($this->auth)) {
            return ['error' => 'Could not authenticate', 'last_error_reason' => 'This SAML response was used already. Sign in again from the start.'];
        }
        return null;
    }

    /**
     * The metadata of this SP (to set up the IdP).
     *
     * @throws \InvalidArgumentException when it is not valid
     */
    public function getMetadata(): string
    {
        $settings = $this->auth->getSettings();
        $metadata = $settings->getSPMetadata();
        $errors = $settings->validateMetadata($metadata);
        if (!empty($errors)) {
            throw new \InvalidArgumentException('Invalid SP metadata: ' . implode(', ', $errors), Error::METADATA_SP_INVALID);
        }
        return $metadata;
    }

    public function getLastErrorReason(): ?string
    {
        return $this->auth->getLastErrorReason();
    }
}
