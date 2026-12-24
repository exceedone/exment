<?php

namespace Exceedone\Exment\Services;

/**
 * The changes of the root composer.json for Exment 8.0 (Laravel 13, PHP 8.3; first called 7.4), for
 * "php artisan exment:prepare-74": a site of 7.3 has the packages of Laravel 12 fixed in its
 * composer.json (laravel/framework ^12.0, laravel/passport ^12.4...), so "composer update" alone
 * cannot reach 8.0. The versions are the ones of exment-boilerplate for 8.0.
 */
class Prepare74
{
    /** the PHP that Exment 8.0 needs */
    public const PHP_MIN = '8.3.0';

    /**
     * The database that Exment 8.0 needs (its Define::DATABASE_VERSION "min"): 8.0 stops on an
     * older one, so the site is checked here before composer.json is changed.
     *
     * @var array<string, string>
     */
    public const DATABASE_MIN = [
        'mysql' => '8.0',
        'mariadb' => '10.11',
        'sqlsrv' => '13.0',
    ];

    /**
     * The "config.platform.php" set when the composer.json has an older one: the zip of exment.net
     * has "8.2.0" there, and composer then takes the PHP as 8.2 and stops on the packages of 8.0.
     */
    public const PLATFORM_PHP = '8.3.0';

    /**
     * The advisory of tecnickcom/tcpdf < 7 (SSRF when TCPDF loads a remote resource): Composer 2.9
     * or later does not install tcpdf 6.x with it, and elibyy/tcpdf-laravel (also ^13.0) needs
     * tcpdf 6, so "composer update -W" stops. Exment gives TCPDF only escaped text, local files and
     * inline image data, never a URL. Added to "config.audit.ignore" as exment-boilerplate does;
     * to be taken out with the move to TCPDF 7.
     */
    public const AUDIT_IGNORE = 'PKSA-2q83-1815-s24b';
    public const AUDIT_IGNORE_REASON = 'tecnickcom/tcpdf 6.x (required by elibyy/tcpdf-laravel): Exment gives TCPDF only escaped text, local files and inline image data, never a URL. To be removed with the move to TCPDF 7.';

    /** the version of Exment the composer.json is set to */
    public const EXMENT = '^8.0';

    /**
     * The packages changed when the composer.json has them (in require or require-dev).
     *
     * @var array<string, string>
     */
    public const PACKAGES = [
        'php' => '^8.3',
        'laravel/framework' => '^13.0',
        'exceedone/exment-admin-core' => '^3.0',
        'illuminate/support' => '^13.0',
        'laravel/passport' => '^13.0',
        'laravel/sanctum' => '^4.3.1',
        'laravel/tinker' => '^3.0',
        'elibyy/tcpdf-laravel' => '^13.0',
        'phpoffice/phpspreadsheet' => '^5.13',
        'symfony/css-selector' => '^7.0|^8.0',
        'symfony/dom-crawler' => '^7.0|^8.0',
        'phpunit/phpunit' => '^12.5',
        'onelogin/php-saml' => '^4.6',
    ];

    /** the packages taken out (8.0 does not use them; they do not install with Laravel 13) */
    public const REMOVED = ['dms/phpunit-arraysubset-asserts', 'aacotroneo/laravel-saml2'];

    /**
     * SAML: 8.0 uses onelogin/php-saml 4 directly (exment-boilerplate 8.0), not through
     * aacotroneo/laravel-saml2 (which keeps php-saml 3). A site with it gets this one instead.
     */
    public const SAML_OLD = 'aacotroneo/laravel-saml2';
    public const SAML = 'onelogin/php-saml';

    /**
     * The packages of exment-boilerplate 7.3: any other one in "require" was added by the site,
     * and may not support Laravel 13 yet.
     */
    public const BOILERPLATE = [
        'php', 'ext-ldap', 'aacotroneo/laravel-saml2', 'composer/composer', 'dms/phpunit-arraysubset-asserts',
        'doctrine/dbal', 'elibyy/tcpdf-laravel', 'exceedone/exment', 'exceedone/exment-admin-core', 'exment-git/spout',
        'guzzlehttp/guzzle', 'illuminate/support', 'intervention/image', 'kylekatarnls/update-helper',
        'laravel/browser-kit-testing', 'laravel/framework', 'laravel/helpers', 'laravel/passport', 'laravel/sanctum',
        'laravel/slack-notification-channel', 'laravel/socialite', 'laravel/tinker', 'laravel/ui', 'lcobucci/jwt',
        'league/flysystem-aws-s3-v3', 'league/flysystem-azure-blob-storage', 'league/flysystem-ftp',
        'league/flysystem-sftp-v3', 'meilisearch/meilisearch-php', 'mews/purifier', 'myclabs/php-enum',
        'phpoffice/phpspreadsheet', 'phpseclib/phpseclib', 'pragmarx/google2fa', 'spatie/flysystem-dropbox',
        'symfony/css-selector', 'symfony/dom-crawler', 'webpatser/laravel-uuid', 'onelogin/php-saml',
    ];

