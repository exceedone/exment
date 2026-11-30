<?php

namespace Exceedone\Exment\Services\Encryption;

use Carbon\Carbon;
use Exceedone\Exment\Model\BackupRun;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\MailFailedContent;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\SyncConnection;
use Exceedone\Exment\Model\FileShareLink;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;

/**
 * The secrets moved to the way of now (ISS00152, stage 3b: php artisan exment:app-key): the keys of
 * the encrypted columns when the site has them, else the APP_KEY of now. What is moved: the
 * values that were encrypted with APP_KEY directly (stage 3a writes them the way of now, but the
 * ones saved before stay as they were), and after a rotation of APP_KEY (stage 3c) the values of
 * the key before (read through APP_PREVIOUS_KEYS while they move).
 *
 * - status(): for each kind, the values of the way of now, the values to move, the values not read.
 * - migrate(dry run): the values to move counted only.
 * - migrate(): only with a backup made in the last BACKUP_DAYS days (a mistake would leave values
 *   no key reads). One value at a time: read, written the way of now, read again and compared,
 *   then saved. Where it is is kept (System "app_key_migrate"): stopped (the time, an error, the
 *   process killed), it goes on from there. A value not read is left as it is and counted.
 *
 * Not moved: the password fields of the plugins (EncPassword: the plugins of others may decrypt()
 * them themselves, ISS00152 3a), the archives of the logs (files; read with the previous keys).
 */
class AppKeyMigration
{
    public const BACKUP_DAYS = 7;

    public const CHUNK = 200;

    public const ITEMS = ['system', 'auth2fa', 'login_settings', 'notify', 'sync', 'share_links', 'failed_mails'];

    /** The secrets of the login settings (LoginSetting::setBcrypt). */
    public const LOGIN_SETTING_KEYS = ['saml_sp_x509', 'saml_sp_privatekey', 'saml_idp_x509'];

    /** @var int|null the values a run moves at most (the tests) */
    public static $limit;

    /**
     * The state of a value kept: "current" (the way of now), "move", "unreadable".
     */
    public static function state(string $stored): string
    {
        if (is_null(Secrets::decrypt($stored))) {
            return 'unreadable';
        }
        if (Secrets::needsResave($stored) || !static::readableWithCurrentKey($stored)) {
            return 'move';
        }
        return 'current';
    }

    /**
     * Whether a value is read without the keys APP_KEY had before (the keys of the columns rotate
     * on their own: their values are read with them).
     */
    public static function readableWithCurrentKey(string $stored): bool
    {
        if (EncryptedValue::isEncrypted($stored)) {
            return true;
        }
        $payload = str_starts_with($stored, Secrets::APP_PREFIX) ? substr($stored, strlen(Secrets::APP_PREFIX)) : $stored;
        $key = strval(config('app.key'));
        if (str_starts_with($key, 'base64:')) {
            $key = strval(base64_decode(substr($key, 7)));
        }
        try {
            $encrypter = new Encrypter($key, strval(config('app.cipher', 'AES-256-CBC')));
        } catch (\Throwable $e) {
            return false;
        }
        foreach ([true, false] as $unserialize) {
            try {
                $encrypter->decrypt($payload, $unserialize);
                return true;
            } catch (\Throwable $e) {
                // the other form, or another key
            }
        }
        return false;
    }

