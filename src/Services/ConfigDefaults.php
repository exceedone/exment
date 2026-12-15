<?php

namespace Exceedone\Exment\Services;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Arr;

/**
 * The settings of the package for a site that has its own config/exment.php.
 *
 * mergeConfigFrom() of Laravel merges the first level only: an array of settings that the site has
 * in its file (as 'ai_agent' => [...]) replaces the whole array of the package, and a key added to
 * that array by a later version is missing on the site - its env() is never read, so the line in
 * .env does nothing. fill() adds what is missing, below the first level too, and changes nothing
 * the site has set.
 *
 * The rule:
 * - a key the site does not have gets the value of the package
 * - a key the site has keeps its value, whatever it is (null, false, '' and [] too)
 * - when both values are arrays of settings (every key is a name), the same is done inside
 * - a list (keys 0, 1, 2...) is one value: the list of the site replaces the list of the package
 * - REPLACED: arrays with names as keys that are one value too (removing an entry means something)
 * - ENTRIES: arrays where an entry that is missing is added, and an entry the site has is one value
 *
 * It runs where the config is merged (ExmentServiceProvider::register()), so "php artisan
 * config:cache" writes the result; with a cached config nothing is merged or filled, as in Laravel.
 */
class ConfigDefaults
{
    /** The config files of the package (the key of the config => the file in config/). */
    public const FILES = [
        'exment' => 'exment.php',
        'meilisearch' => 'meilisearch.php',
    ];

    /**
     * Arrays with names as keys where the array of the site replaces the one of the package.
     * - mask_path_prefixes: removing an entry stops the masking of that url (there is no value for "off")
     * - the models of a provider: the list of the models to choose from, not settings
     */
    public const REPLACED = [
        'exment.operation_log.mask_path_prefixes',
        'exment.ai_agent.openai.models',
        'exment.ai_agent.gemini.models',
    ];

    /**
     * Arrays where an entry the site does not have is added, and an entry the site has is kept as it
     * is written (not filled inside).
     * - prices: a model without a price gets the one of the package; a price of the site is complete
     *   (a cache price left out is counted from the input price, AiProviders::prices())
     */
    public const ENTRIES = [
        'exment.ai_agent.prices',
    ];

    /** @var array<string, array<mixed>> the config files of the package, read once */
    protected static array $package = [];

    /**
     * Add the settings of the package that the config of the site does not have.
     */
    public static function fillConfig(Repository $config, string $key): void
    {
        $site = $config->get($key);
        $config->set($key, static::fill(is_array($site) ? $site : [], static::package($key), $key));
    }

    /**
     * The settings of the site with the ones of the package it does not have.
     *
     * @param array<mixed> $site the settings of the site
     * @param array<mixed> $package the settings of the package
     * @param string $path the place of these settings in the config ('exment', 'exment.ai_agent')
     * @return array<mixed>
     */
    public static function fill(array $site, array $package, string $path = 'exment'): array
    {
        $entries = in_array($path, static::ENTRIES, true);
        foreach ($package as $name => $default) {
            if (!array_key_exists($name, $site)) {
                $site[$name] = $default;
                continue;
            }
            $child = $path . '.' . $name;
            if ($entries || in_array($child, static::REPLACED, true)) {
                continue;
            }
            if (static::isSettings($site[$name]) && static::isSettings($default)) {
                $site[$name] = static::fill($site[$name], $default, $child);
            }
        }
        return $site;
    }

    /**
     * Whether a value is an array of settings: not empty, and every key is a name (a list, and an
     * array with a number among its keys, is one value).
     *
     * @param mixed $value
     */
    public static function isSettings($value): bool
    {
        if (!is_array($value) || count($value) === 0) {
            return false;
        }
        foreach (array_keys($value) as $name) {
            if (!is_string($name)) {
                return false;
            }
        }
        return true;
    }

    /**
     * A setting, and the value of the package when the config does not have it (null): for a setting
     * that must not be read as "not set" (a config cache made before the key existed, a config set
     * as a whole while running).
     *
     * @param string $key as 'exment.ai_agent.allow_private_base_url'
     * @return mixed
     */
    public static function value(string $key)
    {
        return config($key) ?? static::packageValue($key);
    }

    /**
     * The value of a setting in the config file of the package.
     *
     * @param string $key as 'exment.ai_agent.allow_private_base_url'
     * @return mixed
     */
    public static function packageValue(string $key)
    {
        $parts = explode('.', $key, 2);
        $package = static::package($parts[0]);
        return count($parts) < 2 ? $package : Arr::get($package, $parts[1]);
    }

    /**
     * The config file of the package.
     *
     * @return array<mixed>
     */
    public static function package(string $key): array
    {
        if (!isset(static::$package[$key])) {
            $file = static::FILES[$key] ?? null;
            $values = isset($file) ? require __DIR__ . '/../../config/' . $file : [];
            static::$package[$key] = is_array($values) ? $values : [];
        }
        return static::$package[$key];
    }

    /**
     * Read the config files of the package again (the tests).
     */
    public static function reset(): void
    {
        static::$package = [];
    }
}
