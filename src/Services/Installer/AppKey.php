<?php

namespace Exceedone\Exment\Services\Installer;

use Exceedone\Exment\Services\EnvService;
use Exceedone\Exment\Services\SystemRequire\Security\AppKeySecurity;
use Illuminate\Encryption\Encrypter;

/**
 * A site not installed yet whose .env has no APP_KEY (an empty key in the zip): the first
 * request would end with a 500 (MissingAppKeyException, from the cookies) before the
 * install screen. The key is made here, before the cookies, and written to .env.
 *
 * The same when its APP_KEY is the one of a download zip (AppKeySecurity::isShipped): a key
 * others have too is not a key of this site. Nothing is encrypted with it yet before the install.
 */
class AppKey
{
    /** @var \Closure|null fn(array $values): void, writes .env (tests) */
    public static $envWriter;

    /** @var \Closure|null fn(): bool, whether the site is installed (tests) */
    public static $installed;

    /** @var \Closure|null fn(): string, APP_KEY in the .env file (tests) */
    public static $fileKeyReader;

    /**
     * The path of .env when the key made for this request could not be written to it (this
     * request only). The key would be another one on each request: the session and the form
     * token would not last, so the install screens could not go on (EnvNotWritable says so).
     *
     * @var string|null
     */
    public static $notWritten;

    /**
     * Make the key when it is missing (or the one of a download zip) on a site not installed.
     * True when it was made.
     */
    public static function ensure(): bool
    {
        // an installed site without a key is a broken setting: not changed here
        // (a cached config is an installed site; else .env tells, as the Initialize middleware)
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        if (app()->configurationIsCached() || boolval(env('EXMENT_INITIALIZE', false))) {
            return false;
        }
        if (!static::needsNew()) {
            return false;
        }
        // An empty key here is not always an empty key in .env. Without a config cache each
        // request reads .env, and a request may see none of its values: a server with threads
        // (Apache on Windows) shares the environment of the process between requests, and .env
        // may be being written by another request. EXMENT_INITIALIZE is then missing too, so:
        // an installed site (the marker file, or .env read again) is never given a new key,
        // whether its key reads empty or is the one of a download zip.
        if (static::installed()) {
            return false;
        }
        // .env itself has a key of its own: kept (this request did not read it)
        $fileKey = static::fileKey();
        if ($fileKey !== '' && !AppKeySecurity::isShipped($fileKey)) {
            return false;
        }
        static::make();
        return true;
    }

    /**
     * APP_KEY as written in the .env file now ('' when it is not there or cannot be read).
     */
    protected static function fileKey(): string
    {
        if (static::$fileKeyReader) {
            return trim(strval(call_user_func(static::$fileKeyReader)));
        }
        try {
            $lines = EnvService::getEnv('APP_KEY');
        } catch (\Throwable $e) {
            return '';
        }
        return trim(strval($lines[0][1] ?? ''), " \t\"'");
    }

    /**
     * Whether APP_KEY is empty, or the one of a download zip.
     */
    public static function needsNew(): bool
    {
        $key = static::currentKey();
        return $key === '' || AppKeySecurity::isShipped($key);
    }

    /**
     * A new key, written to .env and used by this process too. Only for a site where nothing is
     * encrypted with the key of now (before the install): what was is not read again.
     */
    public static function make(): string
    {
        $key = 'base64:' . base64_encode(Encrypter::generateKey(strval(config('app.cipher', 'AES-256-CBC'))));
        try {
            if (static::$envWriter) {
                call_user_func(static::$envWriter, ['APP_KEY' => $key]);
            } else {
                EnvService::setEnv(['APP_KEY' => $key]);
            }
        } catch (\Throwable $e) {
            // .env cannot be written: the install cannot go on (EnvNotWritable says so instead of the screens)
            $path = path_join(base_path(), '.env');
            static::$notWritten = $path;
            static::logNotWritten($path, $e);
        }
        // this request too; an encrypter made before (with the old key) is made again when asked
        config(['app.key' => $key]);
        app()->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Crypt::clearResolvedInstance('encrypter');
        return $key;
    }

    /**
     * At the level error: the log level of the zip (LOG_LEVEL=error) keeps it. Never an error of its
     * own: storage/logs may not be writable either, and the page that says why must still be shown.
     * The path is here only (the page does not show it).
     */
    protected static function logNotWritten(string $path, \Throwable $e): void
    {
        try {
            \Log::error('Exment install: cannot write APP_KEY to .env (' . $path . '): ' . $e->getMessage());
        } catch (\Throwable $ignored) {
        }
    }

    protected static function currentKey(): string
    {
        return trim(strval(config('app.key')));
    }

    protected static function installed(): bool
    {
        return static::$installed ? boolval(call_user_func(static::$installed)) : InstalledState::isInstalled();
    }
}
