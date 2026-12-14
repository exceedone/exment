<?php

namespace Exceedone\Exment\Services\AiService;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The connection to the AI service of exments.com (ISS03119): {host}/api/..., the token of the site
 * as a Bearer token, JSON, timeouts. An answer that is not a result throws AiServiceException with
 * the code of the service (invalid_token, no_subscription, feature_not_in_plan, site_inactive,
 * insufficient_credits, rate_limited with Retry-After, expired), or unreachable (no answer, 5xx).
 *
 * - site(): GET /api/ai/site (the site, its plan and its credits), kept 5 minutes
 * - request($id): GET /api/ai/requests/{id} (the state of a request, for the polling)
 */
class AiServiceClient
{
    public const SITE_CACHE_PREFIX = 'exment_ai_service_site:';
    public const SITE_CACHE_SECONDS = 300;

    public function __construct(protected ?string $host = null, protected ?string $key = null)
    {
    }

    public static function make(): self
    {
        return new self(AiService::host(), AiService::key());
    }

    protected function host(): string
    {
        return $this->host ?? AiService::host();
    }

    protected function key(): ?string
    {
        return $this->key ?? AiService::key();
    }

    protected function http(bool $json = true): PendingRequest
    {
        $key = strval($this->key());
        $http = Http::withToken($key)->acceptJson();
        // a multipart body has its own Content-Type (with its boundary): not the one of JSON
        $http = $json ? $http->asJson() : $http->asMultipart();
        return $http
            ->timeout(max(1, intval(config('exment.ai_service.timeout', 30))))
            ->connectTimeout(max(1, intval(config('exment.ai_service.connect_timeout', 10))))
            ->withoutRedirecting();
    }

    /**
     * @throws AiServiceException not configured
     */
    protected function url(string $path): string
    {
        $host = $this->host();
        if ($host === '' || is_null(AiService::normalizeHost($host)) || is_nullorempty($this->key())) {
            throw new AiServiceException(AiServiceException::NOT_CONFIGURED);
        }
        return rtrim($host, '/') . '/api/' . ltrim($path, '/');
    }

    /**
     * GET {host}/api/{path}
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     * @throws AiServiceException
     */
    public function get(string $path, array $query = [], bool $request = false): array
    {
        $url = $this->url($path);
        try {
            $response = $this->http()->get($url, $query);
        } catch (\Throwable $e) {
            throw new AiServiceException(AiServiceException::UNREACHABLE, 0, null, get_class($e));
        }
        return static::decode($response, $request);
    }

    /**
     * POST {host}/api/{path} (JSON)
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $headers as X-Idempotency-Key
     * @return array<string, mixed>
     * @throws AiServiceException
     */
    public function post(string $path, array $body, array $headers = []): array
    {
        $url = $this->url($path);
        try {
            $response = $this->http()->withHeaders($headers)->post($url, $body);
        } catch (\Throwable $e) {
            throw new AiServiceException(AiServiceException::UNREACHABLE, 0, null, get_class($e));
        }
        return static::decode($response, false);
    }

    /**
     * POST {host}/api/{path} (multipart: the fields as parts, and the files)
     *
     * @param array<string, string> $fields
     * @param array<int, array{name: string, contents: string, filename: string}> $files
     * @param array<string, string> $headers
     * @return array<string, mixed>
     * @throws AiServiceException
     */
    public function postMultipart(string $path, array $fields, array $files, array $headers = []): array
    {
        $url = $this->url($path);
        try {
            $http = $this->http(false)->withHeaders($headers);
            foreach ($files as $file) {
                $http = $http->attach($file['name'], $file['contents'], $file['filename']);
            }
            $response = $http->post($url, $fields);
        } catch (\Throwable $e) {
            throw new AiServiceException(AiServiceException::UNREACHABLE, 0, null, get_class($e));
        }
        return static::decode($response, false);
    }

    /**
     * The body of a result, or the exception of an error.
     *
     * @return array<string, mixed>
     * @throws AiServiceException
     */
    public static function decode(Response $response, bool $request = false): array
    {
        $status = $response->status();
        $json = json_decode($response->body(), true);
        $json = is_array($json) ? $json : null;
        if ($status >= 200 && $status < 300) {
            if (is_null($json)) {
                throw new AiServiceException(AiServiceException::BAD_RESPONSE, $status);
            }
            return $json;
        }
        $error = $json['error'] ?? null;
        $code = AiServiceException::codeOf($status, $json['error_code'] ?? null, $request, $error);
        $retryAfter = $code === AiServiceException::RATE_LIMITED ? static::retryAfter($response->header('Retry-After')) : null;
        $message = $json['message'] ?? (is_array($error) ? ($error['message'] ?? null) : null);
        $message = is_string($message) ? mb_substr(strval($message), 0, 500) : '';
        $buyUrl = static::safeUrl($json['buy_url'] ?? (is_array($error) ? ($error['buy_url'] ?? null) : null));
        throw new AiServiceException($code, $status, $retryAfter, $message, $buyUrl);
    }

