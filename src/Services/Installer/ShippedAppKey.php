<?php

namespace Exceedone\Exment\Services\Installer;

/**
 * The APP_KEY in the .env of the Exment zips published: other sites have the same key, it is not
 * a key of this site. Known by its SHA-256 only (resources/security/shipped_app_key_sha256.txt,
 * the list of 7.3); keys are never written there.
 */
class ShippedAppKey
{
    /** The SHA-256 of the APP_KEY of the zips published, one a line (the package path). */
    public const LIST_FILE = 'resources/security/shipped_app_key_sha256.txt';

    /** @var array<string, true>|null the list, read once (tests may set it) */
    public static $hashes = null;

    /**
     * Whether the key is empty, or the one of a download zip: the site needs a key of its own.
     */
    public static function needsNew(?string $key): bool
    {
        $key = trim(strval($key));
        return $key === '' || static::isShipped($key);
    }

    /**
     * Whether the key (the value after "APP_KEY=") is the one of a download zip.
     */
    public static function isShipped(?string $key): bool
    {
        $key = trim(strval($key));
        if ($key === '') {
            return false;
        }
        return isset(static::hashes()[hash('sha256', $key)]);
    }

    /**
     * @return array<string, true>
     */
    public static function hashes(): array
    {
        if (isset(static::$hashes)) {
            return static::$hashes;
        }
        $hashes = [];
        $file = exment_package_path(static::LIST_FILE);
        $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : false;
        foreach ($lines ?: [] as $line) {
            $line = strtolower(trim($line));
            if (preg_match('/^[0-9a-f]{64}$/', $line)) {
                $hashes[$line] = true;
            }
        }
        return static::$hashes = $hashes;
    }
}
