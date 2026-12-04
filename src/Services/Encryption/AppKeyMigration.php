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
 * The options of the plugins (EncPassword, and the secrets plugins of others encrypt() themselves)
 * and the archives of the logs (files) are written again with the APP_KEY of now in the form they
 * had (SAME_FORM): a plugin that decrypt()s its options goes on reading them. A secret a plugin
 * keeps in its own way is not known here.
 *
 * The keys APP_KEY had before can be forgotten (exment:app-key forget-previous) only when nothing
 * is left to move (previousKeyNeeded()).
 */
class AppKeyMigration
{
    public const BACKUP_DAYS = 7;

    public const CHUNK = 200;

    public const ITEMS = ['system', 'auth2fa', 'login_settings', 'notify', 'sync', 'share_links', 'failed_mails', 'plugins', 'log_archives'];

    /**
     * The kinds written again with the APP_KEY of now in the form they had (the payload of
     * encrypt() or of encryptString), not the way of now: the options of the plugins (the
     * password fields and the secrets of plugins of others, which may decrypt() them themselves)
     * and the archives of the logs. So the keys APP_KEY had before are not needed for them.
     */
    public const SAME_FORM = ['plugins', 'log_archives'];

    /** The secrets of the login settings (LoginSetting::setBcrypt). */
    public const LOGIN_SETTING_KEYS = ['saml_sp_x509', 'saml_sp_privatekey', 'saml_idp_x509'];

    /** @var int|null the values a run moves at most (the tests) */
    public static $limit;

    /** @var array<string, array{state: string, class: ?string}>|null the plugins (the tests) */
    public static $pluginHooks;