    /**
     * The seconds of Retry-After (seconds, or an HTTP date); null when not given.
     */
    public static function retryAfter(?string $value): ?int
    {
        $value = trim(strval($value));
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return min(3600, intval($value));
        }
        $time = strtotime($value);
        if ($time === false) {
            return null;
        }
        return max(0, min(3600, $time - \Carbon\Carbon::now()->getTimestamp()));
    }

    /**
     * An https URL given by the service (the page to buy credits), else null: shown as a link.
     */
    public static function safeUrl(mixed $url): ?string
    {
        if (!is_string($url) || preg_match('#\Ahttps://[^\s"\'<>]+\z#i', $url) !== 1) {
            return null;
        }
        return $url;
    }

    // ---------------------------------------------------------------- the site

    protected function siteCacheKey(): string
    {
        return static::SITE_CACHE_PREFIX . hash('sha256', $this->host() . "\n" . strval($this->key()));
    }

    /**
     * GET /api/ai/site: the site, its subscription, its features, its credits and its token, kept
     * 5 minutes ($fresh: asked again now, as the connection test).
     *
     * @return array<string, mixed>
     * @throws AiServiceException
     */
    public function site(bool $fresh = false): array
    {
        $cacheKey = $this->siteCacheKey();
        if (!$fresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }
        $site = static::normalizeSite($this->get('ai/site'));
        // kept beyond the cache: a site the service calls back (push) cannot wait for results in 8.0
        AiService::rememberSiteCallback(strval(array_get($site, 'site.callback')));
        Cache::put($cacheKey, $site, static::SITE_CACHE_SECONDS);
        return $site;
    }

    /**
     * The site kept from the last time (null: not asked in the last 5 minutes); nothing is sent.
     *
     * @return array<string, mixed>|null
     */
    public function cachedSite(): ?array
    {
        if (is_nullorempty($this->key())) {
            return null;
        }
        $cached = Cache::get($this->siteCacheKey());
        return is_array($cached) ? $cached : null;
    }

    /**
     * Forget the site kept (the key or the host changed).
     */
    public static function forgetSite(): void
    {
        try {
            Cache::forget((new self())->siteCacheKey());
            AiService::rememberSiteCallback(null);
        } catch (\Throwable $e) {
            // nothing kept
        }
    }

    /**
     * The answer of GET /api/ai/site with the values the page shows (and only those).
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function normalizeSite(array $body): array
    {
        $string = fn ($value) => is_scalar($value) ? mb_substr(strval($value), 0, 200) : '';
        $site = (array)($body['site'] ?? []);
        $subscription = (array)($body['subscription'] ?? []);
        $credits = (array)($body['credits'] ?? []);
        $token = (array)($body['token'] ?? []);
        $features = [];
        foreach ((array)($body['features'] ?? []) as $name => $on) {
            if (is_string($name) && preg_match('/\A[a-z0-9_]{1,50}\z/', $name) === 1) {
                $features[$name] = boolval($on);
            }
        }
        $available = is_numeric($credits['available'] ?? null) ? intval($credits['available']) : null;
        return [
            'site' => [
                'uuid' => $string($site['uuid'] ?? ''),
                'name' => $string($site['name'] ?? ''),
                'kind' => $string($site['kind'] ?? ''),
                'callback' => $string($site['callback'] ?? ''),
            ],
            'subscription' => [
                'active' => boolval($subscription['active'] ?? false),
                'plan' => $string($subscription['plan'] ?? ''),
                'period_end' => $string($subscription['period_end'] ?? ''),
            ],
            'features' => $features,
            'credits' => [
                'available' => $available,
                'low' => boolval($credits['low'] ?? false) || (!is_null($available) && $available < AiService::LOW_CREDITS),
                'buy_url' => static::safeUrl($credits['buy_url'] ?? null),
            ],
            'token' => [
                'name' => $string($token['name'] ?? ''),
                'expires_at' => $string($token['expires_at'] ?? ''),
                'last4' => $string($token['last4'] ?? ''),
            ],
        ];
    }

    // ---------------------------------------------------------------- the requests

    /**
     * GET /api/ai/requests/{id}: the state of a request (pending, processing, completed, failed).
     *
     * @return array<string, mixed>
     * @throws AiServiceException
     */
    public function request(string $requestId): array
    {
        return $this->get('ai/requests/' . rawurlencode($requestId), [], true);
    }
}
