<?php

namespace Exceedone\Exment\Services\SystemRequire\Security;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Services\Login\Saml\SamlAuth;

/**
 * A SAML login setting needs the library onelogin/php-saml (only suggested by Exment 8.0): without
 * it, the SAML login cannot work.
 */
class SamlLibrarySecurity extends SecurityBase
{
    protected function key(): string
    {
        return 'saml_library';
    }

    public function checkResult(): string
    {
        return SamlAuth::missingForSettings() ? SystemRequireResult::WARNING : SystemRequireResult::OK;
    }

    public function getFixText(): ?string
    {
        return $this->checkResult() === SystemRequireResult::OK ? null : 'composer require ' . SamlAuth::PACKAGE;
    }
}