    /**
     * Whether this PHP can run Exment 8.0.
     */
    public static function phpOk(string $phpVersion = PHP_VERSION): bool
    {
        return version_compare($phpVersion, static::PHP_MIN, '>=');
    }

    /**
     * The database of this site, when it can be read: ['type' => mysql|mariadb|sqlsrv, 'version' => ...].
     *
     * @return array{type: string, version: string}|null
     */
    public static function database(): ?array
    {
        return \Exceedone\Exment\Services\SystemRequire\Security\SupportedVersionSecurity::database();
    }

    /**
     * The message when the database is older than Exment 8.0 needs; null when it is new enough,
     * or when it is not known.
     *
     * @param array{type: string, version: string}|null $database
     */
    public static function databaseTooOld(?array $database): ?string
    {
        if (!isset($database)) {
            return null;
        }
        $min = static::DATABASE_MIN[$database['type']] ?? null;
        if ($min === null) {
            return null;
        }
        // "10.6.21-MariaDB-ubu2204", "5.7.44-log", "15.00.2000": the numbers at the start
        if (!preg_match('/^\d+(\.\d+)*/', $database['version'], $m) || version_compare($m[0], $min, '>=')) {
            return null;
        }
        $names = ['mysql' => 'MySQL', 'mariadb' => 'MariaDB', 'sqlsrv' => 'SQL Server'];
        $name = $names[$database['type']] ?? $database['type'];
        return "This database is $name {$database['version']}: Exment 8.0 needs $name $min or later. Update the database first (with a backup), and check that Exment 7.3 runs on it. Nothing was changed.\n"
            . "このデータベースは $name {$database['version']} です。Exment 8.0 には $name $min 以上が要ります。先に（バックアップを取ってから）データベースを新しくし、Exment 7.3 が動くことを確かめてください。何も変えていません。";
    }

    /**
     * What changes in the composer.json.
     *
     * @param array<string, mixed> $json the root composer.json
     * @return array{changes: array<int, array{section: string, package: string, from: string, to: string}>, removes: array<int, array{section: string, package: string}>, added: array<int, string>}
     */
    public static function plan(array $json): array
    {
        $changes = [];
        $removes = [];
        foreach (['require', 'require-dev'] as $section) {
            $packages = is_array($json[$section] ?? null) ? $json[$section] : [];
            foreach ($packages as $package => $constraint) {
                $package = strval($package);
                $constraint = is_scalar($constraint) ? strval($constraint) : '';
                if (in_array($package, static::REMOVED, true)) {
                    $removes[] = ['section' => $section, 'package' => $package];
                    continue;
                }
                $to = $package === 'exceedone/exment' ? static::EXMENT : (static::PACKAGES[$package] ?? null);
                if (!is_null($to) && $to !== $constraint) {
                    $changes[] = ['section' => $section, 'package' => $package, 'from' => $constraint, 'to' => $to];
                }
            }
        }
        // SAML: aacotroneo/laravel-saml2 is taken out (above), onelogin/php-saml ^4.6 added
        $hasSamlOld = isset($json['require'][static::SAML_OLD]) || isset($json['require-dev'][static::SAML_OLD]);
        $hasSaml = isset($json['require'][static::SAML]) || isset($json['require-dev'][static::SAML]);
        if ($hasSamlOld && !$hasSaml) {
            $changes[] = ['section' => 'require', 'package' => static::SAML, 'from' => '', 'to' => static::PACKAGES[static::SAML]];
        }

        // a composer.json without exceedone/exment (it comes through another package): set it
        $hasExment = isset($json['require']['exceedone/exment']) || isset($json['require-dev']['exceedone/exment']);
        if (!$hasExment) {
            $changes[] = ['section' => 'require', 'package' => 'exceedone/exment', 'from' => '', 'to' => static::EXMENT];
        }
        // "config": {"platform": {"php": "8.2.0"}} (the zip of exment.net): composer takes the PHP
        // as that one, so "composer update -W" stops ("your php version (8.2.0; overridden via config.platform"
        $platform = static::platformPhp($json);
        if ($platform !== null && static::platformPhpTooOld($platform)) {
            $changes[] = ['section' => 'config.platform', 'package' => 'php', 'from' => $platform, 'to' => static::PLATFORM_PHP];
        }
        // "config": {"audit": {"ignore": ...}}: Composer 2.9 or later stops on tcpdf 6 without it
        // ("from" is the advisories the site ignores already)
        $ignored = static::auditIgnored($json);
        if (!in_array(static::AUDIT_IGNORE, $ignored, true)) {
            $changes[] = ['section' => 'config.audit.ignore', 'package' => static::AUDIT_IGNORE, 'from' => implode(' ', $ignored), 'to' => static::AUDIT_IGNORE_REASON];
        }

        $added = [];
        foreach (array_keys(is_array($json['require'] ?? null) ? $json['require'] : []) as $package) {
            $package = strval($package);
            if (!in_array($package, static::BOILERPLATE, true) && !str_starts_with($package, 'ext-')) {
                $added[] = $package;
            }
        }

        return ['changes' => $changes, 'removes' => $removes, 'added' => $added];
    }

