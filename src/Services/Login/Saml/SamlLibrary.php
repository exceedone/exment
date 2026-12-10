<?php

namespace Exceedone\Exment\Services\Login\Saml;

/**
 * The version of onelogin/php-saml installed, for the warning of the login settings.
 */
class SamlLibrary
{
    public const PACKAGE = 'onelogin/php-saml';

    /** The lowest version of onelogin/php-saml advised. */
    public const MIN_VERSION = '3.9.0';

    /**
     * The installed version of onelogin/php-saml (as composer gives it), or null when it is not
     * installed or not known.
     */
    public static function installedVersion(): ?string
    {
        try {
            if (!class_exists(\Composer\InstalledVersions::class) || !\Composer\InstalledVersions::isInstalled(static::PACKAGE)) {
                return null;
            }
            return \Composer\InstalledVersions::getPrettyVersion(static::PACKAGE);
        } catch (\Throwable $ex) {
            return null;
        }
    }

    /**
     * Whether the version is lower than MIN_VERSION. A version that is not a number (a branch)
     * is not taken as old.
     */
    public static function isOutdated(?string $version = null): bool
    {
        $version = $version ?? static::installedVersion();
        if (is_null($version) || !preg_match('/^v?(\d+\.\d+(\.\d+)?)/', $version, $match)) {
            return false;
        }
        return version_compare($match[1], static::MIN_VERSION, '<');
    }
}
