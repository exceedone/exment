<?php

namespace Exceedone\Exment\Services\SystemRequire\Security;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Services\Encryption\SecretAges;

/**
 * The secrets changed in time (ISS00152, stage 4): APP_KEY and the passwords of the database, the
 * mail and Redis not changed for a year; the API keys of the old kind (kept in the database as
 * they are); the API keys of the users made more than a year ago and still valid. Only the names
 * and the days are shown, never a value. A warning (not a risk of now).
 */
class SecretAgeSecurity extends SecurityBase
{
    protected function key(): string
    {
        return 'secret_age';
    }

    public function checkResult(): string
    {
        return count($this->parts()) > 0 ? SystemRequireResult::WARNING : SystemRequireResult::OK;
    }

    protected function getMessageWarning(): ?string
    {
        return exmtrans('security_check.item.secret_age.warning', ['items' => implode(exmtrans('security_check.item.secret_age.separator'), $this->parts())]);
    }

    public function getFixText(): ?string
    {
        return isset(SecretAges::old()['app_key']) ? 'php artisan exment:app-key rotate' : null;
    }

    /**
     * What should be changed, in words.
     *
     * @return array<int, string>
     */
    protected function parts(): array
    {
        $parts = [];
        foreach (SecretAges::old() as $name => $days) {
            $parts[] = exmtrans('security_check.item.secret_age.old', ['name' => exmtrans('security_check.item.secret_age.names.' . $name), 'days' => $days]);
        }
        $legacy = SecretAges::legacyApiKeys();
        if ($legacy > 0) {
            $parts[] = exmtrans('security_check.item.secret_age.legacy_keys', ['count' => $legacy]);
        }
        $userKeys = SecretAges::oldUserApiKeys();
        if ($userKeys > 0) {
            $parts[] = exmtrans('security_check.item.secret_age.old_user_keys', ['count' => $userKeys, 'days' => SecretAges::DAYS]);
        }
        return array_map('strval', $parts);
    }
}
