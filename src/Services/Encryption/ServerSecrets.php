<?php

namespace Exceedone\Exment\Services\Encryption;

use Exceedone\Exment\Services\Encryption\KeyProviders\AwsSecretsClient;
use Exceedone\Exment\Services\Encryption\KeyProviders\KeyProviderException;
use Exceedone\Exment\Services\Encryption\KeyProviders\KeyProviders;

/**
 * The secrets of the server (ISS00152, stage 2) read from a service when Exment starts, instead of
 * .env in plain text: the password of the database, of the mail server, of Redis, the keys of the
 * encrypted columns and of the chain of the logs... The same services as the keys of the
 * encrypted columns (ISS02929), with settings of their own:
 *
 * - EXMENT_SECRETS_PROVIDER=aws_secrets_manager: one secret (EXMENT_SECRETS_ID) whose SecretString is
 *   a JSON object {"DB_PASSWORD": "...", "MAIL_PASSWORD": "..."}; the region EXMENT_SECRETS_AWS_REGION
 *   (or AWS_DEFAULT_REGION); the role of the server (no access key in .env).
 * - EXMENT_SECRETS_PROVIDER=vault: the secret at EXMENT_SECRETS_VAULT_PATH of the KV engine (version
 *   2) EXMENT_SECRETS_VAULT_MOUNT (secret) of EXMENT_SECRETS_VAULT_ADDR, with the token
 *   SECRETS_VAULT_TOKEN (a name a backup does not keep).
 *
 * Each name found sets the settings it is for (map()); a name not found leaves them as .env says.
 * The values are kept in memory only: for the process, and in APCu when it is there
 * (EXMENT_SECRETS_CACHE_SECONDS, encrypted with the APP_KEY of .env, so the shared memory alone does
 * not give them). The service not reached: the settings stay as .env says, and unavailable() tells
 * why (the security check shows it); nothing secret is written in a log.
 */
class ServerSecrets
{
    public const ENV = 'env';
    public const AWS = 'aws_secrets_manager';
    public const VAULT = 'vault';

    public const CACHE_PREFIX = 'exment_server_secrets:';

    /** @var array<string, string>|null name => value, as read (null: not read yet) */
    protected static $values;

    /** @var string|null why the service could not be read (no secret in it) */
    protected static $unavailable;

    /** @var bool not applied in this process: a command that writes or shows the settings runs */
    protected static $suspended = false;

    /** The commands that write the settings to a file or show them: the secrets are not put in. */
    public const SUSPENDING_COMMANDS = ['config:cache', 'optimize', 'config:show'];

    /** The seconds a service not reached is not asked again (each request would wait for it). */
    public const UNREACHED_SECONDS = 60;

    /**
     * Not applied any more in this process (config:cache makes a fresh application in this same
     * process and writes its settings, with var_export, to bootstrap/cache/config.php: the
     * secrets must not be there). With a cache of the settings, each start sets them in memory.
     */
    public static function suspend(): void
    {
        static::$suspended = true;
    }

    /**
     * The command of a command line (php artisan -v --env=x config:show db): the first argument
     * that is not an option (the value of "--env x" skipped).
     *
     * @param array<int, mixed> $argv
     */
    public static function commandOf(array $argv): string
    {
        $args = array_map('strval', array_slice(array_values($argv), 1));
        for ($i = 0; $i < count($args); $i++) {
            $arg = $args[$i];
            if ($arg === '--env') {
                $i++;
                continue;
            }
            if ($arg === '' || $arg[0] === '-') {
                continue;
            }
            return $arg;
        }
        return '';
    }

    /** For the events of the console: a command starting that must not see the secrets. */
    public static function onCommand(?string $command): void
    {
        if (is_string($command) && in_array($command, static::SUSPENDING_COMMANDS, true)) {
            static::suspend();
        }
    }

    public static function provider(): string
    {
        $name = strtolower(trim(strval(config('exment.secrets.provider', static::ENV))));
        return $name === '' ? static::ENV : $name;
    }

