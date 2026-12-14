<?php

namespace Exceedone\Exment\Services\Update;

use Composer\Json\JsonManipulator;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;
use Exceedone\Exment\Controllers\TuningController;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\SystemRequire\Security\UpgradeBlockSecurity;
use Exceedone\Exment\Services\Installer\ComposerJsonUpgrade;
use Symfony\Component\Process\ExecutableFinder;

/**
 * "php artisan exment:upgrade": the site to the newest version of its line in one step.
 * composer.json is made ready for it (what keeps "composer update" from bringing the new version,
 * see changes()), then: down, a backup of Exment, "composer update -W", "exment:update", up.
 * This class has the parts (the checks, the changes of composer.json, the copies); the command
 * runs them. composer is run only from the command line, never from the screens.
 */
class SiteUpgrade
{
    /** the line of the versions this code belongs to */
    public const LINE = '8.0';

    /** the constraint of exceedone/exment set in composer.json */
    public const EXMENT = '^8.0';

    /** the PHP that the newest version of the line needs (exceedone/exment's "php") */
    public const PHP_MIN = '8.3.0';

    /**
     * The advisory of tecnickcom/tcpdf < 7: Composer 2.9 or later does not install tcpdf 6, which
     * elibyy/tcpdf-laravel needs. Exment gives TCPDF only escaped text, local files and inline
     * image data, never a URL.
     */
    public const AUDIT_IGNORE = 'PKSA-2q83-1815-s24b';
    public const AUDIT_IGNORE_REASON = 'tecnickcom/tcpdf 6.x (required by elibyy/tcpdf-laravel): Exment gives TCPDF only escaped text, local files and inline image data, never a URL. To be removed with the move to TCPDF 7.';

    /** the packages that keep composer from bringing the new version: taken out */
    public const REMOVED = [
        // keeps onelogin/php-saml 3; Exment uses php-saml 4.6 itself
        ['section' => 'require', 'name' => 'aacotroneo/laravel-saml2'],
        ['section' => 'require-dev', 'name' => 'aacotroneo/laravel-saml2'],
        // the newer versions need PHP 8.3, and Exment does not need it on a site
        ['section' => 'require-dev', 'name' => 'laravel/pint'],
    ];

    /** the packages set in "require" (when the constraint there does not already take only these) */
    public const REQUIRED = [
        'onelogin/php-saml' => '^4.6',
        'robrichards/xmlseclibs' => '^4.0.2',
    ];

    /** the composer plugin that a non-interactive composer stops on when allow-plugins does not name it */
    public const PLUGIN_OFF = 'kylekatarnls/update-helper';

    /** @var string|null for tests: the folder of the site */
    public static $basePathForTest = null;

    /** @var string|null for tests: where the copies of composer.json and composer.lock are kept */
    public static $storagePathForTest = null;

    public static function basePath(string $file = ''): string
    {
        $base = static::$basePathForTest ?? base_path();
        return $file === '' ? $base : rtrim($base, '/\\') . DIRECTORY_SEPARATOR . $file;
    }

    public static function storagePath(): string
    {
        return static::$storagePathForTest ?? storage_path('app' . DIRECTORY_SEPARATOR . 'exment-upgrade');
    }

    /**
     * Why the command is off here; null when it may run. EXMENT_UPGRADE_COMMAND decides when it
     * is set; else it is off on a server whose updates are done by its operator (a SaaS: the
     * update button off, the actions on the server off, or the tuning locked).
     */
    public static function disabledReason(): ?string
    {
        $flag = config('exment.upgrade_command');
        if (!is_null($flag) && $flag !== '') {
            return boolval($flag) ? null : 'EXMENT_UPGRADE_COMMAND=false';
        }
        if (config('exment.pending_update_button') === false) {
            return 'EXMENT_PENDING_UPDATE_BUTTON=false';
        }
        try {
            if (!TuningController::serverActionsAllowed()) {
                return 'EXMENT_TUNING_SERVER_ACTIONS=false';
            }
            if (in_array(Features::TUNING, Features::lockedKeys(), true)) {
                return 'EXMENT_FEATURES_LOCKED=' . Features::TUNING;
            }
        } catch (\Throwable $e) {
        }
        return null;
    }

