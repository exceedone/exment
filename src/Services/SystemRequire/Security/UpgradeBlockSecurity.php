<?php

namespace Exceedone\Exment\Services\SystemRequire\Security;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Services\Login\Saml\SamlLibrary;

/**
 * The composer.json of the site lets `composer update` bring a new version of Exment. When it
 * does not, composer update ends without an error and the site stays on its version: the
 * dashboard tells the system administrators (DashboardController::showAdminNotices), with the
 * causes and the command that fixes them (config exment.upgrade_block_fix_command, by default
 * php artisan exment:update; FALLBACK_COMMAND does the same with composer).
 *
 * Only a cause that stops the update for sure is told on the dashboard (blockingCauses: one
 * version of exceedone/exment fixed). The others are a caution of the security check: laravel/pint
 * and the advisory stop only Composer 2.9 or later (its version cannot be known here), and the old
 * SAML libraries do not stop the update (the notice of the SAML login tells them).
 *
 * The causes known:
 * - the SAML libraries still old (onelogin/php-saml before 4.6 or robrichards/xmlseclibs before
 *   4.0.2 in composer.lock): composer update is not stopped by them, the SAML login is
 *   (SamlLibrary). An item of the security check only: the dashboard tells it in the notice of
 *   the SAML login (DashboardController, SamlLibrary::stoppedForSettings), not twice
 * - exceedone/exment of one exact version ("v7.2.13", as the zips of 7.2 have it)
 * - laravel/pint in require-dev with a PHP before 8.3 (config.platform.php): with Composer 2.9 no
 *   version of it can be installed (the old ones are blocked by an advisory)
 * - the advisory of TCPDF 6 (PKSA-2q83-1815-s24b) not in config.audit.ignore: Composer 2.9 blocks
 *   the update of the packages with an advisory
 *
 * Read from base_path('composer.json') (and composer.lock for the version of TCPDF), once for a
 * request; a file missing or not readable is no problem (nothing is told).
 */
class UpgradeBlockSecurity extends SecurityBase
{
    public const CAUSE_SAML_OLD = 'saml_old';
    public const CAUSE_PINNED = 'pinned';
    public const CAUSE_PINT = 'pint';
    public const CAUSE_AUDIT = 'audit';

    /** The advisory of TCPDF 6 Exment ignores (TCPDF is given no URL). */
    public const TCPDF_ADVISORY = 'PKSA-2q83-1815-s24b';

    /** The same as php artisan exment:update with composer (a server where it cannot be used). */
    public const FALLBACK_COMMAND = \Exceedone\Exment\Services\Update\UpgradeHint::FALLBACK;

    /** The PHP the versions of laravel/pint not blocked need. */
    public const PINT_PHP = '8.3.0';

    /** @var string|null the folder of composer.json (for tests); null: base_path() */
    public static $dir = null;

    /** @var array<string, array<string, string>> the causes, for a composer.json (its path, time and size) */
    protected static $read = [];

    protected function key(): string
    {
        return 'upgrade_block';
    }

    public function checkResult(): string
    {
        return count(static::causes()) > 0 ? SystemRequireResult::WARNING : SystemRequireResult::OK;
    }

    public function getResultText(): ?string
    {
        $causes = static::causes();
        if (count($causes) === 0) {
            return exmtrans('security_check.result_ok');
        }
        return implode(' / ', static::causeTexts($causes));
    }

    protected function getMessageWarning(): ?string
    {
        // a caution only: nothing stops the update for sure
        $causes = static::causes();
        if (count($causes) > 0 && count(static::blockingCauses($causes)) === 0) {
            // only the old SAML libraries: what they stop
            if (array_keys($causes) === [static::CAUSE_SAML_OLD]) {
                return implode(' / ', static::causeTexts($causes));
            }
            return exmtrans('security_check.item.upgrade_block.caution');
        }
        return exmtrans('security_check.item.upgrade_block.warning');
    }

