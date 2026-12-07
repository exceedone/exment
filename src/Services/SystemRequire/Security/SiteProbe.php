<?php

namespace Exceedone\Exment\Services\SystemRequire\Security;

use Illuminate\Support\Facades\Http;

/**
 * Asks the site itself for a page, as a visitor would (the security check). A site
 * that cannot reach its own address (a container, a firewall) answers null: the item
 * is then "could not check", never "OK".
 */
class SiteProbe
{
    /** @var array<string, array{status: int, headers: array<string, string>}|null> */
    protected static $cache = [];

    /** Seconds to connect, and for the whole answer (a site that cannot reach itself waits this long). */
    public const CONNECT_SECONDS = 2;
    public const TIMEOUT_SECONDS = 3;

    /** How long "the site does not reach itself" is remembered (the other probes, the other pages). */
    public const UNREACHABLE_SECONDS = 600;

    /** @var bool|null the site did not answer in this process */
    protected static $unreachable = null;

    /**
     * The address of the site: EXMENT_SITE_PROBE_URL, else APP_URL. Null when neither is
     * set: the probes are then skipped ("could not check").
     */
    public static function base(): ?string
    {
        // EXMENT_SITE_PROBE_URL: where this server reaches the site when APP_URL is not reachable
        // from inside it (a container: http://web for docker-exment)
        $probe = strval(config('exment.site_probe_url'));
        if ($probe === '' && (static::noAddress() || static::otherAddress() !== null)) {
            return null;
        }
        $base = rtrim($probe ?: strval(config('app.url')), '/');
        return $base === '' ? null : $base;
    }

    /**
     * Whether the site has no address of its own to ask: APP_URL empty, or not in .env (Laravel
     * then says http://localhost, which is not the site), and no EXMENT_SITE_PROBE_URL. The items
     * that ask the site say so (security_check.no_app_url) instead of waiting for an answer.
     */
    public static function noAddress(): bool
    {
        if (strval(config('exment.site_probe_url')) !== '') {
            return false;
        }
        $url = strval(config('app.url'));
        if ($url === '') {
            return true;
        }
        if (rtrim($url, '/') !== 'http://localhost') {
            return false;
        }
        try {
            return strval(\Exceedone\Exment\Services\EnvService::getEnv('APP_URL')) === '';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The hosts of this computer: APP_URL there is the address of the first setup (exment.zip). */
    public const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

    /**
     * The host this site is opened at, when APP_URL is of this computer (localhost, 127.0.0.1:
     * the .env of the first setup) and the site is opened at another address; null otherwise. The
     * site is then not asked (localhost is not it), and the items say so (security_check.app_url_other).
     */
    public static function otherAddress(): ?string
    {
        if (strval(config('exment.site_probe_url')) !== '') {
            return null;
        }
        $appHost = strtolower(strval(parse_url(strval(config('app.url')), PHP_URL_HOST)));
        if (!in_array($appHost, static::LOCAL_HOSTS, true)) {
            return null;
        }
        // a command or a schedule: Laravel makes the request of APP_URL itself, so null
        try {
            $host = strtolower(strval(request()->getHost()));
        } catch (\Throwable $e) {
            return null;
        }
        if ($host === '' || in_array($host, static::LOCAL_HOSTS, true)) {
            return null;
        }
        return $host;
    }

    /** What the items say when the site could not be asked: the reason when it is known. */
    public static function notCheckedText(): string
    {
        if (static::noAddress()) {
            return exmtrans('security_check.no_app_url');
        }
        $host = static::otherAddress();
        if ($host !== null) {
            return exmtrans('security_check.app_url_other', ['app_url' => strval(config('app.url')), 'host' => $host]);
        }
        return exmtrans('security_check.not_checked');
    }

    /** The key of "the site does not reach itself" in the cache, of this site. */
    protected static function unreachableKey(): string
    {
        return 'exment_site_probe_unreachable:' . substr(hash('sha256', strval(config('app.key'))), 0, 16);
    }

    /**
     * @return array{status: int, headers: array<string, string>}|null
     */
    public static function get(string $path): ?array
    {
        $base = static::base();
        if (!isset($base)) {
            return null;
        }
        $url = $base . '/' . ltrim($path, '/');
        if (array_key_exists($url, static::$cache)) {
            return static::$cache[$url];
        }
        // the site did not answer a moment ago: the other probes do not wait again
        if (static::$unreachable ?? (static::$unreachable = boolval(\Cache::get(static::unreachableKey())))) {
            return static::$cache[$url] = null;
        }
        try {
            $response = Http::connectTimeout(static::CONNECT_SECONDS)->timeout(static::TIMEOUT_SECONDS)->withoutRedirecting()->get($url);
            $headers = array_change_key_case(array_map(function ($values) {
                return implode(', ', (array) $values);
            }, $response->headers()), CASE_LOWER);
            return static::$cache[$url] = ['status' => $response->status(), 'headers' => $headers];
        } catch (\Throwable $e) {
            // no answer (not reachable, or too slow): remembered for a while
            static::$unreachable = true;
            try {
                \Cache::put(static::unreachableKey(), true, static::UNREACHABLE_SECONDS);
            } catch (\Throwable $ignored) {
                // no cache: this process only
            }
            return static::$cache[$url] = null;
        }
    }

    /**
     * A path of the admin pages, with the prefix of this site (ADMIN_ROUTE_PREFIX; empty,
     * the default of a new site from 7.2.1: none), from the address of the site:
     * "admin/auth/login", or "auth/login" without a prefix.
     */
    public static function adminPath(string $path): string
    {
        $prefix = trim(strval(config('admin.route.prefix')), '/');
        $path = ltrim($path, '/');
        return $prefix === '' ? $path : $prefix . '/' . $path;
    }

    public static function clear(): void
    {
        static::$cache = [];
        static::$unreachable = null;
        try {
            \Cache::forget(static::unreachableKey());
        } catch (\Throwable $e) {
            // no cache
        }
    }
}
