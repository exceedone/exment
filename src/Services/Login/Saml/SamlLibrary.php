<?php

namespace Exceedone\Exment\Services\Login\Saml;

/**
 * The versions of the SAML libraries installed (onelogin/php-saml and robrichards/xmlseclibs),
 * for the warning of the login settings.
 *
 * Old: onelogin/php-saml lower than MIN_VERSION, or onelogin/php-saml 3 with robrichards/xmlseclibs
 * lower than XMLSECLIBS_MIN_VERSION (onelogin/php-saml 3 does not take robrichards/xmlseclibs 4:
 * the site has not moved to onelogin/php-saml 4, which 7.4 uses). The SAML login keeps working.
 */
class SamlLibrary
{
    public const PACKAGE = 'onelogin/php-saml';

    /** The lowest version of onelogin/php-saml advised. */
    public const MIN_VERSION = '3.9.0';

    public const XMLSECLIBS = 'robrichards/xmlseclibs';

    /** The lowest version of robrichards/xmlseclibs advised. */
    public const XMLSECLIBS_MIN_VERSION = '4.0.1';

    /** The package of 7.3 and before, which keeps onelogin/php-saml 3. */
    public const LARAVEL_SAML2 = 'aacotroneo/laravel-saml2';

    /** @var array<string, string|null>|null for tests: the installed versions, by package (null: not installed) */
    public static $versionsForTest = null;

    /**
     * The installed version of the package (as composer gives it), or null when it is not
     * installed or not known.
     */
    public static function installedVersion(string $package = self::PACKAGE): ?string
    {
        if (is_array(static::$versionsForTest)) {
            return static::$versionsForTest[$package] ?? null;
        }
        try {
            if (!class_exists(\Composer\InstalledVersions::class) || !\Composer\InstalledVersions::isInstalled($package)) {
                return null;
            }
            return \Composer\InstalledVersions::getPrettyVersion($package);
        } catch (\Throwable $ex) {
            return null;
        }
    }

    /**
     * Whether the installed libraries are old (see the class).
     */
    public static function isOutdated(): bool
    {
        return static::isOutdatedVersions(static::installedVersion(), static::installedVersion(static::XMLSECLIBS));
    }

    /**
     * Whether these versions are old: onelogin/php-saml lower than MIN_VERSION, or onelogin/php-saml
     * 3 with robrichards/xmlseclibs lower than XMLSECLIBS_MIN_VERSION. A version that is not a
     * number (a branch) or not known is not taken as old.
     */
    public static function isOutdatedVersions(?string $phpSamlVersion, ?string $xmlseclibsVersion): bool
    {
        $phpSaml = static::number($phpSamlVersion);
        if (is_null($phpSaml)) {
            return false;
        }
        if (version_compare($phpSaml, static::MIN_VERSION, '<')) {
            return true;
        }

        $xmlseclibs = static::number($xmlseclibsVersion);
        return intval($phpSaml) === 3 && !is_null($xmlseclibs) && version_compare($xmlseclibs, static::XMLSECLIBS_MIN_VERSION, '<');
    }

    /**
     * The composer command to run in the folder of Exment for onelogin/php-saml 4. A site that
     * still has aacotroneo/laravel-saml2 (which keeps onelogin/php-saml 3) takes it out first, as
     * php artisan exment:prepare-74 of 7.3 does.
     *
     * @param bool|null $hasLaravelSaml2 whether aacotroneo/laravel-saml2 is installed (null: as installed)
     */
    public static function updateCommand(?bool $hasLaravelSaml2 = null): string
    {
        $hasLaravelSaml2 = $hasLaravelSaml2 ?? !is_null(static::installedVersion(static::LARAVEL_SAML2));
        $require = 'composer require -W ' . SamlAuth::PACKAGE;
        if ($hasLaravelSaml2) {
            return 'composer remove --no-update ' . static::LARAVEL_SAML2 . ' && ' . $require;
        }
        return $require;
    }

    /**
     * The message of the login settings when the libraries are old (HTML).
     */
    public static function outdatedMessage(): string
    {
        return strval(exmtrans('login.message.saml_library_outdated', [
            'version' => esc_html(static::installedVersion() ?? '-'),
            'xmlseclibs_version' => esc_html(static::installedVersion(static::XMLSECLIBS) ?? '-'),
            'command' => '<code>' . esc_html(static::updateCommand()) . '</code>',
        ]));
    }

    /**
     * The number of a version ("v3.4.1" -> "3.4.1"), or null when it is not one.
     */
    protected static function number(?string $version): ?string
    {
        if (is_null($version) || !preg_match('/^v?(\d+\.\d+(\.\d+)?)/', $version, $match)) {
            return null;
        }
        return $match[1];
    }
}