    /**
     * The names and the settings they are for. Extended by EXMENT_SECRETS_MAP ("NAME:config.key,...")
     * and config exment.secrets.map.
     *
     * @return array<string, array<int, string>>
     */
    public static function map(): array
    {
        $connection = strval(config('database.default', 'mysql'));
        $map = [
            'DB_PASSWORD' => ['database.connections.' . $connection . '.password'],
            'MAIL_PASSWORD' => ['mail.mailers.smtp.password'],
            'REDIS_PASSWORD' => ['database.redis.default.password', 'database.redis.cache.password'],
            'DATA_ENCRYPTION_KEYS' => ['exment.data_encryption_keys'],
            'EXMENT_LOG_INTEGRITY_KEYS' => ['exment.log_integrity_keys'],
            'AWS_SECRET_ACCESS_KEY' => ['filesystems.disks.s3.secret'],
            // the key of the AI agents (ISS03067)
            'EXMENT_AI_ANTHROPIC_API_KEY' => ['exment.ai_agent.anthropic.api_key'],
            // the token of the site for the AI of exments.com and the secret of its callbacks (ISS03119)
            'EXMENT_AI_SERVICE_KEY' => ['exment.ai_service.key'],
            'EXMENT_AI_SERVICE_CALLBACK_SECRET' => ['exment.ai_service.callback_secret'],
        ];
        $added = [];
        foreach (explode(',', strval(config('exment.secrets.map_env', ''))) as $pair) {
            $parts = explode(':', trim($pair), 2);
            if (count($parts) === 2) {
                $added[trim($parts[0])][] = trim($parts[1]);
            }
        }
        foreach ((array)config('exment.secrets.map', []) as $name => $keys) {
            if (is_string($name)) {
                $added[$name] = array_merge($added[$name] ?? [], (array)$keys);
            }
        }
        foreach ($added as $name => $keys) {
            if (preg_match('/^[A-Z][A-Z0-9_]*$/', strval($name)) !== 1) {
                continue;
            }
            // a setting key (letters, digits, "_", "-", "."); never the settings of the secrets themselves
            $keys = array_values(array_unique(array_filter(array_map('strval', $keys), function ($key) {
                return preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)+$/', $key) === 1 && !str_starts_with($key, 'exment.secrets.');
            })));
            if (count($keys) > 0) {
                $map[strval($name)] = $keys;
            }
        }
        return $map;
    }

    /**
     * Read the secrets and set the settings (when Exment starts).
     *
     * @return array<int, string> the names set
     */
    public static function apply(): array
    {
        if (static::provider() === static::ENV || static::$suspended) {
            return [];
        }
        // the command line of this process (php artisan config:cache: Exment starts before the command)
        if (app()->runningInConsole() && in_array(static::commandOf((array)($_SERVER['argv'] ?? [])), static::SUSPENDING_COMMANDS, true)) {
            static::suspend();
            return [];
        }
        $values = static::values();
        $set = [];
        foreach (static::map() as $name => $keys) {
            // an empty value of the service does not empty what .env says
            if (!array_key_exists($name, $values) || $values[$name] === '') {
                continue;
            }
            foreach ($keys as $key) {
                config([$key => $values[$name]]);
            }
            $set[] = $name;
        }
        return $set;
    }

    /**
     * The secrets of the service (from the memory of the process, else APCu, else the service).
     *
     * @return array<string, string>
     */
    public static function values(): array
    {
        if (isset(static::$values)) {
            return static::$values;
        }
        $cached = static::fromCache();
        if (isset($cached)) {
            return static::$values = $cached;
        }
        // not reached a moment ago: not asked again (each request would wait for it)
        $unreached = static::unreachedRecently();
        if (isset($unreached)) {
            static::$unavailable = $unreached;
            return static::$values = [];
        }
        try {
            $values = static::read();
            static::$unavailable = null;
            static::toCache($values);
            return static::$values = $values;
        } catch (\Throwable $e) {
            // the reason, never a secret: the message of the provider says what is missing or unreached
            static::$unavailable = $e instanceof KeyProviderException ? $e->getMessage() : get_class($e);
            static::rememberUnreached(static::$unavailable);
            \Log::warning('[ServerSecrets] the secrets of the server were not read: ' . static::$unavailable);
            return static::$values = [];
        }
    }

    /** Why the service could not be read (null: read, or not used). */
    public static function unavailable(): ?string
    {
        if (static::provider() === static::ENV) {
            return null;
        }
        static::values();
        return static::$unavailable;
    }

    /**
     * @return array<string, string>
     * @throws KeyProviderException
     */
    protected static function read(): array
    {
        switch (static::provider()) {
            case static::AWS:
                $id = strval(config('exment.secrets.secret_id', ''));
                if ($id === '') {
                    throw new KeyProviderException('Set EXMENT_SECRETS_ID (the secret of the server\'s secrets) first.');
                }
                $region = strval(config('exment.secrets.aws_region', ''));
                $client = KeyProviders::$secrets ?? new AwsSecretsClient($region === '' ? null : $region);
                return static::parse($client->secretString($id));
            case static::VAULT:
                return static::readVault();
        }
        throw new KeyProviderException('Unknown EXMENT_SECRETS_PROVIDER "' . static::provider() . '" (env, aws_secrets_manager or vault).');
    }

    /**
     * @return array<string, string>
     * @throws KeyProviderException
     */
    protected static function readVault(): array
    {
        $addr = rtrim(strval(config('exment.secrets.vault_addr', '')), '/');
        $path = trim(strval(config('exment.secrets.vault_path', '')), '/');
        $token = strval(config('exment.secrets.vault_token', ''));
        if ($addr === '' || $path === '' || $token === '') {
            throw new KeyProviderException('Set EXMENT_SECRETS_VAULT_ADDR, EXMENT_SECRETS_VAULT_PATH and SECRETS_VAULT_TOKEN first.');
        }
        // the token goes only over TLS (http only to this machine)
        $scheme = strtolower(strval(parse_url($addr, PHP_URL_SCHEME)));
        $host = strtolower(trim(strval(parse_url($addr, PHP_URL_HOST)), '[]'));
        if ($scheme !== 'https' && !($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true))) {
            throw new KeyProviderException('EXMENT_SECRETS_VAULT_ADDR must be https (http only for this machine).');
        }
        $mount = trim(strval(config('exment.secrets.vault_mount', 'secret')), '/');
        $headers = ['X-Vault-Token' => $token];
        $namespace = strval(config('exment.secrets.vault_namespace', ''));
        if ($namespace !== '') {
            $headers['X-Vault-Namespace'] = $namespace;
        }
        $http = KeyProviders::$http ?? new \GuzzleHttp\Client();
        try {
            // no redirect: the token would go to another host with it
            $response = $http->request('GET', $addr . '/v1/' . $mount . '/data/' . $path, ['headers' => $headers, 'timeout' => 10, 'connect_timeout' => 5, 'http_errors' => false, 'allow_redirects' => false]);
        } catch (\Throwable $e) {
            throw new KeyProviderException('Vault was not reached (' . get_class($e) . ').');
        }
        if ($response->getStatusCode() !== 200) {
            throw new KeyProviderException('Vault answered ' . $response->getStatusCode() . ' for the secrets of the server.');
        }
        $json = json_decode(strval($response->getBody()), true);
        $data = is_array($json) ? ($json['data']['data'] ?? null) : null;
        if (!is_array($data)) {
            throw new KeyProviderException('The secret of Vault is not a KV (version 2) secret.');
        }
        return static::only($data);
    }

    /**
     * @return array<string, string>
     * @throws KeyProviderException
     */
    protected static function parse(string $text): array
    {
        $json = json_decode(trim($text), true);
        if (!is_array($json)) {
            throw new KeyProviderException('The secret of the server\'s secrets is not a JSON object {"DB_PASSWORD": "..."}.');
        }
        return static::only($json);
    }

    /**
     * The names and the values that are strings.
     *
     * @param array<mixed> $data
     * @return array<string, string>
     */
    protected static function only(array $data): array
    {
        $out = [];
        foreach ($data as $name => $value) {
            if (is_string($name) && preg_match('/^[A-Z][A-Z0-9_]*$/', $name) === 1 && (is_string($value) || is_numeric($value))) {
                $out[$name] = strval($value);
            }
        }
        return $out;
    }

    protected static function cacheSeconds(): int
    {
        return max(0, intval(config('exment.secrets.cache_seconds', 300)));
    }

    /**
     * The entry of APCu: of this site (APP_URL and its folder: the sites of one PHP-FPM, a SaaS,
     * share APCu) and of its settings of the service.
     */
    public static function cacheKey(): string
    {
        return static::CACHE_PREFIX . hash('sha256', implode('|', [
            strval(config('app.url')), base_path(),
            static::provider(), strval(config('exment.secrets.secret_id', '')), strval(config('exment.secrets.aws_region', '')),
            strval(config('exment.secrets.vault_addr', '')), strval(config('exment.secrets.vault_mount', '')),
            strval(config('exment.secrets.vault_namespace', '')), strval(config('exment.secrets.vault_path', '')),
        ]));
    }

    protected static function rememberUnreached(string $reason): void
    {
        if (function_exists('apcu_store')) {
            apcu_store(static::cacheKey() . ':unreached', $reason, static::UNREACHED_SECONDS);
        }
    }

    protected static function unreachedRecently(): ?string
    {
        if (!function_exists('apcu_fetch')) {
            return null;
        }
        $reason = apcu_fetch(static::cacheKey() . ':unreached', $ok);
        return $ok && is_string($reason) ? $reason : null;
    }

    /** @return array<string, string>|null */
    protected static function fromCache(): ?array
    {
        if (!static::cacheSeconds() || !function_exists('apcu_fetch') || strval(config('app.key')) === '') {
            return null;
        }
        $stored = apcu_fetch(static::cacheKey(), $ok);
        if (!$ok || !is_string($stored)) {
            return null;
        }
        try {
            $values = json_decode(strval(decrypt($stored, false)), true);
            return is_array($values) ? static::only($values) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @param array<string, string> $values */
    protected static function toCache(array $values): void
    {
        if (!static::cacheSeconds() || !function_exists('apcu_store') || strval(config('app.key')) === '' || count($values) === 0) {
            return;
        }
        apcu_store(static::cacheKey(), encrypt(json_encode($values), false), static::cacheSeconds());
    }

    /** Read again (the tests; after the secrets were changed in the service). */
    public static function reset(): void
    {
        static::$values = null;
        static::$unavailable = null;
        static::$suspended = false;
        if (function_exists('apcu_delete')) {
            apcu_delete(static::cacheKey());
            apcu_delete(static::cacheKey() . ':unreached');
        }
    }
}
