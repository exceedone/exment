<?php

namespace Exceedone\Exment\Services\SystemRequire\Security;

use Exceedone\Exment\Enums\SystemRequireResult;

/**
 * The composer.json of the site lets `composer update` bring a new version of Exment. When it
 * does not, composer update ends without an error and the site stays on its version: the
 * dashboard tells the system administrators (DashboardController::showAdminNotices), with the
 * causes and the command that fixes them (config exment.upgrade_block_fix_command).
 *
 * The causes known:
 * - aacotroneo/laravel-saml2 still required (php-saml 3, Exment needs onelogin/php-saml 4.6)
 * - exceedone/exment of one exact version ("v7.2.13", as the zips of 7.2 have it)
 * - the advisory of TCPDF 6 (PKSA-2q83-1815-s24b) not in config.audit.ignore: Composer 2.9 blocks
 *   the update of the packages with an advisory
 *
 * (laravel/pint in require-dev with a PHP before 8.3 blocks the update of 7.3; Exment 8 needs PHP 8.3,
 * so it is no cause here.)
 *
 * Read from base_path('composer.json') (and composer.lock for the version of TCPDF), once for a
 * request; a file missing or not readable is no problem (nothing is told).
 */
class UpgradeBlockSecurity extends SecurityBase
{
    public const CAUSE_SAML2 = 'saml2';
    public const CAUSE_PINNED = 'pinned';
    public const CAUSE_AUDIT = 'audit';

    /** The advisory of TCPDF 6 Exment ignores (TCPDF is given no URL). */
    public const TCPDF_ADVISORY = 'PKSA-2q83-1815-s24b';

    /** The same as php artisan exment:update with composer (a server where it cannot be used). */
    public const FALLBACK_COMMAND = \Exceedone\Exment\Services\Update\UpgradeHint::FALLBACK;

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
            return exmtrans('security_check.item.upgrade_block.caution');
        }
        return exmtrans('security_check.item.upgrade_block.warning');
    }

    /**
     * The causes that keep composer update from bringing a new version for sure, with any
     * version of Composer (the notice of the dashboard): aacotroneo/laravel-saml2 (the conflict
     * of Exment with the old SAML libraries) and one version of exceedone/exment fixed. The
     * advisory stops only Composer 2.9 or later (its version cannot be known here): a caution of
     * the security check.
     *
     * @param array<string, string> $causes
     * @return array<string, string>
     */
    public static function blockingCauses(array $causes): array
    {
        return array_intersect_key($causes, [static::CAUSE_SAML2 => true, static::CAUSE_PINNED => true]);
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
            $stamp = $file . '|' . strval(@filemtime($file)) . '|' . strval(@filesize($file));
            if (!isset(static::$read[$stamp])) {
                static::$read[$stamp] = static::read($file);
            }
            return static::$read[$stamp];
        } catch (\Throwable $e) {
            return [];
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

        if (array_key_exists('aacotroneo/laravel-saml2', $require) || array_key_exists('aacotroneo/laravel-saml2', $dev)) {
            $causes[static::CAUSE_SAML2] = 'aacotroneo/laravel-saml2';
        }

        $exment = $require['exceedone/exment'] ?? null;
        if (is_string($exment) && preg_match('/^(==?)?\s*v?\d+\.\d+\.\d+(\.\d+)?$/i', trim($exment))) {
            $causes[static::CAUSE_PINNED] = trim($exment);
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