    /**
     * The values of the kinds, as kept: [id, path => stored]. A path is the place in the row.
     *
     * @return \Generator<int, array{0: string, 1: array<string, string>}>
     */
    protected static function rows(string $item, string $after): \Generator
    {
        switch ($item) {
            case 'system':
                foreach (\Exceedone\Exment\Services\CoreExtensions::systemSettings() as $name => $setting) {
                    if (array_get($setting, 'type') !== 'password' || strcmp($name, $after) <= 0) {
                        continue;
                    }
                    $stored = System::query()->where('system_name', $name)->value('system_value');
                    yield [$name, is_nullorempty($stored) ? [] : ['system_value' => strval($stored)]];
                }
                return;
            case 'auth2fa':
                yield from static::column((new LoginUser())->getTable(), 'auth2fa_key', $after);
                return;
            case 'share_links':
                yield from static::column((new FileShareLink())->getTable(), 'token_encrypted', $after);
                return;
            case 'failed_mails':
                yield from static::column(MailFailedContent::TABLE, 'content', $after);
                return;
            case 'login_settings':
                yield from static::json((new LoginSetting())->getTable(), 'options', $after, function (array $data) {
                    $out = [];
                    foreach (static::LOGIN_SETTING_KEYS as $key) {
                        if (is_string($data[$key] ?? null) && $data[$key] !== '') {
                            $out[$key] = $data[$key];
                        }
                    }
                    return $out;
                });
                return;
            case 'notify':
                yield from static::json((new Notify())->getTable(), 'action_settings', $after, function (array $data) {
                    $out = [];
                    foreach ($data as $index => $setting) {
                        if (!is_array($setting)) {
                            continue;
                        }
                        $secret = $setting['webhook_secret'] ?? null;
                        if (is_string($secret) && str_starts_with($secret, \Exceedone\Exment\Services\Notify\JsonWebhook::SECRET_PREFIX)) {
                            $out[$index . '.webhook_secret'] = substr($secret, strlen(\Exceedone\Exment\Services\Notify\JsonWebhook::SECRET_PREFIX));
                        }
                        $token = $setting['chatwork_api_token'] ?? null;
                        if (is_string($token) && \Exceedone\Exment\Services\Chatwork\Chatwork::isEncryptedToken($token)) {
                            $out[$index . '.chatwork_api_token'] = $token;
                        }
                    }
                    return $out;
                });
                return;
            case 'sync':
                yield from static::json((new SyncConnection())->getTable(), 'secrets', $after, function (array $data) {
                    return array_filter($data, fn ($v) => is_string($v) && $v !== '');
                });
                return;
        }
    }

    /** @return \Generator<int, array{0: string, 1: array<string, string>}> */
    protected static function column(string $table, string $column, string $after): \Generator
    {
        if (!\Schema::hasTable($table) || !\Schema::hasColumn($table, $column)) {
            return;
        }
        $last = intval($after);
        do {
            $rows = DB::table($table)->where('id', '>', $last)->whereNotNull($column)->orderBy('id')->limit(static::CHUNK)->get(['id', $column]);
            foreach ($rows as $row) {
                $last = intval($row->id);
                $stored = strval($row->{$column});
                yield [strval($row->id), $stored === '' ? [] : [$column => $stored]];
            }
        } while ($rows->count() === static::CHUNK);
    }

    /** @return \Generator<int, array{0: string, 1: array<string, string>}> */
    protected static function json(string $table, string $column, string $after, \Closure $values): \Generator
    {
        if (!\Schema::hasTable($table) || !\Schema::hasColumn($table, $column)) {
            return;
        }
        $last = intval($after);
        do {
            $rows = DB::table($table)->where('id', '>', $last)->whereNotNull($column)->orderBy('id')->limit(static::CHUNK)->get(['id', $column]);
            foreach ($rows as $row) {
                $last = intval($row->id);
                $data = json_decode(strval($row->{$column}), true);
                yield [strval($row->id), is_array($data) ? $values($data) : []];
            }
        } while ($rows->count() === static::CHUNK);
    }

    /**
     * Save the values moved of a row.
     *
     * @param array<string, string> $moved path => stored
     */
    protected static function save(string $item, string $id, array $moved): void
    {
        switch ($item) {
            case 'system':
                System::query()->where('system_name', $id)->update(['system_value' => $moved['system_value']]);
                return;
            case 'auth2fa':
            case 'share_links':
            case 'failed_mails':
                $table = $item === 'auth2fa' ? (new LoginUser())->getTable() : ($item === 'share_links' ? (new FileShareLink())->getTable() : MailFailedContent::TABLE);
                DB::table($table)->where('id', intval($id))->update($moved);
                return;
        }
        $table = ['login_settings' => (new LoginSetting())->getTable(), 'notify' => (new Notify())->getTable(), 'sync' => (new SyncConnection())->getTable()][$item];
        $column = ['login_settings' => 'options', 'notify' => 'action_settings', 'sync' => 'secrets'][$item];
        $data = json_decode(strval(DB::table($table)->where('id', intval($id))->value($column)), true);
        if (!is_array($data)) {
            return;
        }
        foreach ($moved as $path => $stored) {
            if ($item === 'notify') {
                [$index, $key] = explode('.', $path, 2);
                $data[$index][$key] = $key === 'webhook_secret' ? \Exceedone\Exment\Services\Notify\JsonWebhook::SECRET_PREFIX . $stored : $stored;
            } else {
                $data[$path] = $stored;
            }
        }
        DB::table($table)->where('id', intval($id))->update([$column => json_encode($data)]);
    }

