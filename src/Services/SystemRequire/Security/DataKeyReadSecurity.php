<?php

namespace Exceedone\Exment\Services\SystemRequire\Security;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Services\Encryption\DataKeyCheck;

/**
 * The encrypted values can be read with the keys of now (ISS03002): every key id used by a value
 * of an encrypted column or a secret of the settings is among the keys, and a few values of each
 * key are decrypted (DataKeyCheck). A key service not reached is told by DataKeySecurity.
 */
class DataKeyReadSecurity extends SecurityBase
{
    /** @var array{at: string, provider: string, unavailable: bool, keys: array<int, string>, columns: int, values: int, counts: array<string, int>, missing: array<string, int>, failed: array<string, int>, sampled: int}|null */
    protected $result;

    protected function key(): string
    {
        return 'data_key_read';
    }

    /**
     * @return array{at: string, provider: string, unavailable: bool, keys: array<int, string>, columns: int, values: int, counts: array<string, int>, missing: array<string, int>, failed: array<string, int>, sampled: int}
     */
    protected function result(): array
    {
        return $this->result ??= DataKeyCheck::run();
    }

    public function checkResult(): string
    {
        $result = $this->result();
        if ($result['unavailable']) {
            return SystemRequireResult::OK;
        }
        return DataKeyCheck::hasProblem($result) ? SystemRequireResult::NG : SystemRequireResult::OK;
    }

    protected function getMessageNg(): ?string
    {
        $result = $this->result();
        $messages = [];
        if (count($result['missing']) > 0) {
            $messages[] = exmtrans('security_check.item.data_key_read.missing', ['keys' => DataKeyCheck::describe($result['missing'])]);
        }
        if (count($result['failed']) > 0) {
            $messages[] = exmtrans('security_check.item.data_key_read.failed', ['keys' => DataKeyCheck::describe($result['failed'])]);
        }
        return implode(' ', $messages);
    }

    public function getFixText(): ?string
    {
        return 'php artisan exment:data-key check';
    }
}