    public static function enabled(): bool
    {
        return is_null(static::disabledReason());
    }

    /** the variable of the environment set for the "exment:update" started by the upgrade (no composer again) */
    public const NESTED_ENV = 'EXMENT_UPDATE_FROM_UPGRADE';

    /**
     * Why "php artisan exment:update" does not run composer here; null when it may. Never from a
     * screen (a web request, Artisan::call of the update button or of a restore: they give
     * --no-composer), never in the "exment:update" that the upgrade itself starts, never with
     * --no-composer. Else EXMENT_UPDATE_RUNS_COMPOSER decides when it is set; when it is not, the
     * same as exment:upgrade (off on a server whose updates are done by its operator).
     */
    public static function updateComposerOffReason(bool $noComposerOption = false): ?string
    {
        $nested = getenv(static::NESTED_ENV);
        if ((is_string($nested) && $nested === '1') || strval($_SERVER[static::NESTED_ENV] ?? '') === '1') {
            return 'started by the upgrade';
        }
        if ($noComposerOption) {
            return '--no-composer';
        }
        if (!app()->runningInConsole()) {
            return 'not from the command line';
        }
        // the tests: only with a folder of the site given (never the composer.json of the checkout)
        if (app()->runningUnitTests() && is_null(static::$basePathForTest)) {
            return 'tests';
        }
        $flag = config('exment.update_runs_composer');
        if (!is_null($flag) && $flag !== '') {
            return boolval($flag) ? null : 'EXMENT_UPDATE_RUNS_COMPOSER=false';
        }
        return static::disabledReason();
    }

