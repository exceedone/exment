<?php

namespace Exceedone\Exment\Services\Login\Saml;

/**
 * The versions of the SAML libraries installed (onelogin/php-saml and robrichards/xmlseclibs),
 * for the warning of the login settings and of the dashboard.
 *
 * Old: onelogin/php-saml lower than MIN_VERSION, or robrichards/xmlseclibs lower than
 * XMLSECLIBS_MIN_VERSION. onelogin/php-saml 4.6 uses robrichards/xmlseclibs 4 (onelogin/php-saml 3
 * does not take it).
 *
 * Exment does not stop composer from keeping the old ones (no "conflict" in its composer.json): a
 * site whose composer.json still has aacotroneo/laravel-saml2 or onelogin/php-saml 3 then still
 * gets the new versions of Exment with "composer update". With the old ones the SAML login is
 * stopped (LoginSetting::getSamlAuth): nothing of onelogin/php-saml is called, and the system
 * administrators are told the command that updates them.
 */
class SamlLibrary
{
    public const PACKAGE = 'onelogin/php-saml';

    /** The lowest version of onelogin/php-saml advised. */
    public const MIN_VERSION = '4.6.0';

    public const XMLSECLIBS = 'robrichards/xmlseclibs';

    /** The lowest version of robrichards/xmlseclibs advised. */
    public const XMLSECLIBS_MIN_VERSION = '4.0.2';

    /** The package that Exment used before, which keeps onelogin/php-saml 3. */
    public const LARAVEL_SAML2 = 'aacotroneo/laravel-saml2';

    /**
     * The command the administrators are told to run: it makes composer.json ready (aacotroneo
     * taken out, onelogin/php-saml ^4.6 and robrichards/xmlseclibs ^4.0.2 required) and updates
     * the site. updateCommand() is the same with composer, for a server where it cannot be used.
     */
    public const UPGRADE_COMMAND = 'php artisan exment:upgrade';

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
     * Whether these versions are old: onelogin/php-saml lower than MIN_VERSION, or
     * robrichards/xmlseclibs lower than XMLSECLIBS_MIN_VERSION. A version that is not a number (a
     * branch) or not known is not taken as old; without onelogin/php-saml nothing is old.
     */
    public static function isOutdatedVersions(?string $phpSamlVersion, ?string $xmlseclibsVersion): bool
    {
        if (is_null($phpSamlVersion)) {
            return false;
        }
        $phpSaml = static::number($phpSamlVersion);
        if (!is_null($phpSaml) && version_compare($phpSaml, static::MIN_VERSION, '<')) {
            return true;
        }

        $xmlseclibs = static::number($xmlseclibsVersion);
        return !is_null($xmlseclibs) && version_compare($xmlseclibs, static::XMLSECLIBS_MIN_VERSION, '<');
    }

    /**
     * The composer command to run in the folder of Exment for onelogin/php-saml 4.6. A site that
     * still has aacotroneo/laravel-saml2 (which keeps onelogin/php-saml 3) takes it out first.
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
            'command' => '<code>' . esc_html(static::UPGRADE_COMMAND) . '</code>',
        ]))
            // the same with composer, folded
            . '<details class="exment-saml-library-fallback" style="margin-top:4px;"><summary>' . esc_html(strval(exmtrans('login.message.saml_library_fallback'))) . '</summary>'
            . '<code style="white-space:pre-wrap;word-break:break-all;">' . esc_html(static::updateCommand() . ' && php artisan exment:update --force') . '</code></details>';
    }

    /**
     * The SAML login is stopped (the libraries are old): the exception that the login gives. The
     * user sees a general message; the versions and the command are for the log (the
     * administrators see them on the dashboard and in the login settings).
     */
    public static function stoppedException(): \Exceedone\Exment\Exceptions\SsoLoginErrorException
    {
        return new \Exceedone\Exment\Exceptions\SsoLoginErrorException(
            \Exceedone\Exment\Enums\SsoLoginErrorType::PROVIDER_ERROR,
            strval(exmtrans('login.message.saml_library_stopped')),
            'The SAML login is stopped: onelogin/php-saml ' . (static::installedVersion() ?? '-')
                . ', robrichards/xmlseclibs ' . (static::installedVersion(static::XMLSECLIBS) ?? '-')
                . ' (' . static::MIN_VERSION . ' / ' . static::XMLSECLIBS_MIN_VERSION . ' or later needed). Run: ' . static::UPGRADE_COMMAND . ' (or: ' . static::updateCommand() . ' && php artisan exment:update --force)'
        );
    }

    /**
     * Whether the dashboard tells the system administrators that the SAML login is stopped: the
     * libraries are old and the site has a SAML login setting.
     */
    public static function stoppedForSettings(): bool
    {
        if (!static::isOutdated()) {
            return false;
        }
        try {
            if (!hasTable(\Exceedone\Exment\Enums\SystemTableName::LOGIN_SETTINGS)) {
                return false;
            }
            return \DB::table(\Exceedone\Exment\Enums\SystemTableName::LOGIN_SETTINGS)
                ->where('login_type', \Exceedone\Exment\Enums\LoginType::SAML)
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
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
