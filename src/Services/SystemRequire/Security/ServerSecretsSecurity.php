<?php

namespace Exceedone\Exment\Services\SystemRequire\Security;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Services\Encryption\ServerSecrets;

/**
 * The service of the secrets of the server is reached (ISS00152, stage 2): with
 * EXMENT_SECRETS_PROVIDER other than env, the secrets can be read now, and at least one of them
 * sets a setting. Not reached, the settings stay as .env says (often empty: the database or the
 * mail cannot be used). The secrets in .env (the default): nothing to check.
 */
class ServerSecretsSecurity extends SecurityBase
{
    protected function key(): string
    {
        return 'server_secrets';
    }

    public function checkResult(): string
    {
        if (ServerSecrets::provider() === ServerSecrets::ENV) {
            return SystemRequireResult::OK;
        }
        ServerSecrets::reset();
        if (ServerSecrets::unavailable() !== null) {
            return SystemRequireResult::NG;
        }
        return count(array_intersect(array_keys(ServerSecrets::values()), array_keys(ServerSecrets::map()))) > 0
            ? SystemRequireResult::OK : SystemRequireResult::WARNING;
    }

    protected function getMessageNg(): ?string
    {
        return exmtrans('security_check.item.server_secrets.ng', ['provider' => ServerSecrets::provider(), 'reason' => strval(ServerSecrets::unavailable())]);
    }
}
