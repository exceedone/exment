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
        // the other. On Windows a lock is mandatory: a reader of a locked .env (Dotenv, which takes
        // no lock) gets nothing, so the lock is taken on a file of its own there (lockFile)
        $fp = @fopen($path, 'r+');
        if ($fp === false) {
            throw new \RuntimeException('cannot open the .env file to write it');
        }
        $lock = static::lockFile($path);
        $locked = $lock ?? $fp;
        $error = null;
        try {
            if (!flock($locked, LOCK_EX)) {
                throw new \RuntimeException('cannot lock the .env file');
            }
            $content = strval(stream_get_contents($fp));
            $error = static::writeLines($fp, static::mergeLines($content, (array) $data, (bool) $matchRemove), $content);
            flock($locked, LOCK_UN);
        } finally {
            fclose($fp);
            if ($lock !== null) {
                fclose($lock);
            }
        }
        if ($error !== null) {
            throw new \RuntimeException($error);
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
     * Write the lines over the file (locked by the caller), so that a reader never sees it empty: Dotenv reads .env
     * without a lock, and a file emptied first (ftruncate to 0, then the writing) gave a request that read it then no
     * APP_KEY and no database (500). The new text is written over the old from the top, in one write (going on when
     * the system writes less); a new text shorter than the old one is first filled with line ends up to the old
     * length (no line of the old text is left behind it, as a second value of a key or a cut line), and only then cut
     * to its length. The file itself is written (no temporary file renamed over it): its owner, its rights and a link
     * to it stay as they are. A write that fails puts the old text back.
     *
     * @param resource $fp
     * @param string[] $lines
     * @param string $old the text of the file before (to put back when the write fails)
     * @return string|null why it was not written (null: written)
     */
    protected static function writeLines($fp, array $lines, string $old = ''): ?string
    {
        $text = implode("\n", $lines);
        $length = strlen($text);
        $oldLength = strlen($old);
        // the old text is longer: line ends after the new text up to its end, then the file is cut to the new text
        $padded = $length < $oldLength ? $text . str_repeat("\n", $oldLength - $length) : $text;
        if (static::writeFromTop($fp, $padded) && fflush($fp) && ($length >= $oldLength || ftruncate($fp, $length))) {
            return null;
        }
        // failed (a full disk): the old text back, as it was
        if (static::writeFromTop($fp, $old) && fflush($fp) && ftruncate($fp, $oldLength)) {
            return 'cannot write the .env file';
        }
        return 'cannot write the .env file, and the old text could not be put back: check .env, or restore it from a backup';
    }

    /** @var bool|null the lock on a file of its own (lockFile): null as the system is (Windows), true / false for the tests */
    public static $lockOnItsOwnFile = null;

    /** The file the lock of .env is taken on (lockFile), for the tests. */
    public static function lockFilePath(string $path): string
    {
        $real = realpath($path);
        return storage_path('framework') . DIRECTORY_SEPARATOR . 'env-' . substr(sha1(strtolower($real === false ? $path : $real)), 0, 16) . '.lock';
    }

    /**
     * The file the lock of .env is taken on, on Windows only: there a lock is mandatory, and a reader of a locked
     * .env (Dotenv takes no lock) gets nothing (a 500). One file for each .env (its name from the path of the .env),
     * under storage/framework, made when it is missing; never the .env itself. Elsewhere, or when it cannot be made:
     * null, the lock is taken on .env itself (as before). Every writer of .env goes through setEnv(), so all of them
     * take the same lock.
     *
     * @return resource|null
     */
    protected static function lockFile(string $path)
    {
        if (!(static::$lockOnItsOwnFile ?? PHP_OS_FAMILY === 'Windows')) {
            return null;
        }
        try {
            $file = static::lockFilePath($path);
            if (!is_dir(dirname($file))) {
                return null;
            }
            $handle = @fopen($file, 'c');
            return $handle === false ? null : $handle;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Write the text over the file from its first byte, in one write (and the rest when the system writes less).
     *
     * @param resource $fp
     */
    protected static function writeFromTop($fp, string $text): bool
    {
        if (!rewind($fp)) {
            return false;
        }
        $length = strlen($text);
        $done = 0;
        while ($done < $length) {
            $n = fwrite($fp, $done === 0 ? $text : substr($text, $done));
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