    /**
     * The "config.platform.php" of the composer.json, when it has one.
     *
     * @param array<string, mixed> $json
     */
    public static function platformPhp(array $json): ?string
    {
        $config = is_array($json['config'] ?? null) ? $json['config'] : [];
        $platform = is_array($config['platform'] ?? null) ? $config['platform'] : [];
        $php = $platform['php'] ?? null;
        return is_string($php) && $php !== '' ? $php : null;
    }

    /**
     * The advisories in "config.audit.ignore": a list of ids, or an object of id => reason.
     *
     * @param array<string, mixed> $json
     * @return string[]
     */
    public static function auditIgnored(array $json): array
    {
        $config = is_array($json['config'] ?? null) ? $json['config'] : [];
        $audit = is_array($config['audit'] ?? null) ? $config['audit'] : [];
        $ignore = is_array($audit['ignore'] ?? null) ? $audit['ignore'] : [];
        $ids = array_is_list($ignore) ? $ignore : array_keys($ignore);
        return array_values(array_map('strval', array_filter($ids, 'is_scalar')));
    }

    /**
     * Whether the "config.platform.php" is older than Exment 8.0 needs ("8.2.0", "8.2"); one that
     * is not a version is left as it is.
     */
    public static function platformPhpTooOld(string $platform): bool
    {
        if (!preg_match('/^\d+(\.\d+)*/', $platform, $m)) {
            return false;
        }
        // "8.3" is 8.3.0 (version_compare takes "8.3" as older than "8.3.0")
        $version = $m[0] . str_repeat('.0', max(0, 2 - substr_count($m[0], '.')));
        return version_compare($version, static::PLATFORM_PHP, '<');
    }

    /**
     * The composer.json with the changes.
     *
     * @param array<string, mixed> $json
     * @param array{changes: array<int, array{section: string, package: string, from: string, to: string}>, removes: array<int, array{section: string, package: string}>, added: array<int, string>} $plan
     * @return array<string, mixed>
     */
    public static function apply(array $json, array $plan): array
    {
        foreach ($plan['changes'] as $change) {
            if ($change['section'] === 'config.platform') {
                if (!is_array($json['config'] ?? null)) {
                    $json['config'] = [];
                }
                if (!is_array($json['config']['platform'] ?? null)) {
                    $json['config']['platform'] = [];
                }
                $json['config']['platform'][$change['package']] = $change['to'];
                continue;
            }
            if ($change['section'] === 'config.audit.ignore') {
                if (!is_array($json['config'] ?? null)) {
                    $json['config'] = [];
                }
                if (!is_array($json['config']['audit'] ?? null)) {
                    $json['config']['audit'] = [];
                }
                $ignore = is_array($json['config']['audit']['ignore'] ?? null) ? $json['config']['audit']['ignore'] : [];
                // a list stays a list; else id => reason (the way of exment-boilerplate)
                if (count($ignore) > 0 && array_is_list($ignore)) {
                    $ignore[] = $change['package'];
                } else {
                    $ignore[$change['package']] = $change['to'];
                }
                $json['config']['audit']['ignore'] = $ignore;
                continue;
            }
            if (!is_array($json[$change['section']] ?? null)) {
                $json[$change['section']] = [];
            }
            $json[$change['section']][$change['package']] = $change['to'];
        }
        foreach ($plan['removes'] as $remove) {
            unset($json[$remove['section']][$remove['package']]);
        }
        return $json;
    }

