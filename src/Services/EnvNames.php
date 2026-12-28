<?php

namespace Exceedone\Exment\Services;

/**
 * A name of .env that the configuration of the site does not use: Laravel 11 renamed CACHE_DRIVER to
 * CACHE_STORE and BROADCAST_DRIVER to BROADCAST_CONNECTION (the configuration of a site reads one of
 * them, or both), and an old .env may still have QUEUE_DRIVER, FILESYSTEM_DRIVER or MAIL_DRIVER, which
 * the configuration of 7.x and 8.0 no longer reads. Such a line has no effect: the cache becomes "file"
 * without a word. exment:update and the tuning page tell it.
 *
 * Only the names of .env and the names of the stores (redis, file, smtp...) are told, never any other
 * value. .env is read from the file, so a cached configuration (env() gives nothing then) is checked
 * too. A configuration that sets the value itself (no env() of these names) is told as such, not as a
 * fault.
 */
class EnvNames
{
    /** The setting, its file in config/, and the names of .env for it (the newest first). */
    public const PAIRS = [
        'cache.default' => ['cache.php', ['CACHE_STORE', 'CACHE_DRIVER']],
        'broadcasting.default' => ['broadcasting.php', ['BROADCAST_CONNECTION', 'BROADCAST_DRIVER']],
        'queue.default' => ['queue.php', ['QUEUE_CONNECTION', 'QUEUE_DRIVER']],
        'filesystems.default' => ['filesystems.php', ['FILESYSTEM_DISK', 'FILESYSTEM_DRIVER']],
        'mail.default' => ['mail.php', ['MAIL_MAILER', 'MAIL_DRIVER']],
    ];

    /**
     * Settings that Exment itself changes while it runs: the mailer of the mails sent with OAuth
     * (MailOAuth::applyConfig()), the server saved on the screen (Middleware\Initialize), the demo site
     * (DemoMode::applyRuntimeConfig()). The value in use is not the one of .env there, by design: only a name the
     * file does not read (not_read) and a file that sets the value itself (set_by_config) are told.
     */
    public const SET_AT_RUN_TIME = ['mail.default'];

    /** findings(): the name is not read by the file of the configuration (it reads others). */
    public const NOT_READ = 'not_read';
    /** findings(): the file of the configuration reads none of the names: it sets the value itself. */
    public const SET_BY_CONFIG = 'set_by_config';
    /** findings(): both names are given, with different values: the one in use is told. */
    public const BOTH = 'both';
    /** findings(): the configuration is cached with another value: make the cache again. */
    public const CACHED = 'cached';
    /** findings(): the name is read, and the value in use is another one (set by the site at run time). */
    public const DIFFERS = 'differs';

    /** readEnv(): the value comes from .env. */
    public const FROM_ENV = 'env';
    /** readEnv(): the value comes from a variable of the server (Docker and so on), which wins over .env. */
    public const FROM_SERVER = 'server';

    /** A value that is not the name of a store, as it is shown. */
    public const HIDDEN = '(…)';

    /**
     * The lines to tell, in the language of the user.
     *
     * @param array<string, mixed>|null $fresh the configuration just made again (the array of the new config cache):
     *   exment:update makes the cache again after the configuration of the process was read, so the values are
     *   taken from it, not from the process
     * @return array<int, string>
     */
    public static function messages(?string $envPath = null, ?array $fresh = null): array
    {
        $configValues = [];
        $sources = [];
        foreach (static::PAIRS as $key => [$file]) {
            $configValues[$key] = $fresh !== null ? array_get($fresh, $key) : config($key);
            $path = config_path($file);
            $sources[$key] = is_file($path) ? (string) @file_get_contents($path) : null;
        }
        // the file Laravel reads (.env, or the one of APP_ENV such as .env.production)
        $env = static::readEnv($envPath ?? app()->environmentFilePath());
        if ($env === null) {
            // a .env that cannot be read (Dotenv refuses it): nothing is told about its names
            return [];
        }

        $lines = [];
        // a fresh configuration is not an old cache
        $words = function (string $key, array $replace = []): string {
            return strval(exmtrans('tuning.item.env_names.' . $key, $replace));
        };
        foreach (static::findings($env, $configValues, $sources, $fresh === null && app()->configurationIsCached()) as $finding) {
            $lines[] = static::line($finding, $words);
        }
        return $lines;
    }

