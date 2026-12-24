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
        $env = static::readEnv($envPath ?? base_path('.env'), $envPath === null);

        $lines = [];
        // a fresh configuration is not an old cache
        foreach (static::findings($env, $configValues, $sources, $fresh === null && app()->configurationIsCached()) as $finding) {
            $lines[] = strval(exmtrans('tuning.item.env_names.' . $finding['code'], $finding));
        }
        return $lines;
    }

    /**
     * What is not used, from the values given (no application needed).
     *
     * @param array<string, string> $env the names of .env given and their values
     * @param array<string, mixed> $configValues setting => the value in use
     * @param array<string, string|null> $sources setting => the text of its file in config/ (null: no file)
     * @return array<int, array{code: string, name: string, value: string, now: string, file: string, reads: string, write: string, used: string}>
     */
    public static function findings(array $env, array $configValues, array $sources, bool $configCached): array
    {
        $found = [];
        foreach (static::PAIRS as $key => [$file, $names]) {
            $given = [];
            foreach ($names as $name) {
                $value = trim(strval($env[$name] ?? ''));
                // an empty value is not set (the configuration of 8.0 reads it so)
                if ($value !== '') {
                    $given[$name] = $value;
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
     * The names of PAIRS in .env (the first line of a name counts, as Dotenv reads it), and, when
     * $withEnvironment, in the environment of the process for a name .env does not have.
     *
     * @return array<string, string>
     */
    public static function readEnv(string $path, bool $withEnvironment = false): array
    {
        $wanted = [];
        foreach (static::PAIRS as [, $names]) {
            foreach ($names as $name) {
                $wanted[$name] = true;
            }
        }
        $values = [];
        $lines = is_file($path) ? @file($path, FILE_IGNORE_NEW_LINES) : false;
        foreach (is_array($lines) ? $lines : [] as $line) {
            if (!preg_match('/^\s*(?:export\s+)?([A-Z_]+)\s*=\s*(.*)$/', $line, $m) || !isset($wanted[$m[1]]) || array_key_exists($m[1], $values)) {
                continue;
            }
            $value = trim($m[2]);
            if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/', $value, $q) || preg_match("/^'([^']*)'/", $value, $q)) {
                $value = $q[1];
            } else {
                // an unquoted value ends at a comment
                $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
            }
            $values[$m[1]] = $value;
        }
        if ($withEnvironment) {
            foreach (array_keys($wanted) as $name) {
                if (!array_key_exists($name, $values) && ($value = getenv($name)) !== false) {
                    $values[$name] = $value;
                }
            }
        }
        return $values;
    }

    /**
     * A value as it is told: the name of a store (letters, digits, - _ .), anything else is not shown.
     */
    protected static function shown(string $value): string
    {
        return preg_match('/^[A-Za-z0-9_.\-]{1,40}$/', $value) === 1 ? $value : '(…)';
    }
}
