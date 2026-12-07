<?php

namespace Exceedone\Exment\Services\Login\Saml;

use OneLogin\Saml2\Auth;

/**
 * The user of the SAML assertion of this request (in place of Saml2User of aacotroneo/laravel-saml2,
 * the same methods).
 */
class SamlAuthUser
{
    public function __construct(protected Auth $auth)
    {
    }

    /**
     * The NameID of the assertion.
     */
    public function getUserId(): ?string
    {
        return $this->auth->getNameId();
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function getAttributes(): array
    {
        return $this->auth->getAttributes();
    }

    public function getSessionIndex(): ?string
    {
        return $this->auth->getSessionIndex();
    }

    public function getNameId(): ?string
    {
        return $this->auth->getNameId();
    }
}