    /**
     * The line of a finding: where the value is (.env or a variable of the server), and what to set.
     *
     * @param array<string, string> $finding one of findings()
     * @param callable(string, array<string, string>): string $words the words of the language (a key of
     *   tuning.item.env_names and its replacements)
     */
    public static function line(array $finding, callable $words): string
    {
        $finding['where'] = $words('where_' . $finding['from'], []);
        // a value not shown cannot be written as it is: "the same value as now"
        $finding['assign'] = $finding['value'] === static::HIDDEN
            ? $words('same_value', ['name' => $finding['write'], 'from' => $finding['name']])
            : $finding['write'] . '=' . $finding['value'];
        return $words($finding['code'], $finding);
    }

    /**
     * What is not used, from the values given (no application needed).
     *
     * @param array<string, string|array{value: string, from: string}> $env the names given and their values (readEnv();
     *   a text alone is a value of .env)
     * @param array<string, mixed> $configValues setting => the value in use
     * @param array<string, string|null> $sources setting => the text of its file in config/ (null: no file)
     * @return array<int, array{code: string, name: string, value: string, from: string, now: string, file: string, reads: string, write: string, used: string}>
     */
    public static function findings(array $env, array $configValues, array $sources, bool $configCached): array
    {
        $found = [];
        foreach (static::PAIRS as $key => [$file, $names]) {
            $given = [];
            $from = [];
            foreach ($names as $name) {
                $item = $env[$name] ?? null;
                $value = trim(strval(is_array($item) ? $item['value'] : ($item ?? '')));
                // an empty value is not set (the configuration of 8.0 reads it so)
                if ($value !== '') {
                    $given[$name] = $value;
                    $from[$name] = is_array($item) && $item['from'] === static::FROM_SERVER ? static::FROM_SERVER : static::FROM_ENV;
                }
            }
            if (count($given) === 0) {
                continue;
            }
            $now = is_scalar($configValues[$key] ?? null) ? strval($configValues[$key]) : '';
            $source = $sources[$key] ?? null;
            // a site without the file has the configuration of the package: the names of Laravel of now
            $reads = $source === null ? [$names[0]] : array_values(array_filter($names, function ($name) use ($source) {
                return strpos($source, "'" . $name . "'") !== false || strpos($source, '"' . $name . '"') !== false;
            }));
            // a name the configuration reads, whose value is the one in use
            $used = array_values(array_filter(array_keys($given), function ($name) use ($given, $now, $reads) {
                return $given[$name] === $now && in_array($name, $reads, true);
            }));

            foreach ($given as $name => $value) {
                if ($value === $now) {
                    continue;
                }
                // a setting changed by Exment while it runs: its value in use says nothing of a name that is read
                if (in_array($key, static::SET_AT_RUN_TIME, true) && count($reads) > 0 && in_array($name, $reads, true)) {
                    continue;
                }
                if (count($reads) === 0) {
                    $code = static::SET_BY_CONFIG;
                } elseif (!in_array($name, $reads, true)) {
                    $code = static::NOT_READ;
                } elseif (count($used) > 0) {
                    $code = static::BOTH;
                } elseif ($configCached) {
                    $code = static::CACHED;
                } else {
                    $code = static::DIFFERS;
                }
                $found[] = [
                    'code' => $code,
                    'name' => $name,
                    'value' => static::shown($value),
                    'from' => $from[$name],
                    'now' => static::shown($now),
                    'file' => 'config/' . $file,
                    'reads' => implode(', ', $reads),
                    // the name to write instead: the one the configuration reads (the newest of them)
                    'write' => $reads[0] ?? '',
                    'used' => $used[0] ?? '',
                ];
            }
        }
        return $found;
    }