    /**
     * The JSON written back: the way composer writes it (4 spaces, no escaped slashes or unicode).
     *
     * @param array<string, mixed> $json
     */
    public static function encode(array $json): string
    {
        return strval(json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . "\n";
    }

    /**
     * The one line of composer that does the same as --write (for a person who changes it by hand).
     *
     * @param array{changes: array<int, array{section: string, package: string, from: string, to: string}>, removes: array<int, array{section: string, package: string}>, added: array<int, string>} $plan
     * @return string[]
     */
    public static function commands(array $plan): array
    {
        $lines = [];
        foreach (['require' => '', 'require-dev' => ' --dev'] as $section => $dev) {
            $removes = array_column(array_filter($plan['removes'], fn ($r) => $r['section'] === $section), 'package');
            if (count($removes) > 0) {
                $lines[] = 'composer remove' . $dev . ' --no-update ' . implode(' ', $removes);
            }
        }
        foreach (['require' => '', 'require-dev' => ' --dev'] as $section => $dev) {
            $args = [];
            foreach ($plan['changes'] as $change) {
                if ($change['section'] === $section && $change['package'] !== 'php') {
                    $args[] = '"' . $change['package'] . ':' . $change['to'] . '"';
                }
            }
            if (count($args) > 0) {
                $lines[] = 'composer require' . $dev . ' --no-update ' . implode(' ', $args);
            }
        }
        foreach ($plan['changes'] as $change) {
            if ($change['section'] === 'config.platform') {
                $lines[] = 'composer config platform.' . $change['package'] . ' ' . $change['to'];
            }
            if ($change['section'] === 'config.audit.ignore') {
                // "composer config audit.ignore" sets the whole list: the ones there already too
                $lines[] = 'composer config audit.ignore ' . trim($change['from'] . ' ' . $change['package']);
            }
        }
        $lines[] = 'composer update -W';
        $lines[] = 'php artisan exment:update';
        return $lines;
    }
    /**
     * The cache and broadcasting, whose names of .env changed with Laravel 11: the config files of a site of 7.3
     * read CACHE_DRIVER (the boilerplate) or CACHE_STORE (the zip, default "database"); those of 8.0 read
     * CACHE_STORE, then CACHE_DRIVER, then "file". A site whose store would be another one after its config files
     * are replaced with those of 8.0 (both names with different values, only one of them, none with the default of
     * the zip) is told, with what to set to keep the store of now: both names with the value in use, in .env or, when
     * a value comes from there, in the environment variables of the server (which win over .env).
     *
     * Only the names and the names of the stores are shown.
     *
     * @param array<string, string|array{value: string, from: string}> $env readEnv() (a text alone is a value of .env)
     * @param array<string, mixed> $now setting (cache.default, broadcasting.default) => the value in use
     * @return array<int, string>
     */
    public static function envNames(array $env, array $now): array
    {
        // the setting => the new name, the old name, the default of the config files of 8.0
        $pairs = [
            'cache.default' => ['CACHE_STORE', 'CACHE_DRIVER', 'file'],
            'broadcasting.default' => ['BROADCAST_CONNECTION', 'BROADCAST_DRIVER', 'null'],
        ];
        $value = function (string $name) use ($env): string {
            $item = $env[$name] ?? null;
            return trim(strval(is_array($item) ? ($item['value'] ?? '') : ($item ?? '')));
        };
        $fromServer = function (string $name) use ($env): bool {
            $item = $env[$name] ?? null;
            return is_array($item) && ($item['from'] ?? null) === static::FROM_SERVER;
        };
        $lines = [];
        foreach ($pairs as $key => [$new, $old, $default]) {
            $current = is_scalar($now[$key] ?? null) ? strval($now[$key]) : '';
            // what the config files of 8.0 give: the new name, then the old one (an empty value is not set), then the default
            $after = $value($new) ?: ($value($old) ?: $default);
            if ($current === '' || $after === $current) {
                continue;
            }
            [$a, $c] = [static::shownValue($after), static::shownValue($current)];
            $server = $fromServer($new) || $fromServer($old);
            $where = $server ? 'in the environment variables of the server (Docker and so on), which win over .env' : 'in .env';
            $whereJa = $server ? 'サーバーの環境変数（Docker など。.env より強い）' : '.env';
            if ($c === static::HIDDEN) {
                $keep = "To keep the store of now, set {$new} and {$old} both to the value in use now {$where}.";
                $keepJa = "いまのままにするなら、{$whereJa}で {$new} と {$old} の両方に、いま使っている値を設定してください。";
            } else {
                $keep = "To keep {$c}, set {$new}={$c} and {$old}={$c} {$where}.";
                $keepJa = "いまの {$c} のままにするなら、{$whereJa}で {$new}={$c} と {$old}={$c} の両方を設定してください。";
            }
            $lines[] = "Exment 7.3 uses {$c} ({$key}); with the config files of 8.0 it would be {$a}. {$keep} / "
                . "7.3 では {$c} を使っています（{$key}）。8.0 の config のファイルにすると {$a} になります。{$keepJa}";
        }
        return $lines;
    }

    /** readEnv(): the value comes from .env. */
    public const FROM_ENV = 'env';
    /** readEnv(): the value comes from a variable of the server (Docker and so on), which wins over .env. */
    public const FROM_SERVER = 'server';
    /** A value that is not the name of a store, as it is shown. */
    public const HIDDEN = '(…)';

    protected static function shownValue(string $value): string
    {
        return preg_match('/^[A-Za-z0-9_.\-]{1,40}$/', $value) === 1 ? $value : static::HIDDEN;
    }

    /**
     * The names as Laravel's env() gives them: a variable of the server ($_SERVER, $_ENV, getenv(), in this order)
     * wins over .env, and .env is read by Dotenv (the last line of a name, ${...}, quotes, comments); null, (null),
     * empty and (empty) are not set.
     *
     * @param array<int, string> $names
     * @param array<string, string>|null $server the variables of the server (null: of this process)
     * @return array<string, array{value: string, from: string}>|null null: .env cannot be read (Dotenv refuses it)
     */
    public static function readEnv(string $path, array $names, ?array $server = null): ?array
    {
        $server = $server ?? static::serverVariables();
        $withServer = static::loadEnvFile($path, $server, $names);
        $alone = static::loadEnvFile($path, array_diff_key($server, array_flip($names)), $names);
        if ($withServer === null || $alone === null) {
            return null;
        }
        $values = [];
        foreach ($names as $name) {
            $value = static::asEnv($withServer[$name] ?? null);
            if ($value === null || $value === '') {
                continue;
            }
            $values[$name] = [
                'value' => $value,
                'from' => array_key_exists($name, $server) && static::asEnv($alone[$name] ?? null) !== $value ? static::FROM_SERVER : static::FROM_ENV,
            ];
        }
        return $values;
    }

    /**
     * The variables of this process, as Laravel's env() finds them first: $_SERVER, then $_ENV, then getenv().
     *
     * @return array<string, string>
     */
    public static function serverVariables(): array
    {
        $variables = [];
        $all = getenv();
        foreach ([is_array($all) ? $all : [], $_ENV, $_SERVER] as $source) {
            foreach ($source as $name => $value) {
                if (is_string($name) && is_scalar($value) && !is_bool($value)) {
                    $variables[$name] = strval($value);
                }
            }
        }
        return $variables;
    }

    /**
     * The values of .env loaded by Dotenv over $server (a variable of the server wins, as for Laravel).
     *
     * @param array<string, string> $server
     * @param array<int, string> $names
     * @return array<string, string|null>|null null: Dotenv refuses the file
     */
    protected static function loadEnvFile(string $path, array $server, array $names): ?array
    {
        // written to the adapter itself, not through the repository: defined from outside, so .env does not overwrite them
        $adapter = \Dotenv\Repository\Adapter\ArrayAdapter::create()->get();
        foreach ($server as $name => $value) {
            $adapter->write($name, $value);
        }
        $repository = \Dotenv\Repository\RepositoryBuilder::createWithNoAdapters()->addAdapter($adapter)->immutable()->make();
        if (is_file($path)) {
            try {
                $content = @file_get_contents($path);
                if (!is_string($content)) {
                    return null;
                }
                (new \Dotenv\Dotenv(new \Dotenv\Store\StringStore($content), new \Dotenv\Parser\Parser(), new \Dotenv\Loader\Loader(), $repository))->load();
            } catch (\Throwable $e) {
                return null;
            }
        }
        $values = [];
        foreach ($names as $name) {
            $values[$name] = $repository->get($name);
        }
        return $values;
    }

    /**
     * A value as Laravel's env() gives it: true / false, null and empty in words, quotes around it.
     */
    protected static function asEnv(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        switch (strtolower($value)) {
            case 'true':
            case '(true)':
                return '1';
            case 'false':
            case '(false)':
            case 'empty':
            case '(empty)':
                return '';
            case 'null':
            case '(null)':
                return null;
        }
        if (preg_match('/\A([\'"])(.*)\1\z/s', $value, $matches)) {
            return $matches[2];
        }
        return $value;
    }
}
