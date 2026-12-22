<?php

namespace Exceedone\Exment\Services;

/**
 *
 */
class EnvService
{
    // @phpstan-ignore-next-line
    public static function setEnv($data = [], $matchRemove = false, ?string $path = null)
    {
        if (empty($data)) {
            return false;
        }

        // another .env (the tests of exment:app-key)
        $path = $path ?? path_join(base_path(), '.env');

        // read and written under one lock: two requests writing at once each keep the lines of
        // the other, and neither reads the file while the other has emptied it to write it
        $fp = @fopen($path, 'r+');
        if ($fp === false) {
            throw new \RuntimeException('cannot open the .env file to write it');
        }
        try {
            if (!flock($fp, LOCK_EX)) {
                throw new \RuntimeException('cannot lock the .env file');
            }
            $content = strval(stream_get_contents($fp));
            // the end of the last line kept as the file had it (an empty file: none added)
            $endsWithNewLine = substr($content, -1) === "\n";
            $written = static::writeLines($fp, static::mergeLines($content, (array) $data, (bool) $matchRemove), $endsWithNewLine);
            fflush($fp);
            flock($fp, LOCK_UN);
        } finally {
            fclose($fp);
        }
        if (!$written) {
            throw new \RuntimeException('cannot write the .env file');
        }

        static::forgetCachedConfig();
    }

    /**
     * The lines of .env with the values given set (or removed).
     *
     * @param array<string, mixed> $data
     * @return string[]
     */
    protected static function mergeLines(string $content, array $data, bool $matchRemove): array
    {
        // as file(..., FILE_IGNORE_NEW_LINES): no last empty line for the end of the last one
        $env = $content === '' ? [] : (preg_split('/\r?\n/', $content) ?: []);
        if (!empty($env) && end($env) === '') {
            array_pop($env);
        }

        $newEnvs    = [];
        $writtenKeys = []; // tracks which keys have already been written to output

        foreach ($env as $line) {
            $parts   = explode('=', $line, 2);
            $lineKey = $parts[0];

            if (!array_key_exists($lineKey, $data)) {
                // Key not in our update set — keep as-is.
                $newEnvs[] = $line;
                continue;
            }

            if ($matchRemove || isset($writtenKeys[$lineKey])) {
                // Removing this key, or already wrote it once — drop this line.
                continue;
            }

            // First occurrence: replace with the new value.
            $newEnvs[] = $lineKey . '=' . static::convertEnvValue($data[$lineKey]);
            $writtenKeys[$lineKey] = true;
        }

        // Append keys not found anywhere in the existing .env.
        if (!$matchRemove) {
            foreach ($data as $key => $value) {
                if (!isset($writtenKeys[$key])) {
                    $newEnvs[] = $key . '=' . static::convertEnvValue($value);
                }
            }
        }

        return $newEnvs;
    }

    /**
     * Write the lines over the file (locked by the caller).
     *
     * @param resource $fp
     * @param string[] $lines
     * @param bool $endsWithNewLine the last line ends with a new line, as in the file before
     */
    protected static function writeLines($fp, array $lines, bool $endsWithNewLine = false): bool
    {
        $text = implode("\n", $lines);
        if ($endsWithNewLine && $text !== '') {
            $text .= "\n";
        }
        if (!rewind($fp) || !ftruncate($fp, 0)) {
            return false;
        }
        $length = strlen($text);
        $done = 0;
        while ($done < $length) {
            $n = fwrite($fp, substr($text, $done));
            if ($n === false || $n === 0) {
                return false;
            }
            $done += $n;
        }
        return true;
    }

    /**
     * After .env changes, a config cache (php artisan config:cache) would keep the old values:
     * remove it, so the next request reads .env again (ISS00414).
     *
     * @return void
     */
    public static function forgetCachedConfig()
    {
        try {
            // not configurationIsCached(): it keeps the answer of the start of the request
            $path = app()->getCachedConfigPath();
            if (is_file($path)) {
                @unlink($path);
            }
        } catch (\Throwable $e) {
        }
    }


    /**
     * Convert env value. If scape or #, append "".
     *
     * @param mixed $value
     * @return string
     */
    protected static function convertEnvValue($value)
    {
        if (strpos($value, '#') !== false || strpos($value, ' ') !== false) {
            if (!preg_match('/".+"/', $value)) {
                return '"' . $value . '"';
            }
        }
        return $value;
    }

    // @phpstan-ignore-next-line
    public static function removeEnv($data = [])
    {
        if (empty($data)) {
            return false;
        }

        // Accept a numeric list of key names or an associative array.
        // setEnv() expects an associative array, so normalise here.
        $keys = array_is_list($data) ? array_fill_keys($data, '') : (array) $data;
        static::setEnv($keys, true);
    }

    // @phpstan-ignore-next-line
    public static function getEnv($key, $path = null, $matchPrefix = false)
    {
        if (empty($key)) {
            return null;
        }

        if (is_null($path)) {
            $path = path_join(base_path(), '.env');
        }

        if (!\File::exists($path)) {
            return null;
        }

        // Read .env-file
        $env = file($path, FILE_IGNORE_NEW_LINES);

        if (empty($env)) {
            return null;
        }

        // Loop through .env-data
        $lists = [];
        foreach ($env as $env_value) {

            // Turn the value into an array and stop after the first split
            // So it's not possible to split e.g. the App-Key by accident
            $entry = array_map('trim', explode("=", $env_value, 2));

            // @phpstan-ignore-next-line
            if (count($entry) == 0) {
                continue;
            }

            if ($matchPrefix) {
                if (strpos($entry[0], $key) !== 0) {
                    continue;
                }
            } else {
                if ($key != $entry[0]) {
                    continue;
                }
            }

            $lists[] = $entry;
        }

        return empty($lists) ? null : $lists;
    }
}