    /**
     * The state of a value kept: "current" (the way of now), "move", "unreadable" (no key reads it),
     * "failed" (read with a key before, but not written again the same: the key before is still
     * needed for it).
     */
    public static function state(string $stored, ?string $item = null): string
    {
        if (in_array($item, static::SAME_FORM, true)) {
            return static::convert($stored)['state'];
        }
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
        // not unserialized: either form is read so (no warning of unserialize for encryptString)
        try {
            $encrypter->decrypt($payload, false);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * What a value is and the value to keep instead, keeping its form: "app:" / the keys of the
     * columns stay read by Secrets::decrypt (written the way of now), the payload of encrypt() /
     * encryptString stays read by decrypt() / decryptString (written again with the APP_KEY of now).
     * Given to the plugins (AppKeyMigratable). A value that is not a secret is "current".
     *
     * @return array{state: string, new: ?string}
     */
    public static function convert(string $stored): array
    {
        if (str_starts_with($stored, Secrets::APP_PREFIX) || EncryptedValue::isEncrypted($stored)) {
            $state = static::state($stored);
            if ($state !== 'move') {
                return ['state' => $state, 'new' => null];
            }
            $plain = strval(Secrets::decrypt($stored));
            $new = Secrets::encrypt($plain);
            return Secrets::decrypt($new) === $plain ? ['state' => 'move', 'new' => $new] : ['state' => 'failed', 'new' => null];
        }
        if (!static::isPayload($stored)) {
            return ['state' => 'current', 'new' => null];
        }
        if (static::readableWithCurrentKey($stored)) {
            return ['state' => 'current', 'new' => null];
        }
        $read = static::plainAndForm($stored);
        if (is_null($read)) {
            return ['state' => 'unreadable', 'new' => null];
        }
        [$plain, $serialized] = $read;
        $new = encrypt($plain, $serialized);
        return static::plainAndForm($new) === $read ? ['state' => 'move', 'new' => $new] : ['state' => 'failed', 'new' => null];
    }

    /**
     * The secret values of a JSON, also inside (path "a.b.c" => value).
     *
     * @param array<mixed> $data
     * @return array<string, string>
     */
    protected static function secretsIn(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? strval($key) : $prefix . '.' . $key;
            if (is_array($value)) {
                $out += static::secretsIn($value, $path);
            } elseif (is_string($value) && (str_starts_with($value, Secrets::APP_PREFIX) || EncryptedValue::isEncrypted($value) || static::isPayload($value))) {
                $out[$path] = $value;
            }
        }
        return $out;
    }

    /** Whether a value is the payload of Laravel's encrypt() / encryptString (base64 of a JSON with iv, value, mac). */
    public static function isPayload(string $value): bool
    {
        if (strlen($value) < 40 || preg_match('/^[A-Za-z0-9+\/=]+$/', $value) !== 1) {
            return false;
        }
        $json = json_decode(strval(base64_decode($value, true)), true);
        return is_array($json) && isset($json['iv'], $json['value'], $json['mac']);
    }

    /**
     * The plain value of a payload and whether it was serialized (encrypt()) or not (encryptString),
     * read with the key of now or one APP_KEY had before; null when no key reads it.
     *
     * @return array{0: string, 1: bool}|null
     */
    public static function plainAndForm(string $payload): ?array
    {
        try {
            $raw = strval(decrypt($payload, false));
        } catch (\Throwable $e) {
            return null;
        }
        // the payload of encrypt(): a serialized string; else of encryptString (no warning asked for)
        if (preg_match('/^s:\d+:".*";$/s', $raw) === 1) {
            $value = @unserialize($raw, ['allowed_classes' => false]);
            if (is_string($value)) {
                return [$value, true];
            }
        }
        return [$raw, false];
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
            case 'plugins':
                yield from static::json((new \Exceedone\Exment\Model\Plugin())->getTable(), 'options', $after, function (array $data) {
                    return static::secretsIn($data);
                });
                return;
            case 'log_archives':
                foreach (array_keys(\Exceedone\Exment\Services\LogManagement\LogArchiver::files()) as $path) {
                    if (strcmp($path, $after) <= 0) {
                        continue;
                    }
                    $raw = \Exceedone\Exment\Services\LogManagement\LogArchiver::raw($path);
                    yield [$path, is_null($raw) || strpos($raw, \Exceedone\Exment\Services\LogManagement\LogArchiver::ENCRYPTED_LINE) === false ? [] : ['file' => $raw]];
                }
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
     * Save the values moved of a row: under a lock of the row, each only when it is still the one
     * read (an edit made meanwhile is not overwritten; the value is moved on a next run).
     *
     * @param array<string, array{old: string, new: string}> $moved path => the value read, the value of now
     * @return int the values saved
     */
    protected static function save(string $item, string $id, array $moved): int
    {
        return intval(DB::transaction(function () use ($item, $id, $moved) {
            $saved = 0;
            if ($item === 'system') {
                $now = System::query()->where('system_name', $id)->lockForUpdate()->value('system_value');
                if (strval($now) === $moved['system_value']['old']) {
                    System::query()->where('system_name', $id)->update(['system_value' => $moved['system_value']['new']]);
                    $saved++;
                }
                return $saved;
            }
            $columns = [
                'auth2fa' => [(new LoginUser())->getTable(), 'auth2fa_key', false],
                'share_links' => [(new FileShareLink())->getTable(), 'token_encrypted', false],
                'failed_mails' => [MailFailedContent::TABLE, 'content', false],
                'login_settings' => [(new LoginSetting())->getTable(), 'options', true],
                'notify' => [(new Notify())->getTable(), 'action_settings', true],
                'sync' => [(new SyncConnection())->getTable(), 'secrets', true],
                'plugins' => [(new \Exceedone\Exment\Model\Plugin())->getTable(), 'options', true],
            ];
            [$table, $column, $json] = $columns[$item];
            $now = DB::table($table)->where('id', intval($id))->lockForUpdate()->value($column);
            if (!$json) {
                $value = $moved[$column] ?? null;
                if (isset($value) && strval($now) === $value['old']) {
                    DB::table($table)->where('id', intval($id))->update([$column => $value['new']]);
                    $saved++;
                }
                return $saved;
            }
            $data = json_decode(strval($now), true);
            if (!is_array($data)) {
                return 0;
            }
            foreach ($moved as $path => $value) {
                if ($item === 'notify') {
                    [$index, $key] = explode('.', $path, 2);
                    $prefix = $key === 'webhook_secret' ? \Exceedone\Exment\Services\Notify\JsonWebhook::SECRET_PREFIX : '';
                    if (($data[$index][$key] ?? null) === $prefix . $value['old']) {
                        $data[$index][$key] = $prefix . $value['new'];
                        $saved++;
                    }
                } elseif ($item === 'plugins') {
                    if (array_get($data, $path) === $value['old']) {
                        array_set($data, $path, $value['new']);
                        $saved++;
                    }
                } elseif (($data[$path] ?? null) === $value['old']) {
                    $data[$path] = $value['new'];
                    $saved++;
                }
            }
            if ($saved > 0) {
                DB::table($table)->where('id', intval($id))->update([$column => json_encode($data)]);
            }
            return $saved;
        }));
    }

    /**
     * The counts of each kind.
     *
     * @return array<string, array<string, int>> kind => current / move / unreadable / failed
     */
    public static function status(): array
    {
        $out = [];
        foreach (static::ITEMS as $item) {
            $counts = ['current' => 0, 'move' => 0, 'unreadable' => 0, 'failed' => 0];
            foreach (static::rows($item, '') as [$id, $values]) {
                foreach ($values as $stored) {
                    if ($item === 'log_archives') {
                        $lines = \Exceedone\Exment\Services\LogManagement\LogArchiver::reencrypt($stored, fn ($p) => static::readableWithCurrentKey($p));
                        $counts['move'] += $lines['old'];
                        $counts['unreadable'] += $lines['unreadable'];
                        $counts['current'] += max(0, substr_count($stored, \Exceedone\Exment\Services\LogManagement\LogArchiver::ENCRYPTED_LINE) - $lines['old'] - $lines['unreadable']);
                        continue;
                    }
                    $counts[static::state($stored, $item)]++;
                }
            }
            $out[$item] = $counts;
        }
        // the plugins' own tables, through their hooks (AppKeyMigratable)
        $out['plugin_tables'] = static::pluginTables(true);
        return $out;
    }

    /**
     * The plugins and what they say of their own secrets: name => "hook" (AppKeyMigratable),
     * "none" (config.json "app_key_secrets": "none"), or "not_checked".
     *
     * @return array<string, array{state: string, class: ?string}>
     */
    public static function pluginHooks(): array
    {
        if (isset(static::$pluginHooks)) {
            return static::$pluginHooks;
        }
        $out = [];
        try {
            $plugins = \Exceedone\Exment\Model\Plugin::query()->get();
        } catch (\Throwable $e) {
            return $out;
        }
        foreach ($plugins as $plugin) {
            $name = strval($plugin->plugin_name);
            $state = 'not_checked';
            $class = null;
            try {
                $dir = $plugin->getLocalFullPath();
                $config = is_file($dir . DIRECTORY_SEPARATOR . 'config.json') ? json_decode(strval(file_get_contents($dir . DIRECTORY_SEPARATOR . 'config.json')), true) : null;
                if (is_array($config) && ($config['app_key_secrets'] ?? null) === 'none') {
                    $state = 'none';
                } else {
                    $plugin->requirePlugin();
                    $candidate = $plugin->getNameSpace('AppKeySecrets');
                    // the interface, or the method alone (a plugin that also runs on an Exment without the interface)
                    if (class_exists($candidate) && (is_subclass_of($candidate, AppKeyMigratable::class) || method_exists($candidate, 'appKeySecrets'))) {
                        $state = 'hook';
                        $class = $candidate;
                    }
                }
            } catch (\Throwable $e) {
                // not read: not checked
            }
            $out[$name] = ['state' => $state, 'class' => $class];
        }
        return $out;
    }

    /**
     * The secrets of the plugins' own tables, through their hooks.
     *
     * A dry run gives the plugins a convert that gives no value to keep (nothing can be written,
     * whatever the plugin does). A plugin that fails (an exception) counts as "failed": the keys
     * before are not forgotten while it does.
     *
     * @return array{current: int, move: int, unreadable: int, failed: int}
     */
    public static function pluginTables(bool $dryRun): array
    {
        $total = ['current' => 0, 'move' => 0, 'unreadable' => 0, 'failed' => 0];
        $convert = $dryRun
            ? function (string $stored): array {
                return ['state' => static::convert($stored)['state'], 'new' => null];
            }
            : fn (string $stored): array => static::convert($stored);
        foreach (static::pluginHooks() as $name => $hook) {
            if ($hook['state'] !== 'hook') {
                continue;
            }
            try {
                $counts = ($hook['class'])::appKeySecrets($convert, $dryRun);
                foreach ($total as $key => $value) {
                    $total[$key] += max(0, intval(is_array($counts) ? ($counts[$key] ?? 0) : 0));
                }
            } catch (\Throwable $e) {
                \Log::warning('[AppKeyMigration] the plugin ' . $name . ': ' . get_class($e));
                $total['failed']++;
            }
        }
        return $total;
    }

    /**
     * The plugins not checked: their own secrets are not known, the keys before cannot be forgotten.
     *
     * @return array<int, string>
     */
    public static function uncheckedPlugins(): array
    {
        return array_keys(array_filter(static::pluginHooks(), fn ($hook) => $hook['state'] === 'not_checked'));
    }

    /**
     * The values that still need a key APP_KEY had before (to move, of every kind): while it is
     * not 0, APP_PREVIOUS_KEYS must be kept (forget-previous refuses).
     *
     * @param array<string, array<string, int>>|null $status
     */
    public static function previousKeyNeeded(?array $status = null): int
    {
        $total = 0;
        foreach ($status ?? static::status() as $counts) {
            // "failed": read with a key before only, so still needing it
            $total += intval($counts['move'] ?? 0) + intval($counts['failed'] ?? 0);
        }
        return $total;
    }

    /**
     * The values that failed (read with a key before, not written again the same; a plugin's hook
     * that threw).
     *
     * @param array<string, array<string, int>>|null $status
     */
    public static function failed(?array $status = null): int
    {
        $total = 0;
        foreach ($status ?? static::status() as $counts) {
            $total += intval($counts['failed'] ?? 0);
        }
        return $total;
    }

    /** The backup that lets migrate go on (for the command): its time and where it is from, or null. */
    public static function recentBackup(): ?string
    {
        $confirmed = trim(strval(config('exment.app_key_external_backup_confirmed_at', '')));
        if ($confirmed !== '' && static::hasRecentBackup()) {
            try {
                $at = Carbon::parse($confirmed);
                if ($at->greaterThanOrEqualTo(Carbon::now()->subDays(static::BACKUP_DAYS))) {
                    return $at->format('Y-m-d H:i') . ' (the server: EXMENT_APPKEY_EXTERNAL_BACKUP_CONFIRMED_AT)';
                }
            } catch (\Throwable $e) {
            }
        }
        try {
            $run = BackupRun::query()->where('kind', BackupRun::KIND_BACKUP)->where('status', BackupRun::STATUS_SUCCEEDED)
                ->where('finished_at', '>=', Carbon::now()->subDays(static::BACKUP_DAYS))->orderByDesc('finished_at')->first();
            return isset($run) ? optional($run->finished_at)->format('Y-m-d H:i') . ' (Exment, ' . strval($run->file_name) . ')' : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Whether a backup was made in the last BACKUP_DAYS days: one of Exment that succeeded, or one
     * the server took itself (a snapshot of the database: a SaaS), which the host tells with
     * EXMENT_APPKEY_EXTERNAL_BACKUP_CONFIRMED_AT (the time it confirmed it; a setting of the server
     * the sites cannot change). No way around it.
     */
    public static function hasRecentBackup(): bool
    {
        $confirmed = trim(strval(config('exment.app_key_external_backup_confirmed_at', '')));
        if ($confirmed !== '') {
            try {
                $at = Carbon::parse($confirmed);
                if ($at->greaterThanOrEqualTo(Carbon::now()->subDays(static::BACKUP_DAYS)) && $at->lessThanOrEqualTo(Carbon::now()->addHour())) {
                    return true;
                }
            } catch (\Throwable $e) {
                // not a time: as not set
            }
        }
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
     * @return array{done: bool, moved: array<string, int>, unreadable: array<string, int>, failed: array<string, int>, stopped: ?string}
     */
    public static function migrate(bool $dryRun = false, int $seconds = 0): array
    {
        $result = ['done' => false, 'moved' => [], 'unreadable' => [], 'failed' => [], 'stopped' => null];
        if (!$dryRun && !static::hasRecentBackup()) {
            $result['stopped'] = 'no_backup';
            return $result;
        }
        $cursor = $dryRun ? [] : static::cursor();
        $written = false;
        $deadline = $seconds > 0 ? microtime(true) + $seconds : null;
        $count = 0;
        foreach (static::ITEMS as $item) {
            $result['moved'][$item] = 0;
            $result['unreadable'][$item] = 0;
            $result['failed'][$item] = 0;
            if (($cursor[$item] ?? null) === true) {
                continue;
            }
            foreach (static::rows($item, strval($cursor[$item] ?? '')) as [$id, $values]) {
                $moved = [];
                foreach ($values as $path => $stored) {
                    if ($item === 'log_archives') {
                        $lines = \Exceedone\Exment\Services\LogManagement\LogArchiver::reencrypt($stored, fn ($p) => static::readableWithCurrentKey($p));
                        $result['unreadable'][$item] += $lines['unreadable'];
                        if ($lines['old'] > 0) {
                            if (!$dryRun) {
                                \Exceedone\Exment\Services\LogManagement\LogArchiver::replace($id, $lines['content']);
                                $written = true;
                            }
                            $result['moved'][$item] += $lines['old'];
                            $count += $lines['old'];
                        }
                        continue;
                    }
                    $state = static::state($stored, $item);
                    if ($state === 'unreadable' || $state === 'failed') {
                        $result[$state][$item]++;
                        continue;
                    }
                    if ($state !== 'move') {
                        continue;
                    }
                    if ($dryRun) {
                        $result['moved'][$item]++;
                        continue;
                    }
                    if (in_array($item, static::SAME_FORM, true)) {
                        // the form it had (a plugin of another decrypt()s it, or reads "app:" with Secrets)
                        $converted = static::convert($stored);
                        if (!isset($converted['new'])) {
                            $result[$converted['state'] === 'unreadable' ? 'unreadable' : 'failed'][$item]++;
                            continue;
                        }
                        $moved[$path] = ['old' => $stored, 'new' => $converted['new']];
                        continue;
                    }
                    $plain = strval(Secrets::decrypt($stored));
                    $new = Secrets::encrypt($plain, $item !== 'system');
                    // read again before it is saved: never a value no key reads
                    if (Secrets::decrypt($new) !== $plain) {
                        $result['failed'][$item]++;
                        continue;
                    }
                    $moved[$path] = ['old' => $stored, 'new' => $new];
                }
                if (count($moved) > 0) {
                    $saved = static::save($item, $id, $moved);
                    $result['moved'][$item] += $saved;
                    $count += $saved;
                    $written = $written || $saved > 0;
                }
                if (!$dryRun) {
                    $cursor[$item] = $id;
                    static::saveCursor($cursor);
                }
                if ((isset(static::$limit) && $count >= static::$limit) || (isset($deadline) && microtime(true) > $deadline)) {
                    $result['stopped'] = 'time';
                    if ($written) {
                        // written without the models: the kept settings read again
                        System::clearCache();
                    }
                    return $result;
                }
            }
            if (!$dryRun) {
                $cursor[$item] = true;
                static::saveCursor($cursor);
            }
        }
        // the plugins' own tables, through their hooks (they keep where they are themselves)
        $tables = static::pluginTables($dryRun);
        $result['moved']['plugin_tables'] = $tables['move'];
        $result['unreadable']['plugin_tables'] = $tables['unreadable'];
        $result['failed']['plugin_tables'] = $tables['failed'];
        if (!$dryRun) {
            static::claimSearchIndex();
        }
        $written = $written || (!$dryRun && $tables['move'] > 0);
        if (!$dryRun) {
            // all through: the next run starts from the first again
            static::saveCursor([]);
        }
        if ($written) {
            // written without the models (no event): the settings, the login settings, the
            // notifications kept (request and cache) are read again
            System::clearCache();
        }
        $result['done'] = true;
        return $result;
    }

    /**
     * The owner mark of the Meilisearch index made with the APP_KEY of now (it was made with the key
     * before: the index would be taken for another installation's once the keys before are
     * forgotten). Only when the index was built here; nothing when Meilisearch is not reached.
     */
    protected static function claimSearchIndex(): void
    {
        try {
            if (!class_exists(\Meilisearch\Client::class) || !\Exceedone\Exment\Services\Meili\ExmentIndexer::indexIsBuilt()) {
                return;
            }
            \Exceedone\Exment\Services\Meili\MeiliIndexOwnership::claim(\Exceedone\Exment\Services\Meili\MeiliClientFactory::make(), strval(config('meilisearch.index')));
        } catch (\Throwable $e) {
            \Log::warning('[AppKeyMigration] the owner of the search index: ' . get_class($e));
        }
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
