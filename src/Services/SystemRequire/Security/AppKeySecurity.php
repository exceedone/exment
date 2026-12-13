<?php

namespace Exceedone\Exment\Services\SystemRequire\Security;

use Exceedone\Exment\Enums\SystemRequireResult;

/**
 * APP_KEY set, not a sample value, and not the one of a download zip. Not fixed from the screen:
 * a new key makes what was encrypted with the old one (passwords of the mail servers, tokens...)
 * unreadable.
 *
 * The zips of Exment ship a .env with an APP_KEY. The web installer and exment:install make a new
 * one before the install (Installer\AppKey); a site set up before that keeps the one of the zip,
 * and the dashboard tells its administrators. Known by its SHA-256 only: the list of the zips published
 * (resources/security/shipped_app_key_sha256.txt), and the line EXMENT_SHIPPED_APP_KEY_SHA256 the
 * zip writes in its .env (config exment.shipped_app_key_sha256).
 *
 * After exment:app-key rotate the key of the zip is among the previous keys (APP_PREVIOUS_KEYS) and
 * still read, until exment:app-key forget-previous: told too (previousShipped), with the steps left.
 */
class AppKeySecurity extends SecurityBase
{
    /** Values of samples and documents, never a real key. */
    public const SAMPLES = ['', 'SomeRandomString', 'base64:', 'changeme'];

    /** The SHA-256 of the APP_KEY of the zips published, one a line (the package path). */
    public const SHIPPED_LIST = 'resources/security/shipped_app_key_sha256.txt';

    /** @var array<string, true>|null the list, read once */
    protected static $shipped = null;

    protected function key(): string
    {
        return 'app_key';
    }

    public function checkResult(): string
    {
        return static::ownKey() && !static::previousShipped() ? SystemRequireResult::OK : SystemRequireResult::NG;
    }

    /**
     * Whether APP_KEY is a key of this site: not a sample, not the one of a zip, and of 32 bytes.
     */
    protected static function ownKey(): bool
    {
        $key = static::currentKey();
        if (in_array($key, static::SAMPLES, true) || static::isShipped($key)) {
            return false;
        }
        // a key of 32 bytes (AES-256): base64 of 32 bytes, or 32 characters
        $raw = strpos($key, 'base64:') === 0 ? base64_decode(substr($key, 7), true) : $key;
        return is_string($raw) && strlen($raw) >= 32;
    }

    /**
     * Whether one of the previous keys (APP_PREVIOUS_KEYS, still read) is the one of a download
     * zip: exment:app-key rotate was run, and migrate / forget-previous are not finished yet.
     */
    public static function previousShipped(): bool
    {
        foreach (static::previousKeys() as $key) {
            if (static::isShipped($key)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The previous keys: config app.previous_keys (set from APP_PREVIOUS_KEYS), else the line of .env.
     *
     * @return array<string>
     */
    protected static function previousKeys(): array
    {
        $keys = config('app.previous_keys');
        if (empty($keys)) {
            $keys = strval(config('exment.app_previous_keys', ''));
        }
        if (is_string($keys)) {
            $keys = explode(',', $keys);
        }
        return array_values(array_filter(array_map(function ($key) {
            return trim(strval($key));
        }, (array) $keys), function ($key) {
            return $key !== '';
        }));
    }

    /**
     * Whether APP_KEY is the one of a download zip: its SHA-256 (of the value as written after
     * "APP_KEY=") is the one the zip wrote in .env, or one of the list.
     */
    public static function isShipped(?string $key = null): bool
    {
        $key = $key ?? static::currentKey();
        if ($key === '') {
            return false;
        }
        $hash = hash('sha256', $key);
        $marked = strtolower(trim(strval(config('exment.shipped_app_key_sha256'))));
        if ($marked !== '' && hash_equals($marked, $hash)) {
            return true;
        }
        return isset(static::shippedHashes()[$hash]);
    }

    /**
     * @return array<string, true>
     */
    protected static function shippedHashes(): array
    {
        if (isset(static::$shipped)) {
            return static::$shipped;
        }
        $hashes = [];
        $file = exment_package_path(static::SHIPPED_LIST);
        $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : false;
        foreach ($lines ?: [] as $line) {
            $line = strtolower(trim($line));
            if (preg_match('/^[0-9a-f]{64}$/', $line)) {
                $hashes[$line] = true;
            }
        }
        return static::$shipped = $hashes;
    }

    protected static function currentKey(): string
    {
        return trim(strval(config('app.key')));
    }

    /** The one of a download zip (now, or still among the previous keys): not a key of this site only. */
    public function isHigh(): bool
    {
        return static::isShipped() || static::onlyPreviousShipped();
    }

    /**
     * APP_KEY is a key of this site, but the one of the zip is still among the previous keys.
     */
    public static function onlyPreviousShipped(): bool
    {
        return static::ownKey() && static::previousShipped();
    }

    protected function getMessageNg(): ?string
    {
        if (static::isShipped()) {
            return exmtrans('security_check.item.app_key.shipped_warning');
        }
        if (static::onlyPreviousShipped()) {
            return exmtrans('security_check.item.app_key.previous_shipped_warning');
        }
        return parent::getMessageNg();
    }

    public function getFixText(): ?string
    {
        if (static::isShipped()) {
            return exmtrans('security_check.item.app_key.shipped_fix');
        }
        if (static::onlyPreviousShipped()) {
            return exmtrans('security_check.item.app_key.previous_shipped_fix');
        }
        return exmtrans('security_check.item.app_key.fix');
    }
}
