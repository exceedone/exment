<?php

namespace Exceedone\Exment\Services\Meili;

/**
 * The rules of the connection to Meilisearch set on the settings page (ISS03032): the address
 * (https for a server on the internet, such as Meilisearch Cloud), and a name of the index of this
 * site only, for a server several sites share.
 */
class MeiliConnection
{
    /** The name of the index when nothing else is set (config/meilisearch.php). */
    public const DEFAULT_INDEX = 'exment_global';

    /**
     * The names never on the internet: of the local network (RFC 6762, 8375 and the common ones),
     * and the names kept for tests (RFC 6761).
     */
    protected const LOCAL_SUFFIXES = ['.localhost', '.local', '.internal', '.lan', '.home.arpa', '.localdomain', '.test', '.invalid'];

    /** @var \Closure|null for the tests: fn (string $host) => array<int, string> (the addresses of a name) */
    public static $resolver = null;

    /**
     * Whether an address of Meilisearch may be saved: https, or http to this server or the local
     * network only. The key goes with every call, and in plain http over the internet anyone on
     * the way could read it.
     */
    public static function addressAllowed(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower(strval($parts['scheme'] ?? ''));
        $host = strval($parts['host'] ?? '');
        if ($host === '' || !in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        if ($scheme === 'https') {
            return true;
        }
        return static::isLocalHost($host);
    }

    /**
     * Whether a host is this server or on the local network: a loopback, private or link-local
     * address, a name without a dot (a service of docker compose), a name of the local network,
     * or a name all of whose addresses are such.
     */
    public static function isLocalHost(string $host): bool
    {
        $host = strtolower(trim($host, "[] \t"));
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return static::isLocalIp($host);
        }
        if ($host === 'localhost' || strpos($host, '.') === false) {
            return true;
        }
        foreach (static::LOCAL_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }
        $ips = static::resolve($host);
        if (count($ips) === 0) {
            return false;
        }
        foreach ($ips as $ip) {
            if (!static::isLocalIp($ip)) {
                return false;
            }
        }
        return true;
    }

    /** A loopback, private, link-local or other reserved address (not on the internet). */
    protected static function isLocalIp(string $ip): bool
    {
        if ($ip === '::1' || str_starts_with($ip, 'fe80:')) {
            return true;
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** @return array<int, string> */
    protected static function resolve(string $host): array
    {
        if (static::$resolver instanceof \Closure) {
            return (static::$resolver)($host);
        }
        $ips = @gethostbynamel($host);
        return is_array($ips) ? $ips : [];
    }

    /**
     * A name of the index of this site only ("exment_" and 12 characters of the fingerprint of the
     * installation; never the secret itself): two sites on one Meilisearch (Meilisearch Cloud, a
     * server of a company) do not meet in one index.
     */
    public static function siteIndexName(): string
    {
        return 'exment_' . substr(MeiliIndexOwnership::fingerprint(), 0, 12);
    }

    /**
     * The name of the index of the folders and files of the file server of this site only: the
     * name of the site and "_files" (Services\FileServer\FileSearchIndex decides when it is used).
     */
    public static function siteFileIndexName(): string
    {
        return static::siteIndexName() . '_files';
    }

    /**
     * The name of the index to save: empty, or the default name while the address changes to a
     * server on the internet, becomes the name of this site.
     */
    public static function indexToSave(string $index, string $newHost, string $oldHost): string
    {
        $index = trim($index);
        if ($index === '') {
            return static::siteIndexName();
        }
        $newHost = trim($newHost);
        if ($index === static::DEFAULT_INDEX && $newHost !== '' && $newHost !== trim($oldHost)) {
            $host = strval(parse_url($newHost, PHP_URL_HOST) ?: '');
            if ($host !== '' && !static::isLocalHost($host)) {
                return static::siteIndexName();
            }
        }
        return $index;
    }
}
