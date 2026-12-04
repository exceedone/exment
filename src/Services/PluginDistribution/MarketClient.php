<?php

namespace Exceedone\Exment\Services\PluginDistribution;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The plugin market of Exment (ISS00420): the free plugins of the place of MarketSource.
 *
 * - The list and the records are read at most once a day (CACHE_SECONDS), or when an
 *   administrator asks for it (refresh); every record is checked with ReleaseVerifier, and one
 *   that is not signed by a trusted key is not offered (it is kept in "unusable" with its reason).
 * - Only the releases that fit the versions of Exment and PHP of this site are offered.
 * - A zip is downloaded to a temporary file and checked (size, sha256, config.json, signature)
 *   before anything uses it. Installing it is the caller's (as for the bundled plugins).
 * - Nothing is sent but the request: no site id, no domain (the free plugins need none). The
 *   User-Agent says "Exment" and its version.
 * - Only HTTPS to the hosts of MarketSource, no redirect, a short time out, a limit of size.
 */
class MarketClient
{
    /** The feature of the market (Features): off until a system administrator turns it on. */
    public const FEATURE = 'plugin_market';

    /** Read again at most once a day (an administrator can ask now). */
    public const CACHE_SECONDS = 86400;

    public const CACHE_KEY = 'exment_plugin_market';

    public const TIMEOUT_SECONDS = 10;

    /** The limits of size: the list, a record, a zip. */
    public const MAX_LIST_BYTES = 1048576;
    public const MAX_RECORD_BYTES = 65536;
    public const MAX_ZIP_BYTES = 52428800;

    /** The most records read from a list. */
    public const MAX_RECORDS = 300;

    /**
     * The releases of the market, read from the place or from the cache.
     *
     * @return array{releases: array<int, array<string, mixed>>, advisories: array<int, array<string, mixed>>, unusable: array<string, string>, checked_at: int, error: string|null}
     */
    public static function releases(bool $refresh = false): array
    {
        if ($refresh) {
            Cache::forget(static::CACHE_KEY);
        }
        $cached = Cache::get(static::CACHE_KEY);
        if (is_array($cached) && is_array($cached['releases'] ?? null) && is_array($cached['unusable'] ?? null)) {
            return [
                'releases' => array_values($cached['releases']),
                'advisories' => array_values(is_array($cached['advisories'] ?? null) ? $cached['advisories'] : []),
                'unusable' => array_map('strval', $cached['unusable']),
                'checked_at' => intval($cached['checked_at'] ?? 0),
                'error' => isset($cached['error']) ? strval($cached['error']) : null,
            ];
        }
        $result = static::read();
        // a failure is kept for an hour only, to try again soon
        Cache::put(static::CACHE_KEY, $result, is_null($result['error']) ? static::CACHE_SECONDS : 3600);
        return $result;
    }

    public static function forget(): void
    {
        Cache::forget(static::CACHE_KEY);
    }

    /**
     * The plugins offered: by uuid, the releases that fit this site, the newest first.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function available(bool $refresh = false, ?string $exmentVersion = null): array
    {
        $plugins = [];
        $market = static::releases($refresh);
        foreach ($market['releases'] as $record) {
            if (!ReleaseVerifier::fits($record, $exmentVersion)) {
                continue;
            }
            // a version taken back, or with a hole in its safety, is not offered (PR 4)
            if (count(static::advisoriesOf(strval($record['uuid']), strval($record['version']), $market['advisories'])) > 0) {
                continue;
            }
            $plugins[strval($record['uuid'])][] = $record;
        }
        foreach ($plugins as &$records) {
            usort($records, function ($a, $b) {
                return version_compare(strval($b['version']), strval($a['version']));
            });
        }
        unset($records);
        ksort($plugins);
        return $plugins;
    }

    /**
     * The newest release of a plugin that fits this site, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function latest(string $uuid, ?string $exmentVersion = null): ?array
    {
        return static::available(false, $exmentVersion)[strtolower($uuid)][0] ?? null;
    }

    /**
     * The advisories (signed, AdvisoryVerifier) about a version of a plugin.
     *
     * @param array<int, array<string, mixed>>|null $advisories null: those of the market
     * @return array<int, array<string, mixed>>
     */
    public static function advisoriesOf(string $uuid, string $version, ?array $advisories = null): array
    {
        $found = [];
        foreach ($advisories ?? static::releases()['advisories'] as $advisory) {
            if (AdvisoryVerifier::covers($advisory, $uuid, $version)) {
                $found[] = $advisory;
            }
        }
        return $found;
    }

    /**
     * The installed plugins whose version an advisory is about (told to the system
     * administrators, PR 4). Nothing while the feature is off.
     *
     * @return array<int, array{uuid: string, name: string, installed: string, advisory: array<string, mixed>}>
     */
    public static function affected(): array
    {
        if (!\Exceedone\Exment\Services\Features::enabled(static::FEATURE)) {
            return [];
        }
        $affected = [];
        foreach (static::releases()['advisories'] as $advisory) {
            $plugin = BundledPlugins::installed(strval($advisory['uuid']));
            if (isset($plugin) && AdvisoryVerifier::covers($advisory, strval($advisory['uuid']), strval($plugin->version))) {
                $affected[] = ['uuid' => strval($advisory['uuid']), 'name' => strval($plugin->plugin_view_name), 'installed' => strval($plugin->version), 'advisory' => $advisory];
            }
        }
        return $affected;
    }

