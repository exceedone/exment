<?php

namespace Exceedone\Exment\Services\PluginDistribution;

/**
 * Where the plugin market of Exment reads the free plugins (ISS00420): only the places written
 * here. A place cannot be added from the settings or .env (as the keys of ReleaseVerifier): a
 * changed place could hand out anything, so a change is a new version of Exment.
 *
 * ACTIVE chooses the one in use. First the public repository of the releases on GitHub
 * (exceedone/exment-plugins-release: releases/<name>-<version>.zip and .json); when exments.com
 * has its API for everyone (/api/v2, ISS00421), ACTIVE changes to it in one place.
 *
 * Whatever the place, a release is used only when its record is signed by a trusted key
 * (ReleaseVerifier): the place is not trusted for the content.
 */
class MarketSource
{
    public const GITHUB = 'github';
    public const EXMENTS = 'exments';

    /** The place in use. */
    public const ACTIVE = self::GITHUB;

    /**
     * The places known.
     *
     * @var array<string, array<string, string>>
     */
    public const SOURCES = [
        self::GITHUB => [
            'list' => 'https://api.github.com/repos/exceedone/exment-plugins-release/contents/releases?ref=main',
            'file' => 'https://raw.githubusercontent.com/exceedone/exment-plugins-release/main/releases/',
            'advisory_list' => 'https://api.github.com/repos/exceedone/exment-plugins-release/contents/advisories?ref=main',
            'advisory_file' => 'https://raw.githubusercontent.com/exceedone/exment-plugins-release/main/advisories/',
        ],
        // /api/v2 of ISS00421 (not there yet): the catalog, then a record and a zip by name
        self::EXMENTS => [
            'list' => 'https://exments.com/api/v2/catalog',
            'file' => 'https://exments.com/api/v2/releases/',
            'advisory_list' => 'https://exments.com/api/v2/advisories',
            'advisory_file' => 'https://exments.com/api/v2/advisories/',
        ],
    ];

    /** The hosts a request of the market may go to (no redirect to another). */
    public const HOSTS = ['api.github.com', 'raw.githubusercontent.com', 'exments.com'];

    /** The name of the files of a release: <name>-<version>.json / .zip */
    public const FILE_PATTERN = '/\A([A-Za-z][A-Za-z0-9_]{0,63})-(\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]{1,40})?)\.(json|zip)\z/';

    public static function listUrl(?string $source = null): string
    {
        return static::SOURCES[$source ?? static::ACTIVE]['list'];
    }

    /**
     * The URL of a file of a release, or null when the name is not one.
     */
    public static function fileUrl(string $fileName, ?string $source = null): ?string
    {
        if (preg_match(static::FILE_PATTERN, $fileName) !== 1) {
            return null;
        }
        return static::SOURCES[$source ?? static::ACTIVE]['file'] . rawurlencode($fileName);
    }

    /**
     * The names of the records in an answer of the list: a list of GitHub (objects with "name"),
     * or a catalog of exments.com ({"releases": [{"file": ...}]}).
     *
     * @param mixed $answer
     * @return array<int, string>
     */
    public static function recordNames($answer, ?string $source = null): array
    {
        $names = [];
        $items = ($source ?? static::ACTIVE) === static::GITHUB ? $answer : ($answer['releases'] ?? []);
        foreach (is_array($items) ? $items : [] as $item) {
            $name = is_array($item) ? strval($item['name'] ?? $item['file'] ?? '') : '';
            if (preg_match(static::FILE_PATTERN, $name, $m) === 1 && $m[3] === 'json') {
                $names[] = $name;
            }
        }
        sort($names, SORT_STRING);
        return array_values(array_unique($names));
    }

    /** The name of the file of an advisory (AdvisoryVerifier): EXA-<year>-<n>.json */
    public const ADVISORY_PATTERN = '/\AEXA-\d{4}-\d{1,6}\.json\z/';

    public static function advisoryListUrl(?string $source = null): string
    {
        return static::SOURCES[$source ?? static::ACTIVE]['advisory_list'];
    }

    public static function advisoryFileUrl(string $fileName, ?string $source = null): ?string
    {
        if (preg_match(static::ADVISORY_PATTERN, $fileName) !== 1) {
            return null;
        }
        return static::SOURCES[$source ?? static::ACTIVE]['advisory_file'] . rawurlencode($fileName);
    }

    /**
     * The names of the advisories in an answer of their list (as recordNames()).
     *
     * @param mixed $answer
     * @return array<int, string>
     */
    public static function advisoryNames($answer, ?string $source = null): array
    {
        $names = [];
        $items = ($source ?? static::ACTIVE) === static::GITHUB ? $answer : ($answer['advisories'] ?? []);
        foreach (is_array($items) ? $items : [] as $item) {
            $name = is_array($item) ? strval($item['name'] ?? $item['file'] ?? '') : '';
            if (preg_match(static::ADVISORY_PATTERN, $name) === 1) {
                $names[] = $name;
            }
        }
        sort($names, SORT_STRING);
        return array_values(array_unique($names));
    }

    public static function allowedUrl(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && in_array(strtolower(strval($parts['host'] ?? '')), static::HOSTS, true)
            && !isset($parts['user']) && !isset($parts['port']);
    }
}