    /**
     * The names of PAIRS as Laravel's env() gives them: a variable of the server ($_SERVER, $_ENV, getenv(), in this
     * order) wins over .env, and .env is read by Dotenv (the last line of a name, ${...}, quotes, comments); null,
     * (null), empty and (empty) are not set. With a cached configuration Laravel does not read .env, but the value
     * the site set there is still the one meant, so .env is read all the same.
     *
     * @param array<string, string>|null $server the variables of the server (null: of this process)
     * @return array<string, array{value: string, from: string}>|null null: .env cannot be read (Dotenv refuses it)
     */
    public static function readEnv(string $path, ?array $server = null): ?array
    {
        $server = $server ?? static::serverVariables();
        $names = [];
        foreach (static::PAIRS as [, $pairNames]) {
            foreach ($pairNames as $name) {
                $names[] = $name;
            }
        }
        // what .env gives with the variables of the server, and what it gives alone (to tell where a value comes from)
        $withServer = static::loadEnvFile($path, $server);
        $alone = static::loadEnvFile($path, array_diff_key($server, array_flip($names)));
        if ($withServer === null || $alone === null) {
            return null;
        }

        $values = [];
        foreach ($names as $name) {
            $value = static::asEnv($withServer[$name] ?? null);
            if ($value === null || $value === '') {
                continue;
            }
            $fromFile = static::asEnv($alone[$name] ?? null);
            $values[$name] = [
                'value' => $value,
                'from' => array_key_exists($name, $server) && $fromFile !== $value ? static::FROM_SERVER : static::FROM_ENV,
            ];
        }
        return $values;
    }

    /**
     * The variables of this process, as Laravel's env() finds them first: $_SERVER, then $_ENV, then getenv().
     *
     * @return array<string, string>
     */
    public static function serverVariables(): array
    {
        $variables = [];
        foreach ([getenv(), $_ENV, $_SERVER] as $source) {
            foreach ($source as $name => $value) {
                if (is_string($name) && is_scalar($value) && !is_bool($value)) {
                    $variables[$name] = strval($value);
                }
            }
        }
        return $variables;
    }

    /**
     * The values of .env loaded by Dotenv over $server (immutable: a variable of the server wins, as for Laravel).
     *
     * @param array<string, string> $server
     * @return array<string, string|null>|null null: Dotenv refuses the file
     */
    protected static function loadEnvFile(string $path, array $server): ?array
    {
        // the variables of the server are written to the adapter itself, not through the repository: so they are
        // defined from outside, and a line of .env does not overwrite them (as the variables of a process for Laravel)
        $adapter = \Dotenv\Repository\Adapter\ArrayAdapter::create()->get();
        foreach ($server as $name => $value) {
            if ($name !== '') {
                $adapter->write($name, $value);
            }
        }
        $repository = \Dotenv\Repository\RepositoryBuilder::createWithNoAdapters()->addAdapter($adapter)->immutable()->make();
        if (is_file($path)) {
            try {
                $content = @file_get_contents($path);
                if (!is_string($content)) {
                    return null;
                }
                $loaded = new \Dotenv\Dotenv(new \Dotenv\Store\StringStore($content), new \Dotenv\Parser\Parser(), new \Dotenv\Loader\Loader(), $repository);
                $loaded->load();
            } catch (\Throwable $e) {
                return null;
            }
        }
        $values = [];
        foreach (static::PAIRS as [, $pairNames]) {
            foreach ($pairNames as $name) {
                $values[$name] = $repository->get($name);
            }
        }
        return $values;
    }

    /**
     * A value as Laravel's env() gives it: true / false, null and empty in words, quotes around it.
     */
    protected static function asEnv(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        switch (strtolower($value)) {
            case 'true':
            case '(true)':
                return '1';
            case 'false':
            case '(false)':
            case 'empty':
            case '(empty)':
                return '';
            case 'null':
            case '(null)':
                return null;
        }
        if (preg_match('/\A([\'"])(.*)\1\z/s', $value, $matches)) {
            return $matches[2];
        }
        return $value;
    }

    /**
     * A value as it is told: the name of a store (letters, digits, - _ .), anything else is not shown.
     */
    protected static function shown(string $value): string
    {
        return preg_match('/^[A-Za-z0-9_.\-]{1,40}$/', $value) === 1 ? $value : static::HIDDEN;
    }
}