    /**
     * The installed plugins with a newer version in the market that fits this site (ISS00420
     * PR 3): told to the system administrators once a version (AdminNotices). Read from the
     * market at most once a day (the cache), only while the feature is on.
     *
     * @return array<int, array{uuid: string, name: string, version: string, installed: string, security: bool}>
     */
    public static function updates(): array
    {
        if (!\Exceedone\Exment\Services\Features::enabled(static::FEATURE)) {
            return [];
        }
        $updates = [];
        foreach (static::available() as $uuid => $records) {
            $plugin = BundledPlugins::installed(strval($uuid));
            if (!isset($plugin) || version_compare(strval($records[0]['version']), strval($plugin->version)) <= 0) {
                continue;
            }
            $updates[] = [
                'uuid' => strval($uuid),
                'name' => strval($plugin->plugin_view_name),
                'version' => strval($records[0]['version']),
                'installed' => strval($plugin->version),
                'security' => boolval($records[0]['security'] ?? false),
            ];
        }
        return $updates;
    }

    /**
     * Download the zip of a release and check it. The path of a temporary file, which the caller
     * deletes; nothing is left when the check fails.
     *
     * @param array<string, mixed> $record
     * @throws ReleaseException
     */
    public static function download(array $record, ?string $exmentVersion = null): string
    {
        ReleaseVerifier::verifyRecord($record);
        if (intval($record['size']) > static::MAX_ZIP_BYTES) {
            throw new ReleaseException('zip');
        }
        $url = MarketSource::fileUrl(strval($record['name']) . '-' . strval($record['version']) . '.zip');
        if (is_null($url)) {
            throw new ReleaseException('field', 'name');
        }
        $path = tempnam(sys_get_temp_dir(), 'exment-market-');
        if ($path === false) {
            throw new ReleaseException('market', 'temp');
        }
        try {
            file_put_contents($path, static::get($url, static::MAX_ZIP_BYTES));
            ReleaseVerifier::verify($record, $path, $exmentVersion);
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e instanceof ReleaseException ? $e : new ReleaseException('market', 'zip');
        }
        return $path;
    }

    /**
     * Read the list and every record of it, and check them.
     *
     * @return array{releases: array<int, array<string, mixed>>, advisories: array<int, array<string, mixed>>, unusable: array<string, string>, checked_at: int, error: string|null}
     */
    protected static function read(): array
    {
        $result = ['releases' => [], 'advisories' => [], 'unusable' => [], 'checked_at' => time(), 'error' => null];
        try {
            $list = json_decode(static::get(MarketSource::listUrl(), static::MAX_LIST_BYTES), true);
        } catch (ReleaseException $e) {
            $result['error'] = $e->getMessage();
            return $result;
        }
        $result['advisories'] = static::readAdvisories($result['unusable']);
        $names = array_slice(MarketSource::recordNames($list), 0, static::MAX_RECORDS);
        foreach ($names as $name) {
            try {
                $url = MarketSource::fileUrl($name);
                if (is_null($url)) {
                    continue;
                }
                $record = json_decode(static::get($url, static::MAX_RECORD_BYTES), true);
                if (!is_array($record)) {
                    throw new ReleaseException('format');
                }
                ReleaseVerifier::verifyRecord($record);
                // the record is the one of its file
                if ($name !== strval($record['name']) . '-' . strval($record['version']) . '.json') {
                    throw new ReleaseException('field', 'name');
                }
                $result['releases'][] = $record;
            } catch (ReleaseException $e) {
                $result['unusable'][$name] = $e->reason();
            }
        }
        return $result;
    }

    /**
     * Read the advisories and check them (a place without advisories: none).
     *
     * @param array<string, string> $unusable the advisories that could not be checked, added
     * @return array<int, array<string, mixed>>
     */
    protected static function readAdvisories(array &$unusable): array
    {
        try {
            $list = json_decode(static::get(MarketSource::advisoryListUrl(), static::MAX_LIST_BYTES), true);
        } catch (ReleaseException $e) {
            // no advisory yet (the folder is not there): nothing taken back
            return [];
        }
        $advisories = [];
        foreach (array_slice(MarketSource::advisoryNames($list), 0, static::MAX_RECORDS) as $name) {
            try {
                $url = MarketSource::advisoryFileUrl($name);
                $advisory = is_null($url) ? null : json_decode(static::get($url, static::MAX_RECORD_BYTES), true);
                if (!is_array($advisory)) {
                    throw new ReleaseException('format');
                }
                AdvisoryVerifier::verify($advisory);
                if ($name !== strval($advisory['id']) . '.json') {
                    throw new ReleaseException('field', 'id');
                }
                $advisories[] = $advisory;
            } catch (ReleaseException $e) {
                $unusable[$name] = $e->reason();
            }
        }
        return $advisories;
    }

    /**
     * GET a URL of the market: HTTPS to a host of MarketSource, no redirect, at most $maxBytes.
     *
     * @throws ReleaseException
     */
    protected static function get(string $url, int $maxBytes): string
    {
        if (!MarketSource::allowedUrl($url)) {
            throw new ReleaseException('market', 'host');
        }
        try {
            $response = Http::timeout(static::TIMEOUT_SECONDS)
                ->withOptions(['allow_redirects' => false])
                ->withHeaders(['User-Agent' => 'Exment/' . strval(ReleaseVerifier::exmentVersion() ?? 'unknown')])
                ->get($url);
        } catch (\Throwable $e) {
            throw new ReleaseException('market', 'connection');
        }
        if ($response->status() !== 200) {
            throw new ReleaseException('market', 'HTTP ' . $response->status());
        }
        $body = $response->body();
        if (strlen($body) > $maxBytes) {
            throw new ReleaseException('market', 'size');
        }
        return $body;
    }
}
