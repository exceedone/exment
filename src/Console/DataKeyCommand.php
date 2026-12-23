<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Encryption\ColumnConverter;
use Exceedone\Exment\Services\Encryption\DataKeyBackup;
use Exceedone\Exment\Services\Encryption\DataKeyCheck;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Services\Encryption\KeyProviders\KeyProviderException;
use Exceedone\Exment\Services\Encryption\KeyProviders\KeyProviders;
use Exceedone\Exment\Services\Storage\ShadowFreeRows;
use Illuminate\Console\Command;

/**
 * The keys of the encrypted columns (ISS00148, DataKeys):
 *
 *   php artisan exment:data-key generate   -- a new key, to put first in DATA_ENCRYPTION_KEYS
 *   php artisan exment:data-key status     -- the keys, and how many values each one keeps
 *   php artisan exment:data-key rotate     -- encrypt again with the current (first) key every
 *                                             value of an older one, after a new key was put first
 *   php artisan exment:data-key check      -- every key used by a value is here, and a few values
 *                                             of each key are read (1 when not; ISS03002)
 *   php artisan exment:data-key export     -- a copy of the keys, locked with a passphrase, to a file
 *   php artisan exment:data-key import     -- read a copy back (prints the setting of .env)
 *
 * The command never writes .env and never prints a key it did not make.
 *
 * With a service of the keys (ISS02929, EXMENT_DATA_KEY_PROVIDER), "generate" makes the key with
 * it: aws_kms asks KMS for a data key and prints only the wrapped one, vault wraps it with
 * Transit, aws_secrets_manager prints the new value of the secret (to put there by its owner).
 */
class DataKeyCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:data-key
                            {action : generate, status, rotate, check, export or import}
                            {--file= : export / import: the file of the copy of the keys}
                            {--passphrase-env= : export / import: the name of an environment variable with the passphrase (else it is asked)}
                            {--check : import: only tell whether the copy has the keys of now}
                            {--samples=5 : check: the values of each key that are decrypted}';

    /**
     * @var string
     */
    protected $description = 'Manage the keys of the encrypted columns (generate, status, rotate, check, export and import a copy).';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        DataKeys::reset();
        switch (strval($this->argument('action'))) {
            case 'generate':
                return $this->generate();
            case 'status':
                return $this->status();
            case 'rotate':
                return $this->rotate();
            case 'check':
                return $this->check();
            case 'export':
                return $this->export();
            case 'import':
                return $this->import();
        }
        $this->error('The action is generate, status, rotate, check, export or import.');
        return 1;
    }

    /**
     * Write a copy of the keys, locked with a passphrase, to a file (ISS03002). Only with the keys
     * in .env: with a service (KMS, Secrets Manager, Vault) the keys are kept by the service.
     */
    protected function export(): int
    {
        if (!KeyProviders::isEnv()) {
            $this->error('The keys are kept by the service (' . KeyProviders::name() . '): keep them with its own copies and its rules, not in a file.');
            return 1;
        }
        $keys = DataKeys::all();
        if (count($keys) === 0) {
            $this->error('No key: DATA_ENCRYPTION_KEYS is empty.');
            return 1;
        }
        $path = strval($this->option('file'));
        if ($path === '') {
            $this->error('Tell the file to write: --file=/a/place/apart/keys.json');
            return 1;
        }
        if (file_exists($path)) {
            $this->error('The file is there already: ' . $path);
            return 1;
        }
        $passphrase = $this->passphrase(true);
        if (is_null($passphrase)) {
            return 1;
        }
        try {
            $copy = DataKeyBackup::lock($keys, $passphrase);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return 1;
        }
        if (!static::writeNew($path, $copy)) {
            $this->error('The file could not be written: ' . $path);
            return 1;
        }
        \Exceedone\Exment\Model\System::data_key_backup_at(date('Y-m-d H:i:s'));
        // the ids only (never a key): to tell a key added after this copy
        \Exceedone\Exment\Model\System::data_key_backup_ids(array_map('strval', array_keys($keys)));
        $this->line('The copy of ' . count($keys) . ' key(s) is written: ' . $path);
        $real = realpath($path);
        if ($real !== false && str_starts_with($real, rtrim(strval(realpath(base_path())), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            $this->warn('The file is in the folder of Exment: move it to a place apart from the server and its backups.');
        } else {
            $this->warn('Move it to a place apart from the server and its backups (offline, such as a USB drive kept in a safe), and keep the passphrase apart from the file.');
        }
        $this->warn('Without the passphrase the copy cannot be read. Exment keeps neither the passphrase nor the copy.');
        return 0;
    }

    /**
     * Write a new file, readable by its owner only from the start (0600, not changed after it was
     * written), and never over a file that is there.
     */
    protected static function writeNew(string $path, string $content): bool
    {
        $umask = umask(0077);
        try {
            $handle = @fopen($path, 'x');
        } finally {
            umask($umask);
        }
        if ($handle === false) {
            return false;
        }
        $written = fwrite($handle, $content);
        fclose($handle);
        @chmod($path, 0600);
        if ($written !== strlen($content)) {
            @unlink($path);
            return false;
        }
        return true;
    }

    /**
     * Every key id used by a value is among the keys of now, and a few values of each key are
     * decrypted (ISS03002). Only ids and numbers are printed and kept.
     */
    protected function check(): int
    {
        $result = DataKeyCheck::run(max(1, intval($this->option('samples'))));
        $this->line('Provider: ' . $result['provider']);
        if ($result['unavailable']) {
            $this->error('The keys cannot be read now: ' . DataKeys::unavailable());
            return 1;
        }
        $this->line('Keys: ' . (count($result['keys']) > 0 ? implode(', ', $result['keys']) : '(none)'));
        $this->line("Encrypted columns: {$result['columns']}, encrypted values: {$result['values']}, decrypted to check: {$result['sampled']}");
        $lines = [];
        foreach ($result['counts'] as $id => $count) {
            $state = isset($result['missing'][$id]) ? 'MISSING' : (isset($result['failed'][$id]) ? 'NOT READ' : 'ok');
            $lines[] = [$id, $state, $count];
        }
        if (count($lines) > 0) {
            $this->table(['key', 'state', 'values'], $lines);
        }
        if (!DataKeyCheck::hasProblem($result)) {
            $this->line('Every encrypted value has its key, and the values tried were read.');
            return 0;
        }
        if (count($result['missing']) > 0) {
            $this->error('Keys used by values are not in the keys of now: ' . DataKeyCheck::describe($result['missing']) . '.');
            $this->warn('Put them back in DATA_ENCRYPTION_KEYS (after the current key) from your copy: php artisan exment:data-key import --file=...');
        }
        if (count($result['failed']) > 0) {
            $this->error('Values could not be decrypted with their key: ' . DataKeyCheck::describe($result['failed']) . '. The key of that id may not be the one that encrypted them.');
        }
        return 1;
    }

    /**
     * Read a copy of the keys and print the setting of .env (nothing is written: the setting is
     * put in .env by a person). With --check, only tell whether the copy has the keys of now.
     */
    protected function import(): int
    {
        $path = strval($this->option('file'));
        if ($path === '' || !is_file($path)) {
            $this->error('Tell the file of the copy: --file=/path/keys.json');
            return 1;
        }
        $passphrase = $this->passphrase(false);
        if (is_null($passphrase)) {
            return 1;
        }
        try {
            $keys = DataKeyBackup::unlock(strval(file_get_contents($path)), $passphrase);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return 1;
        }
        if (boolval($this->option('check'))) {
            $now = DataKeys::all();
            $missing = array_diff(array_keys($now), array_keys($keys));
            $differ = array_filter(array_keys($now), fn ($id) => isset($keys[$id]) && !hash_equals($now[$id], $keys[$id]));
            if (count($missing) === 0 && count($differ) === 0) {
                $this->line('The copy has the keys of now (' . implode(', ', array_keys($now)) . ').');
                return 0;
            }
            $this->error('The copy does not have the keys of now: ' . implode(', ', array_merge($missing, $differ)) . '. Make a new copy (exment:data-key export).');
            return 1;
        }
        $this->line('Put this in .env (the keys of the copy, the current one first):');
        $this->line('');
        $this->line(DataKeyBackup::setting($keys));
        $this->line('');
        $this->warn('Then "php artisan config:cache" if the configuration is cached.');
        return 0;
    }

    /**
     * The passphrase: from the environment variable named by --passphrase-env (for a script), or
     * asked without showing it (twice when a copy is made). Never on the command line.
     */
    protected function passphrase(bool $twice): ?string
    {
        $env = strval($this->option('passphrase-env'));
        if ($env !== '') {
            $value = getenv($env);
            if ($value === false || $value === '') {
                $this->error('The environment variable ' . $env . ' is empty.');
                return null;
            }
            return strval($value);
        }
        $first = strval($this->secret('Passphrase (' . DataKeyBackup::MIN_PASSPHRASE . ' characters or more)'));
        if ($twice && $first !== strval($this->secret('The passphrase again'))) {
            $this->error('The passphrases are not the same.');
            return null;
        }
        return $first;
    }

    protected function generate(): int
    {
        $before = DataKeys::all();
        if (!KeyProviders::isEnv() && DataKeys::unavailable() !== null) {
            $this->error('The keys cannot be read now: ' . DataKeys::unavailable());
            return 1;
        }
        // never the id of a key that stored values use (a lost key too) or that the copy has
        try {
            $used = DataKeyCheck::usedIds();
            $copied = array_map('strval', (array) (\Exceedone\Exment\Model\System::data_key_backup_ids() ?? []));
        } catch (\Throwable $e) {
            // not installed yet (no database): no stored value
            $used = $copied = [];
            $this->warn('The stored values could not be looked at (' . class_basename($e) . '): if values were encrypted before, check that the new id is not one of their keys (exment:data-key check).');
        }
        $id = DataKeys::nextId(array_merge($used, $copied));
        try {
            $key = KeyProviders::make()->generate($id);
        } catch (KeyProviderException $e) {
            $this->error($e->getMessage());
            return 1;
        }
        $skipped = array_values(array_diff(array_unique(array_merge($used, $copied)), array_keys($before)));
        if (count($skipped) > 0) {
            $this->warn('The new key is ' . $id . ': ' . implode(', ', $skipped) . ' are not given again, because stored encrypted values or the copy of the keys use them.');
        }
        $missing = array_values(array_diff($used, array_keys($before)));
        if (count($missing) > 0) {
            $this->warn('Stored values use keys that are not in the keys of now (' . implode(', ', $missing) . '): they cannot be read without them.');
            $this->warn('Put them back from your copy of the keys: php artisan exment:data-key import --file=... (see also exment:data-key check).');
        }
        $this->line(KeyProviders::isEnv()
            ? 'Put this first in DATA_ENCRYPTION_KEYS of .env (the keys there now after it):'
            : 'Set this (provider ' . KeyProviders::name() . '), the new key first:');
        $this->line('');
        $this->line($key['setting']);
        $this->line('');
        if (KeyProviders::isEnv()) {
            $this->warn('Keep a copy of the key in a safe place, apart from the server and its backups:');
            $this->warn('php artisan exment:data-key export --file=/a/place/apart/keys.json (locked with a passphrase).');
            $this->warn('A value whose key is lost cannot be read again. A backup does not keep this key.');
        } else {
            $this->warn('Only a wrapped key or the value of the secret is shown: the key itself stays in the service.');
        }
        if (count($before) > 0) {
            $this->line('Then run "php artisan exment:data-key rotate" to encrypt the values again with it.');
        }
        return 0;
    }

    protected function status(): int
    {
        $keys = DataKeys::all();
        $this->line('Provider: ' . KeyProviders::name());
        if (DataKeys::unavailable() !== null) {
            $this->error('The keys cannot be read now: ' . DataKeys::unavailable());
        } elseif (count($keys) === 0) {
            $this->warn('No key: DATA_ENCRYPTION_KEYS is empty. A column cannot be encrypted.');
        }
        $counts = [];
        foreach (static::encryptedColumns() as [$table, $column]) {
            // a table without the JSON copy of the single-valued columns: the value is in the typed column (ShadowFreeRows)
            $lackCopy = ShadowFreeRows::lackCopy($table);
            $rows = $lackCopy
                ? \DB::table(getDBTableName($table))->get(ShadowFreeRows::valueColumns($table, getDBTableName($table)))
                : \DB::table(getDBTableName($table))->pluck('value');
            foreach ($rows as $json) {
                $value = $lackCopy
                    ? array_get(ShadowFreeRows::storedValue($table, $json) ?? [], $column->column_name)
                    : array_get(json_decode(strval($json), true) ?: [], $column->column_name);
                $id = EncryptedValue::keyId($value);
                if (isset($id)) {
                    $counts[$id] = ($counts[$id] ?? 0) + 1;
                }
            }
        }
        $lines = [];
        foreach ($keys as $id => $raw) {
            $lines[] = [$id, $id === DataKeys::currentId() ? 'current' : 'old', $counts[$id] ?? 0];
        }
        foreach ($counts as $id => $count) {
            if (!isset($keys[$id])) {
                $lines[] = [$id, 'MISSING', $count];
            }
        }
        $this->table(['key', 'state', 'values'], $lines);
        return 0;
    }

    protected function rotate(): int
    {
        if (!DataKeys::hasKey()) {
            $this->error(DataKeys::unavailable() !== null ? 'The keys cannot be read now: ' . DataKeys::unavailable() : 'No key: set DATA_ENCRYPTION_KEYS first.');
            return 1;
        }
        $unreadable = 0;
        foreach (static::encryptedColumns() as [$table, $column]) {
            $result = ColumnConverter::all($table, $column->column_name, true);
            $unreadable += $result['unreadable'];
            $this->line("{$table->table_name}.{$column->column_name}: {$result['converted']}");
            if (count($result['tooLong']) > 0) {
                $this->warn(ColumnConverter::tooLongLine("{$table->table_name}.{$column->column_name}", $result['tooLong']));
            }
        }
        if ($unreadable > 0) {
            $this->warn("{$unreadable} values have a key that is not in DATA_ENCRYPTION_KEYS: left as they are.");
        }
        // the secrets of the settings kept with the keys (mail OAuth, LINE WORKS; ISS02929)
        $secrets = \Exceedone\Exment\Services\Encryption\Secrets::resaveSettings();
        $this->line("settings: {$secrets['saved']}");
        if ($secrets['unreadable'] > 0) {
            $this->warn("{$secrets['unreadable']} secrets of the settings cannot be read: left as they are.");
        }
        return 0;
    }

    /**
     * @return array<int, array{0: CustomTable, 1: CustomColumn}>
     */
    protected static function encryptedColumns(): array
    {
        return DataKeyCheck::columns();
    }
}