    public function getFixText(): ?string
    {
        if (count(static::causes()) === 0) {
            return null;
        }
        $text = exmtrans('security_check.item.upgrade_block.fix') . "\n" . static::fixCommand();
        if (static::fixCommand() !== static::FALLBACK_COMMAND) {
            $text .= "\n" . exmtrans('security_check.item.upgrade_block.fallback') . ': ' . static::FALLBACK_COMMAND;
        }
        return $text;
    }

    public function getSettingUrl(): ?string
    {
        return \Exment::getManualUrl('security_check');
    }

    /**
     * The command that fixes the causes (one line, run in the folder of the site).
     */
    public static function fixCommand(): string
    {
        return trim(strval(config('exment.upgrade_block_fix_command')));
    }

    /**
     * The causes found, as cause => a detail (the version written, the PHP...).
     *
     * @return array<string, string>
     */
    public static function causes(): array
    {
        return static::causesIn(static::$dir ?? base_path());
    }

    /**
     * The causes found in the composer.json of this folder (php artisan exment:update).
     *
     * @return array<string, string>
     */
    public static function causesIn(string $dir): array
    {
        try {
            $file = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'composer.json';
            if (!is_file($file) || !is_readable($file)) {
                return [];
            }
            $lock = dirname($file) . DIRECTORY_SEPARATOR . 'composer.lock';
            $stamp = $file . '|' . strval(@filemtime($file)) . '|' . strval(@filesize($file))
                . '|' . strval(@filemtime($lock)) . '|' . strval(@filesize($lock));
            if (!isset(static::$read[$stamp])) {
                static::$read[$stamp] = static::read($file);
            }
            return static::$read[$stamp];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * The causes that keep composer update from bringing a new version for sure, with any
     * version of Composer (the notice of the dashboard): one version of exceedone/exment fixed.
     *
     * @param array<string, string> $causes
     * @return array<string, string>
     */
    public static function blockingCauses(array $causes): array
    {
        return array_intersect_key($causes, [static::CAUSE_PINNED => true]);
    }

    /**
     * Whether the dashboard shows the notice of the SAML login stopped (old SAML libraries and a
     * SAML login setting): its command fixes these causes too, the notice of this is not shown
     * then.
     */
    public static function samlNoticeShown(): bool
    {
        if (!SamlLibrary::isOutdated()) {
            return false;
        }
        try {
            return hasTable(\Exceedone\Exment\Enums\SystemTableName::LOGIN_SETTINGS)
                && \DB::table(\Exceedone\Exment\Enums\SystemTableName::LOGIN_SETTINGS)
                    ->where('login_type', \Exceedone\Exment\Enums\LoginType::SAML)
                    ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Read again (tests). */
    public static function clear(): void
    {
        static::$read = [];
    }

    /**
     * @return array<string, string>
     */
    protected static function read(string $file): array
    {
        $json = json_decode(strval(@file_get_contents($file)), true);
        if (!is_array($json)) {
            return [];
        }
        $require = is_array($json['require'] ?? null) ? $json['require'] : [];
        $dev = is_array($json['require-dev'] ?? null) ? $json['require-dev'] : [];
        $config = is_array($json['config'] ?? null) ? $json['config'] : [];
        $causes = [];

        $saml = static::oldSamlLibraries(dirname($file));
        if (!is_null($saml)) {
            $causes[static::CAUSE_SAML_OLD] = $saml;
        }

        $exment = $require['exceedone/exment'] ?? null;
        if (is_string($exment) && preg_match('/^(==?)?\s*v?\d+\.\d+\.\d+(\.\d+)?$/i', trim($exment))) {
            $causes[static::CAUSE_PINNED] = trim($exment);
        }

        if (array_key_exists('laravel/pint', $dev) || array_key_exists('laravel/pint', $require)) {
            $platform = is_array($config['platform'] ?? null) ? ($config['platform']['php'] ?? null) : null;
            $php = is_string($platform) && trim($platform) !== '' ? trim($platform) : PHP_VERSION;
            if (version_compare($php, static::PINT_PHP, '<')) {
                $causes[static::CAUSE_PINT] = $php;
            }
        }

        if (!static::advisoryIgnored($config) && !static::tcpdf7(dirname($file))) {
            $causes[static::CAUSE_AUDIT] = static::TCPDF_ADVISORY;
        }

        return $causes;
    }

    /**
     * Whether the advisory of TCPDF is in config.audit.ignore (a list, or the ids with their
     * reasons), or the advisories do not block (config.audit.block-insecure false).
     *
     * @param array<mixed> $config
     */
    protected static function advisoryIgnored(array $config): bool
    {
        $audit = is_array($config['audit'] ?? null) ? $config['audit'] : [];
        if (array_key_exists('block-insecure', $audit) && $audit['block-insecure'] === false) {
            return true;
        }
        $ignore = $audit['ignore'] ?? [];
        if (is_string($ignore)) {
            $ignore = [$ignore];
        }
        if (!is_array($ignore)) {
            return false;
        }
        return in_array(static::TCPDF_ADVISORY, $ignore, true) || array_key_exists(static::TCPDF_ADVISORY, $ignore);
    }

    /**
     * The SAML libraries when they are old ("onelogin/php-saml 3.11.1, robrichards/xmlseclibs
     * 3.1.5"), else null: the versions of composer.lock, or the ones installed when there is no
     * composer.lock.
     */
    protected static function oldSamlLibraries(string $dir): ?string
    {
        $versions = static::lockedVersions($dir, [SamlLibrary::PACKAGE, SamlLibrary::XMLSECLIBS]);
        if (is_null($versions)) {
            $versions = [
                SamlLibrary::PACKAGE => SamlLibrary::installedVersion(),
                SamlLibrary::XMLSECLIBS => SamlLibrary::installedVersion(SamlLibrary::XMLSECLIBS),
            ];
        }
        if (!SamlLibrary::isOutdatedVersions($versions[SamlLibrary::PACKAGE], $versions[SamlLibrary::XMLSECLIBS])) {
            return null;
        }
        return SamlLibrary::PACKAGE . ' ' . ($versions[SamlLibrary::PACKAGE] ?? '-') . ', ' . SamlLibrary::XMLSECLIBS . ' ' . ($versions[SamlLibrary::XMLSECLIBS] ?? '-');
    }

    /**
     * The versions of these packages in composer.lock (null: not there); null when there is no
     * composer.lock that can be read.
     *
     * @param string[] $packages
     * @return array<string, string|null>|null
     */
    protected static function lockedVersions(string $dir, array $packages): ?array
    {
        $lock = $dir . DIRECTORY_SEPARATOR . 'composer.lock';
        if (!is_file($lock) || !is_readable($lock)) {
            return null;
        }
        $json = json_decode(strval(@file_get_contents($lock)), true);
        if (!is_array($json)) {
            return null;
        }
        $versions = array_fill_keys($packages, null);
        foreach (['packages', 'packages-dev'] as $key) {
            foreach (is_array($json[$key] ?? null) ? $json[$key] : [] as $package) {
                $name = is_array($package) ? ($package['name'] ?? null) : null;
                if (is_string($name) && array_key_exists($name, $versions) && is_scalar($package['version'] ?? null)) {
                    $versions[$name] = strval($package['version']);
                }
            }
        }
        return $versions;
    }

    /**
     * Whether composer.lock has TCPDF 7 (no advisory then).
     */
    protected static function tcpdf7(string $dir): bool
    {
        $lock = $dir . DIRECTORY_SEPARATOR . 'composer.lock';
        if (!is_file($lock) || !is_readable($lock)) {
            return false;
        }
        $text = strval(@file_get_contents($lock));
        if (!preg_match('/"name":\s*"tecnickcom\/tcpdf",\s*"version":\s*"v?(\d+)\./', $text, $match)) {
            return false;
        }
        return intval($match[1]) >= 7;
    }

    /**
     * The causes in words.
     *
     * @param array<string, string> $causes
     * @return array<string>
     */
    public static function causeTexts(array $causes): array
    {
        $texts = [];
        foreach ($causes as $cause => $detail) {
            $texts[] = exmtrans('security_check.item.upgrade_block.cause_' . $cause, ['value' => $detail]);
        }
        return $texts;
    }
}