    /**
     * The counts of each kind.
     *
     * @return array<string, array<string, int>> kind => current / move / unreadable
     */
    public static function status(): array
    {
        $out = [];
        foreach (static::ITEMS as $item) {
            $counts = ['current' => 0, 'move' => 0, 'unreadable' => 0];
            foreach (static::rows($item, '') as [$id, $values]) {
                foreach ($values as $stored) {
                    $counts[static::state($stored)]++;
                }
            }
            $out[$item] = $counts;
        }
        return $out;
    }

    /** Whether a backup was made (and succeeded) in the last BACKUP_DAYS days. */
    public static function hasRecentBackup(): bool
    {
        try {
            return BackupRun::query()->where('kind', BackupRun::KIND_BACKUP)->where('status', BackupRun::STATUS_SUCCEEDED)
                ->where('finished_at', '>=', Carbon::now()->subDays(static::BACKUP_DAYS))->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Move the values (or count them: $dryRun), from where the last run stopped.
     *
     * @return array{done: bool, moved: array<string, int>, unreadable: array<string, int>, stopped: ?string}
     */
    public static function migrate(bool $dryRun = false, int $seconds = 0): array
    {
        $result = ['done' => false, 'moved' => [], 'unreadable' => [], 'stopped' => null];
        if (!$dryRun && !static::hasRecentBackup()) {
            $result['stopped'] = 'no_backup';
            return $result;
        }
        $cursor = $dryRun ? [] : static::cursor();
        $deadline = $seconds > 0 ? microtime(true) + $seconds : null;
        $count = 0;
        foreach (static::ITEMS as $item) {
            $result['moved'][$item] = 0;
            $result['unreadable'][$item] = 0;
            if (($cursor[$item] ?? null) === true) {
                continue;
            }
            foreach (static::rows($item, strval($cursor[$item] ?? '')) as [$id, $values]) {
                $moved = [];
                foreach ($values as $path => $stored) {
                    $state = static::state($stored);
                    if ($state === 'unreadable') {
                        $result['unreadable'][$item]++;
                        continue;
                    }
                    if ($state !== 'move') {
                        continue;
                    }
                    if ($dryRun) {
                        $result['moved'][$item]++;
                        continue;
                    }
                    $plain = strval(Secrets::decrypt($stored));
                    $new = Secrets::encrypt($plain, $item !== 'system');
                    // read again before it is saved: never a value no key reads
                    if (Secrets::decrypt($new) !== $plain) {
                        $result['unreadable'][$item]++;
                        continue;
                    }
                    $moved[$path] = $new;
                }
                if (count($moved) > 0) {
                    static::save($item, $id, $moved);
                    $result['moved'][$item] += count($moved);
                    $count += count($moved);
                }
                if (!$dryRun) {
                    $cursor[$item] = $id;
                    static::saveCursor($cursor);
                }
                if ((isset(static::$limit) && $count >= static::$limit) || (isset($deadline) && microtime(true) > $deadline)) {
                    $result['stopped'] = 'time';
                    return $result;
                }
            }
            if (!$dryRun) {
                $cursor[$item] = true;
                static::saveCursor($cursor);
            }
        }
        if (!$dryRun) {
            // all through: the next run starts from the first again
            static::saveCursor([]);
            System::clearCache();
        }
        $result['done'] = true;
        return $result;
    }

    /** @return array<string, string|bool> */
    protected static function cursor(): array
    {
        $value = System::app_key_migrate();
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        return is_null($value) ? [] : (array)json_decode(strval(json_encode($value)), true);
    }

    /** @param array<string, string|bool> $cursor */
    protected static function saveCursor(array $cursor): void
    {
        System::app_key_migrate($cursor);
    }
}
