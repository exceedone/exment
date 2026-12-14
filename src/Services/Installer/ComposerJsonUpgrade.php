<?php

namespace Exceedone\Exment\Services\Installer;

use Composer\Json\JsonManipulator;
use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;

/**
 * The site's composer.json after the update from 7.3: what "php artisan exment:prepare-74" of 7.3
 * changed in it, done by "php artisan exment:update" when it is not done yet, so that the update
 * is: composer.json for 8.0, "composer update -W", "php artisan exment:update".
 *
 * Only what "composer update -W" lets stay is left here (what stops composer, such as
 * laravel/framework ^12.0, is changed before it, by the person or by exment:prepare-74):
 * - scripts.pre-package-uninstall entries whose class or method is not there (composer runs them
 *   on every package it takes out, and shows an error each time): taken out;
 * - the packages that 8.0 does not use (aacotroneo/laravel-saml2, dms/phpunit-arraysubset-asserts):
 *   taken out of composer.json; onelogin/php-saml set to ^4.6 when it does not take 4.6 or came with
 *   aacotroneo/laravel-saml2;
 * - config.platform.php below 8.3.0: set to 8.3.0.
 * The changes of the packages take effect at the next "composer update" (8.0 runs without them).
 * Nothing is changed when there is nothing to do; the composer.json is changed with composer's
 * own editor (the rest of the file stays as it is) and a copy of it is kept.
 */
class ComposerJsonUpgrade
{
    public const HOOK = 'pre-package-uninstall';

    /** the packages that 8.0 does not use (7.3 had them) */
    public const REMOVED = ['aacotroneo/laravel-saml2', 'dms/phpunit-arraysubset-asserts'];

    public const SAML_OLD = 'aacotroneo/laravel-saml2';
    public const PHP_SAML = 'onelogin/php-saml';
    public const PHP_SAML_CONSTRAINT = '^4.6';

    public const PLATFORM_PHP = '8.3.0';

    /** @var string|null for tests: the composer.json (the tests never change the one of the site) */
    public static $pathForTest = null;

    /**
     * The composer.json of the site; null in the tests that did not give one.
     */
    public static function path(): ?string
    {
        if (!is_null(static::$pathForTest)) {
            return static::$pathForTest;
        }
        if (app()->runningUnitTests()) {
            return null;
        }
        return base_path('composer.json');
    }

    /**
     * What changes in the composer.json; empty when it is ready.
     *
     * @param array<mixed> $json the composer.json, decoded
     * @return array<int, array{kind: string, section: string, name: string, from: string, to: string|null}>
     *   kind: "script" (an entry of scripts.pre-package-uninstall taken out), "remove" (a package
     *   taken out), "require" (a package set to "to"), "platform" (config.platform.php set to "to")
     */
    public static function plan(array $json): array
    {
        $changes = [];

        // scripts.pre-package-uninstall: the entries whose class or method is not there
        $scripts = is_array($json['scripts'] ?? null) ? $json['scripts'] : [];
        if (array_key_exists(static::HOOK, $scripts)) {
            foreach ((array) $scripts[static::HOOK] as $script) {
                if (is_string($script) && static::isMissingCallback($script)) {
                    $changes[] = ['kind' => 'script', 'section' => 'scripts', 'name' => static::HOOK, 'from' => $script, 'to' => null];
                }
            }
        }

        $hasSamlOld = false;
        $samlSection = null;
        foreach (['require', 'require-dev'] as $section) {
            $packages = is_array($json[$section] ?? null) ? $json[$section] : [];
            foreach ($packages as $package => $constraint) {
                $package = strval($package);
                $constraint = is_scalar($constraint) ? strval($constraint) : '';
                if (in_array($package, static::REMOVED, true)) {
                    $changes[] = ['kind' => 'remove', 'section' => $section, 'name' => $package, 'from' => $constraint, 'to' => null];
                    $hasSamlOld = $hasSamlOld || $package === static::SAML_OLD;
                    continue;
                }
                if ($package === static::PHP_SAML) {
                    $samlSection = $section;
                    if (!static::allowsPhpSaml4($constraint)) {
                        $changes[] = ['kind' => 'require', 'section' => $section, 'name' => $package, 'from' => $constraint, 'to' => static::PHP_SAML_CONSTRAINT];
                    }
                }
            }
        }
        // the SAML of 7.3 (aacotroneo/laravel-saml2 brought onelogin/php-saml 3): php-saml 4.6 instead
        if ($hasSamlOld && is_null($samlSection)) {
            $changes[] = ['kind' => 'require', 'section' => 'require', 'name' => static::PHP_SAML, 'from' => '', 'to' => static::PHP_SAML_CONSTRAINT];
        }

        // "config": {"platform": {"php": "8.2.0"}} (the zip of exment.net for 7.3)
        $config = is_array($json['config'] ?? null) ? $json['config'] : [];
        $platform = is_array($config['platform'] ?? null) ? $config['platform'] : [];
        $php = $platform['php'] ?? null;
        if (is_string($php) && static::platformPhpTooOld($php)) {
            $changes[] = ['kind' => 'platform', 'section' => 'config', 'name' => 'platform.php', 'from' => $php, 'to' => static::PLATFORM_PHP];
        }

        return $changes;
    }