    /**
     * What keeps the site from the newest version of its line, or keeps its SAML login stopped,
     * in words (UpgradeBlockSecurity: aacotroneo/laravel-saml2, one version of exceedone/exment,
     * the advisory of TCPDF not ignored; and onelogin/php-saml before 4.6 or
     * robrichards/xmlseclibs before 4.0.2 in composer.lock). Empty: nothing to fix,
     * "exment:update" does not run composer.
     *
     * @return string[]
     */
    public static function fixReasons(): array
    {
        $reasons = [];
        try {
            $reasons = UpgradeBlockSecurity::causeTexts(UpgradeBlockSecurity::causesIn(static::basePath()));
            $path = static::basePath('composer.lock');
            $lock = is_file($path) && is_readable($path) ? json_decode(strval(@file_get_contents($path)), true) : null;
            if (is_array($lock)) {
                $minimums = ['onelogin/php-saml' => '4.6.0', 'robrichards/xmlseclibs' => '4.0.2'];
                foreach (['packages', 'packages-dev'] as $key) {
                    foreach (is_array($lock[$key] ?? null) ? $lock[$key] : [] as $package) {
                        $name = is_array($package) ? ($package['name'] ?? null) : null;
                        $version = is_array($package) && is_scalar($package['version'] ?? null) ? ltrim(strval($package['version']), 'vV') : '';
                        if (is_string($name) && isset($minimums[$name]) && preg_match('/^\d+(\.\d+)*$/', $version) && version_compare($version, $minimums[$name], '<')) {
                            $reasons[] = "$name $version is old ({$minimums[$name]} or later is needed by the SAML login).";
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
        }
        return array_values(array_unique(array_map('strval', $reasons)));
    }


    /**
     * What changes in composer.json; empty when it is ready.
     *
     * @param array<mixed> $json the composer.json, decoded
     * @return array<int, array{kind: string, section: string, name: string, from: string, to: mixed}>
     *   kind: "remove" (a package taken out), "require" (a package set to "to"), "audit" (the
     *   advisory added to config.audit.ignore: "to" is the new value), "plugin" (allow-plugins);
     *   and the ones of ComposerJsonUpgrade (what exment:update of 8.0 changes after the update
     *   from 7.3): "script" (an entry of scripts.pre-package-uninstall taken out), "platform"
     *   (config.platform.php), "remove" (dms/phpunit-arraysubset-asserts)
     */
    public static function changes(array $json): array
    {
        $changes = [];
        $ours = array_column(static::REMOVED, 'name');
        foreach (ComposerJsonUpgrade::plan($json) as $change) {
            if (in_array($change['kind'], ['script', 'platform'], true) || ($change['kind'] === 'remove' && !in_array($change['name'], $ours, true))) {
                $changes[] = $change;
            }
        }
        foreach (static::REMOVED as $removed) {
            $packages = is_array($json[$removed['section']] ?? null) ? $json[$removed['section']] : [];
            if (array_key_exists($removed['name'], $packages)) {
                $changes[] = ['kind' => 'remove', 'section' => $removed['section'], 'name' => $removed['name'], 'from' => static::scalar($packages[$removed['name']]), 'to' => null];
            }
        }

        $require = is_array($json['require'] ?? null) ? $json['require'] : [];
        $requireDev = is_array($json['require-dev'] ?? null) ? $json['require-dev'] : [];
        $targets = ['exceedone/exment' => static::EXMENT] + static::REQUIRED;
        foreach ($targets as $package => $to) {
            $section = array_key_exists($package, $require) || !array_key_exists($package, $requireDev) ? 'require' : 'require-dev';
            $from = static::scalar(($section === 'require' ? $require : $requireDev)[$package] ?? '');
            if ($from !== '' && !static::needsConstraint($from, $to)) {
                continue;
            }
            $changes[] = ['kind' => 'require', 'section' => $section, 'name' => $package, 'from' => $from, 'to' => $to];
        }

        $config = is_array($json['config'] ?? null) ? $json['config'] : [];
        $audit = is_array($config['audit'] ?? null) ? $config['audit'] : [];
        $ignore = is_array($audit['ignore'] ?? null) ? $audit['ignore'] : [];
        $ids = array_is_list($ignore) ? $ignore : array_keys($ignore);
        if (!in_array(static::AUDIT_IGNORE, array_map('strval', array_filter($ids, 'is_scalar')), true)) {
            // a list stays a list (the ones there are kept); else id => reason, as exment-boilerplate
            if (count($ignore) > 0 && array_is_list($ignore)) {
                $ignore[] = static::AUDIT_IGNORE;
            } else {
                $ignore[static::AUDIT_IGNORE] = static::AUDIT_IGNORE_REASON;
            }
            $changes[] = ['kind' => 'audit', 'section' => 'config', 'name' => 'audit.ignore', 'from' => implode(' ', array_map('strval', array_filter($ids, 'is_scalar'))), 'to' => $ignore];
        }

        // allow-plugins: true (all) or an entry for the plugin already: left as it is
        $allow = $config['allow-plugins'] ?? null;
        if (!is_bool($allow) && !(is_array($allow) && array_key_exists(static::PLUGIN_OFF, $allow))) {
            $changes[] = ['kind' => 'plugin', 'section' => 'config', 'name' => 'allow-plugins.' . static::PLUGIN_OFF, 'from' => '', 'to' => false];
        }

        return $changes;
    }

    /**
     * Whether the constraint $from is to be set to $to: unless it takes only versions of $to and is
     * open to the newer ones of that major version ("^7.3.10", "^7.3.11" stay; "^7.3", "7.3.9",
     * "~7.3.9", "*" change: with ^7.3.10, composer stops with the reason when it cannot bring the
     * new version, instead of keeping the old one without an error). A development branch
     * ("dev-...") or one that cannot be read is left as it is.
     */
    public static function needsConstraint(string $from, string $to): bool
    {
        if (str_contains($from, 'dev-') || str_contains($from, '-dev') || str_contains($from, '@dev')) {
            return false;
        }
        try {
            $parser = new VersionParser();
            $current = $parser->parseConstraints($from);
            $major = intval(ltrim($to, '^~'));
            // the top of the major version: 7.99999.0 for ^7.3.10, 4.99999.0 for ^4.6
            $top = new Constraint('==', $parser->normalize($major . '.99999.0'));
            return !(Intervals::isSubsetOf($current, $parser->parseConstraints($to)) && $current->matches($top));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The version of exceedone/exment in composer.lock; null when it is not there.
     */
    public static function lockedVersion(): ?string
    {
        $path = static::basePath('composer.lock');
        $contents = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;
        $lock = is_string($contents) ? json_decode($contents, true) : null;
        if (!is_array($lock)) {
            return null;
        }
        foreach (['packages', 'packages-dev'] as $key) {
            foreach (is_array($lock[$key] ?? null) ? $lock[$key] : [] as $package) {
                if (is_array($package) && ($package['name'] ?? null) === 'exceedone/exment') {
                    return is_scalar($package['version'] ?? null) ? strval($package['version']) : null;
                }
            }
        }
        return null;
    }

    /**
     * The composer.json with the changes: only the changed parts are touched (composer's own
     * editor); when it cannot make one, the whole file is written again the way composer writes it.
     * Null when the file cannot be read as JSON.
     *
     * @param array<int, array{kind: string, section: string, name: string, from: string, to: mixed}> $changes
     */
    public static function apply(string $contents, array $changes): ?string
    {
        $json = json_decode($contents, true);
        if (!is_array($json)) {
            return null;
        }
        if (count($changes) === 0) {
            return $contents;
        }
        $sort = boolval($json['config']['sort-packages'] ?? false);
        try {
            // the scripts: the way of ComposerJsonUpgrade (one item a line, as composer writes them)
            $scripts = array_values(array_filter($changes, fn ($c) => $c['kind'] === 'script'));
            $edited = count($scripts) > 0 ? ComposerJsonUpgrade::apply($contents, $scripts) : $contents;
            $manipulator = new JsonManipulator(strval($edited));
            $ok = is_string($edited);
            foreach ($changes as $change) {
                $ok = $ok && match ($change['kind']) {
                    'remove' => $manipulator->removeSubNode($change['section'], $change['name']),
                    'require' => $manipulator->addLink($change['section'], $change['name'], strval($change['to']), $sort),
                    'audit', 'plugin', 'platform' => $manipulator->addConfigSetting($change['name'], $change['to']),
                    default => true,
                };
            }
            $result = $manipulator->getContents();
            if ($ok && is_array(json_decode($result, true)) && json_decode($result, true) == static::applyArray($json, $changes)) {
                return $result;
            }
        } catch (\Throwable $e) {
        }
        return strval(json_encode(static::applyArray($json, $changes), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . "\n";
    }

    /**
     * The changes on the decoded composer.json.
     *
     * @param array<mixed> $json
     * @param array<int, array{kind: string, section: string, name: string, from: string, to: mixed}> $changes
     * @return array<mixed>
     */
    public static function applyArray(array $json, array $changes): array
    {
        foreach ($changes as $change) {
            switch ($change['kind']) {
                case 'remove':
                    unset($json[$change['section']][$change['name']]);
                    break;
                case 'require':
                    if (!is_array($json[$change['section']] ?? null)) {
                        $json[$change['section']] = [];
                    }
                    $json[$change['section']][$change['name']] = $change['to'];
                    break;
                case 'script':
                    $hook = $json['scripts'][$change['name']] ?? [];
                    $rest = array_values(array_filter((array) $hook, fn ($s) => $s !== $change['from']));
                    if (count($rest) === 0) {
                        unset($json['scripts'][$change['name']]);
                    } else {
                        $json['scripts'][$change['name']] = is_array($hook) ? $rest : $rest[0];
                    }
                    break;
                case 'audit':
                case 'plugin':
                case 'platform':
                    $parts = explode('.', $change['name'], 2);
                    $key = $parts[0];
                    $sub = $parts[1] ?? '';
                    if (!is_array($json['config'] ?? null)) {
                        $json['config'] = [];
                    }
                    if (!is_array($json['config'][$key] ?? null)) {
                        $json['config'][$key] = [];
                    }
                    $json['config'][$key][$sub] = $change['to'];
                    break;
            }
        }
        return $json;
    }

    /**
     * One line about a change.
     *
     * @param array{kind: string, section: string, name: string, from: string, to: mixed} $change
     */
    public static function describe(array $change): string
    {
        return match ($change['kind']) {
            'remove' => "{$change['section']}: {$change['name']} taken out",
            'require' => "{$change['section']}: {$change['name']} " . ($change['from'] === '' ? '' : "{$change['from']} -> ") . strval($change['to']),
            'audit' => 'config.audit.ignore: ' . static::AUDIT_IGNORE . ' added (Composer 2.9 or later does not install TCPDF 6 without it)',
            'plugin' => 'config.allow-plugins: ' . static::PLUGIN_OFF . ' false (a composer without questions stops on it otherwise)',
            'script', 'platform' => ComposerJsonUpgrade::describe($change),
            default => "{$change['section']}: {$change['name']}",
        };
    }

    /**
     * The lines of composer that make the same changes by hand, and the update.
     *
     * @param array<int, array{kind: string, section: string, name: string, from: string, to: mixed}> $changes
     * @return string[]
     */
    public static function commands(array $changes, bool $ignorePlatformReqs = false): array
    {
        $lines = [];
        foreach ($changes as $change) {
            if ($change['kind'] === 'audit') {
                $ids = trim($change['from'] . ' ' . static::AUDIT_IGNORE);
                $lines[] = 'composer config audit.ignore ' . $ids;
            }
            if ($change['kind'] === 'plugin') {
                $lines[] = 'composer config ' . $change['name'] . ' false';
            }
            if ($change['kind'] === 'platform') {
                $lines[] = 'composer config ' . $change['name'] . ' ' . strval($change['to']);
            }
            if ($change['kind'] === 'script') {
                $lines[] = '(composer.json: take "' . $change['from'] . '" out of scripts.' . $change['name'] . ')';
            }
        }
        foreach (['require' => '', 'require-dev' => ' --dev'] as $section => $dev) {
            $names = array_column(array_filter($changes, fn ($c) => $c['kind'] === 'remove' && $c['section'] === $section), 'name');
            if (count($names) > 0) {
                $lines[] = 'composer remove' . $dev . ' --no-update ' . implode(' ', $names);
            }
        }
        foreach (['require' => '', 'require-dev' => ' --dev'] as $section => $dev) {
            $args = [];
            foreach ($changes as $change) {
                if ($change['kind'] === 'require' && $change['section'] === $section) {
                    $args[] = '"' . $change['name'] . ':' . strval($change['to']) . '"';
                }
            }
            if (count($args) > 0) {
                $lines[] = 'composer require' . $dev . ' --no-update ' . implode(' ', $args);
            }
        }
        $lines[] = 'php artisan down';
        $lines[] = 'php artisan exment:backup';
        $lines[] = 'COMPOSER_MEMORY_LIMIT=-1 composer update -W -n -o' . ($ignorePlatformReqs ? ' --ignore-platform-reqs' : '');
        $lines[] = 'php artisan exment:update';
        $lines[] = 'php artisan up';
        return $lines;
    }

    /**
     * The lines that differ between two texts (with one line around them): "-" before, "+" after.
     *
     * @return string[]
     */
    public static function diff(string $before, string $after): array
    {
        $a = preg_split('/\r\n|\n|\r/', rtrim($before, "\r\n")) ?: [];
        $b = preg_split('/\r\n|\n|\r/', rtrim($after, "\r\n")) ?: [];
        $n = count($a);
        $m = count($b);
        // the longest common lines (composer.json is short)
        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $a[$i] === $b[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }
        $ops = [];
        $i = $j = 0;
        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $a[$i] === $b[$j]) {
                $ops[] = [' ', $a[$i]];
                $i++;
                $j++;
            } elseif ($j < $m && ($i >= $n || $lcs[$i][$j + 1] >= $lcs[$i + 1][$j])) {
                $ops[] = ['+', $b[$j]];
                $j++;
            } else {
                $ops[] = ['-', $a[$i]];
                $i++;
            }
        }
        $lines = [];
        $last = -2;
        foreach ($ops as $k => [$op, $line]) {
            $near = ($op !== ' ')
                || (isset($ops[$k - 1]) && $ops[$k - 1][0] !== ' ')
                || (isset($ops[$k + 1]) && $ops[$k + 1][0] !== ' ');
            if (!$near) {
                continue;
            }
            if ($last >= 0 && $k > $last + 1) {
                $lines[] = '...';
            }
            $lines[] = $op . ' ' . $line;
            $last = $k;
        }
        return $lines;
    }

    /**
     * The command that runs composer: EXMENT_COMPOSER_PATH, else "composer" found in PATH, else
     * composer.phar in the folder of the site (a .phar is run with this PHP). Null: not found.
     *
     * @return string[]|null
     */
    public static function composerCommand(): ?array
    {
        $path = config('exment.composer_path');
        if (is_string($path) && trim($path) !== '') {
            $path = trim($path);
            return str_ends_with(strtolower($path), '.phar') ? [PHP_BINARY, $path] : [$path];
        }
        $found = (new ExecutableFinder())->find('composer');
        if (is_string($found) && $found !== '') {
            return str_ends_with(strtolower($found), '.phar') ? [PHP_BINARY, $found] : [$found];
        }
        $phar = static::basePath('composer.phar');
        if (is_file($phar)) {
            return [PHP_BINARY, $phar];
        }
        return null;
    }

    /**
     * Whether this PHP may start other programs (proc_open, not in disable_functions).
     */
    public static function processAvailable(): bool
    {
        $disabled = array_map('trim', explode(',', strval(ini_get('disable_functions'))));
        foreach (['proc_open', 'proc_close', 'proc_get_status'] as $function) {
            if (!function_exists($function) || in_array($function, $disabled, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The environment of composer: no memory limit, no questions, and a home for its cache when
     * the user has none.
     *
     * @return array<string, string>
     */
    public static function composerEnv(): array
    {
        $env = ['COMPOSER_MEMORY_LIMIT' => '-1', 'COMPOSER_NO_INTERACTION' => '1'];
        if (strval(getenv('HOME')) === '' && strval(getenv('COMPOSER_HOME')) === '' && strval(getenv('APPDATA')) === '') {
            $env['COMPOSER_HOME'] = static::storagePath() . DIRECTORY_SEPARATOR . 'composer-home';
        }
        return $env;
    }

    /**
     * The things to fix before the upgrade can run (nothing is changed by the checks).
     *
     * @return array<int, array{0: string, 1: string[]}> [what is wrong, the steps to fix it]
     */
    public static function checks(UpgradeRunner $runner, string $phpVersion = PHP_VERSION): array
    {
        $problems = [];
        if (version_compare($phpVersion, static::PHP_MIN, '<')) {
            $problems[] = ["The PHP of this command is $phpVersion: Exment " . static::LINE . ' needs PHP ' . static::PHP_MIN . ' or later.', [
                'Run the command with the newer PHP of the server, e.g.: /usr/bin/php8.3 artisan exment:update (Xserver: /usr/bin/php8.x)',
                'The PHP of the web and the one of the command line can differ: check with "php -v".',
            ]];
        }

        $json = static::basePath('composer.json');
        $contents = is_file($json) && is_readable($json) ? @file_get_contents($json) : false;
        if (!is_string($contents) || !is_array(json_decode($contents, true))) {
            $problems[] = ["$json cannot be read as JSON.", ['Run the command in the folder of the site, and check composer.json (e.g. composer validate).']];
        }

        $steps = [
            'Install composer (https://getcomposer.org/download/), or put composer.phar in ' . static::basePath() . ',',
            'or set its path in .env: EXMENT_COMPOSER_PATH=/path/to/composer (or composer.phar).',
        ];
        if (!static::processAvailable()) {
            $problems[] = ['This PHP cannot start composer: proc_open is not available (disable_functions in php.ini).', [
                'Allow proc_open in the php.ini of the command line, or run the steps yourself (php artisan exment:upgrade --dry-run shows them; then php artisan exment:update --no-composer).',
            ]];
        } else {
            $composer = static::composerCommand();
            if (is_null($composer)) {
                $problems[] = ['composer was not found.', $steps];
            } elseif ($runner->run(array_merge($composer, ['--version', '--no-interaction']), static::composerEnv(), null, 120) !== 0) {
                $problems[] = ['composer could not be run: ' . implode(' ', $composer) . ' --version', $steps];
            }
        }

        $notWritable = [];
        foreach (['composer.json', 'composer.lock', 'vendor'] as $name) {
            $path = static::basePath($name);
            $target = file_exists($path) ? $path : static::basePath();
            if (!is_writable($target)) {
                $notWritable[] = $target;
            }
        }
        if (count($notWritable) > 0) {
            $problems[] = ['These cannot be written by this user: ' . implode(', ', array_unique($notWritable)), [
                'Run the command as the owner of the files of the site (the user that ran composer before), not as root.',
            ]];
        }

        // the folder of the copies, or the nearest one that is there (it is made later)
        $storage = static::storagePath();
        $existing = $storage;
        while (!file_exists($existing) && dirname($existing) !== $existing) {
            $existing = dirname($existing);
        }
        if (!is_dir($existing) || !is_writable($existing)) {
            $problems[] = ["The copies of composer.json cannot be kept in $storage.", ['Check that the storage folder of the site can be written.']];
        }
        return $problems;
    }

    /**
     * Keep a copy of composer.json and composer.lock (a folder of the time in the storage).
     *
     * @return array<string, string> the name => the copy
     */
    public static function backupComposerFiles(): array
    {
        $dir = static::storagePath() . DIRECTORY_SEPARATOR . date('YmdHis');
        $suffix = '';
        for ($i = 2; file_exists($dir . $suffix); $i++) {
            $suffix = '-' . $i;
        }
        $dir .= $suffix;
        if (!@mkdir($dir, 0700, true)) {
            throw new \RuntimeException("$dir could not be made.");
        }
        $copies = [];
        foreach (['composer.json', 'composer.lock'] as $name) {
            $path = static::basePath($name);
            if (!is_file($path)) {
                continue;
            }
            $copy = $dir . DIRECTORY_SEPARATOR . $name;
            if (!@copy($path, $copy)) {
                throw new \RuntimeException("A copy of $path could not be made ($copy).");
            }
            $copies[$name] = $copy;
        }
        return $copies;
    }

    /**
     * Put the copies back.
     *
     * @param array<string, string> $copies the name => the copy
     * @return string[] the files that could not be put back
     */
    public static function restoreComposerFiles(array $copies): array
    {
        $failed = [];
        foreach ($copies as $name => $copy) {
            if (!@copy($copy, static::basePath($name))) {
                $failed[] = static::basePath($name);
            }
        }
        return $failed;
    }

    /**
     * The lines that put the site back by hand.
     *
     * @param array<string, string> $copies
     * @return string[]
     */
    public static function restoreSteps(array $copies): array
    {
        $base = static::basePath();
        $lines = ['cd ' . $base];
        foreach ($copies as $name => $copy) {
            $lines[] = (\Exment::isWindows() ? 'copy /Y ' : 'cp ') . $copy . ' ' . $name;
        }
        $lines[] = 'composer install -n -o   (the packages of the restored composer.lock)';
        $lines[] = 'php artisan up';
        return $lines;
    }

    /**
     * @param mixed $value
     */
    protected static function scalar($value): string
    {
        return is_scalar($value) ? strval($value) : '';
    }
}
