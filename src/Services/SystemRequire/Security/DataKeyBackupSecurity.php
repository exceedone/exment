<?php

namespace Exceedone\Exment\Services\SystemRequire\Security;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Encryption\KeyProviders\KeyProviders;

/**
 * A copy of the keys of the encrypted columns is kept apart (ISS03002). A value whose key is lost
 * cannot be read again, and a backup of Exment does not hold the keys. With the keys in .env and
 * a column encrypted: a warning until a copy was made (php artisan exment:data-key export), or when
 * a key was added after the last copy, and
 * the advice to keep the keys in a key service (AWS KMS, Secrets Manager, Vault). With a key
 * service the copies are the service's: nothing to check here.
 */
class DataKeyBackupSecurity extends SecurityBase
{
    protected function key(): string
    {
        return 'data_key_backup';
    }

    public function checkResult(): string
    {
        if (!KeyProviders::isEnv() || !static::hasEncryptedColumn()) {
            return SystemRequireResult::OK;
        }
        if (is_null(System::data_key_backup_at())) {
            return SystemRequireResult::WARNING;
        }
        return count(static::notInCopy()) > 0 ? SystemRequireResult::WARNING : SystemRequireResult::OK;
    }

    protected function getMessageWarning(): ?string
    {
        $ids = static::notInCopy();
        if (!is_null(System::data_key_backup_at()) && count($ids) > 0) {
            return exmtrans('security_check.item.data_key_backup.warning_new_key', ['keys' => implode(', ', $ids)]);
        }
        return parent::getMessageWarning();
    }

    /**
     * The ids of the keys of now that the last copy does not have (a key added after it). Empty
     * when the copy was made before the ids were kept.
     *
     * @return array<int, string>
     */
    public static function notInCopy(): array
    {
        $copied = System::data_key_backup_ids();
        $copied = is_array($copied) ? array_map('strval', $copied) : [];
        if (count($copied) === 0) {
            return [];
        }
        return array_values(array_diff(array_map('strval', array_keys(DataKeys::all())), $copied));
    }

    public function getFixText(): ?string
    {
        return 'php artisan exment:data-key export --file=/a/place/apart/exment-keys.json';
    }

    protected static function hasEncryptedColumn(): bool
    {
        foreach (CustomColumn::query()->whereIn('column_type', EncryptedColumns::TYPES)->get() as $column) {
            if (EncryptedColumns::isEncrypted($column)) {
                return true;
            }
        }
        return false;
    }
}