    /**
     * Whether the script is a callback ("Vendor\\Class::method") whose class or method is not there.
     * Commands ("@php artisan ...", "php -r ...") and other scripts are not.
     */
    public static function isMissingCallback(string $script): bool
    {
        $script = trim($script);
        if ($script === '' || str_contains($script, ' ') || str_starts_with($script, '@') || !str_contains($script, '::')) {
            return false;
        }
        [$class, $method] = explode('::', $script, 2);
        try {
            return !class_exists($class) || !method_exists($class, $method);
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Whether the constraint of onelogin/php-saml takes 4.6 or later, which uses robrichards/xmlseclibs
     * 4 ("^3.11", "~4.3.0": no; "^4.3", "^4.6", "*": yes;
     * one that cannot be read: yes, it is left as it is).
     */
    public static function allowsPhpSaml4(string $constraint): bool
    {
        try {
            $parser = new VersionParser();
            return Intervals::haveIntersections($parser->parseConstraints($constraint), $parser->parseConstraints('>=4.6.0'));
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Whether config.platform.php is older than 8.0 needs ("8.2.0", "8.2"); one that is not a
     * version is left as it is.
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
     * The composer.json with the changes (only the changed parts are touched); null when composer's
     * editor could not make one of them.
     *
     * @param array<int, array{kind: string, section: string, name: string, from: string, to: string|null}> $plan
     */
    public static function apply(string $contents, array $plan): ?string
    {
        $json = json_decode($contents, true);
        if (!is_array($json)) {
            return null;
        }
        $manipulator = new JsonManipulator($contents);

        $removedScripts = array_column(array_filter($plan, fn ($c) => $c['kind'] === 'script'), 'from');
        if (count($removedScripts) > 0) {
            $hook = $json['scripts'][static::HOOK] ?? [];
            $rest = array_values(array_filter((array) $hook, fn ($s) => !in_array($s, $removedScripts, true)));
            $ok = count($rest) === 0
                ? $manipulator->removeSubNode('scripts', static::HOOK)
                : $manipulator->addSubNode('scripts', static::HOOK, is_array($hook) ? $rest : $rest[0]);
            if (!$ok) {
                return null;
            }
        }

        foreach ($plan as $change) {
            $ok = match ($change['kind']) {
                'remove' => $manipulator->removeSubNode($change['section'], $change['name']),
                'require' => $manipulator->addLink($change['section'], $change['name'], strval($change['to'])),
                'platform' => $manipulator->addConfigSetting($change['name'], strval($change['to'])),
                default => true,
            };
            if (!$ok) {
                return null;
            }
        }

        $result = $manipulator->getContents();
        if (count($removedScripts) > 0) {
            $result = static::multiline($result, static::HOOK);
        }
        return is_array(json_decode($result, true)) ? $result : null;
    }

    /**
     * The list of scripts.{$key} written one item a line, as composer itself writes composer.json
     * (JsonFile's pretty print): composer's editor writes a list it sets on one line ["a", "b"].
     * The items are kept as the editor wrote them; the indent is the one of the file.
     */
    public static function multiline(string $contents, string $key): string
    {
        $string = '"(?:[^"\\\\]|\\\\.)*"';
        $pattern = '/^([ \t]*)("' . preg_quote($key, '/') . '"\s*:\s*)\[[ \t]*(' . $string . '(?:[ \t]*,[ \t]*' . $string . ')*)[ \t]*\]/mu';
        if (preg_match('/^([ \t]+)"/mu', $contents, $m) !== 1) {
            return $contents;
        }
        $indent = $m[1];
        $newline = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        $result = preg_replace_callback($pattern, function ($m) use ($indent, $newline, $string) {
            preg_match_all('/' . $string . '/u', $m[3], $items);
            $inner = $newline . $m[1] . $indent;
            return $m[1] . $m[2] . '[' . $inner . implode(',' . $inner, $items[0]) . $newline . $m[1] . ']';
        }, $contents, 1);
        return is_string($result) ? $result : $contents;
    }

    /**
     * One line about a change.
     *
     * @param array{kind: string, section: string, name: string, from: string, to: string|null} $change
     */
    public static function describe(array $change): string
    {
        return match ($change['kind']) {
            'script' => "composer.json: scripts.{$change['name']} \"{$change['from']}\" taken out (its class or method is not there; composer showed an error for it on each package it took out)",
            'remove' => "composer.json: {$change['section']} {$change['name']} taken out (Exment 8.0 does not use it)",
            'require' => "composer.json: {$change['section']} {$change['name']} " . ($change['from'] === '' ? '' : "{$change['from']} -> ") . strval($change['to']) . ' (Exment 8.0 uses php-saml 4.6)',
            'platform' => "composer.json: config.platform.php {$change['from']} -> {$change['to']} (Exment 8.0 needs PHP 8.3)",
            default => "composer.json: {$change['name']}",
        };
    }

    /**
     * Check the composer.json of the site and change it when it is not ready (see the class).
     * Never throws: what could not be done is told.
     *
     * @return array<int, array{0: string, 1: string}> the lines to show: [info|warn, text]
     */
    public static function run(): array
    {
        try {
            $path = static::path();
            if (is_null($path) || !is_file($path)) {
                return [];
            }
            $contents = is_readable($path) ? @file_get_contents($path) : false;
            $json = is_string($contents) ? json_decode($contents, true) : null;
            if (!is_string($contents) || !is_array($json)) {
                return [['warn', "composer.json: $path could not be read as JSON; it was not checked"]];
            }

            $plan = static::plan($json);
            if (count($plan) === 0) {
                return [];
            }

            $lines = [];
            $new = static::apply($contents, $plan);
            if (is_null($new) || !is_writable($path)) {
                $lines[] = ['warn', "composer.json: $path could not be changed; change it by hand:"];
                foreach ($plan as $change) {
                    $lines[] = ['warn', '  ' . static::describe($change)];
                }
                return $lines;
            }

            $backup = $path . '.before-8.0-' . date('YmdHis');
            if (!@copy($path, $backup)) {
                $lines[] = ['warn', "composer.json: a copy of $path could not be made ($backup); it was not changed. Change it by hand:"];
                foreach ($plan as $change) {
                    $lines[] = ['warn', '  ' . static::describe($change)];
                }
                return $lines;
            }
            if (@file_put_contents($path, $new) === false) {
                return [['warn', "composer.json: $path could not be written; it was not changed (the copy: $backup)"]];
            }

            foreach ($plan as $change) {
                $lines[] = ['info', static::describe($change)];
            }
            $lines[] = ['info', "composer.json: written (the copy before: $backup)"];
            if (count(array_filter($plan, fn ($c) => $c['kind'] !== 'script')) > 0) {
                $lines[] = ['info', 'composer.json: the packages change at the next "composer update -W"; Exment 8.0 runs without it.'];
            }
            return $lines;
        } catch (\Throwable $e) {
            return [['warn', 'composer.json: not checked: ' . $e->getMessage()]];
        }
    }
}
