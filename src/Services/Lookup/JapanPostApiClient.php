<?php

namespace Exceedone\Exment\Services\Lookup;

use Exceedone\Exment\Model\System;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The "postal code and digital address API" of Japan Post (a registration of the organization
 * gives a client ID and a secret key, and the address of the server that calls it):
 *
 *   POST {api}/j/token          {"grant_type": "client_credentials", "client_id", "secret_key"}
 *                               -> {"token", "expires_in", ...}
 *   GET  {api}/searchcode/{code} a postal code (3 digits or more), a digital address (7 letters
 *                               and digits) or the postal code of an office -> {"addresses": [...]}
 *   POST {api}/addresszip       {"freeword", ...} an address -> {"addresses": [...]}
 *
 * The header X-Forwarded-For carries the address of the server registered (a setting). The token
 * is kept in the cache until a little before it ends. Only the server calls it: the secret is
 * never sent to a browser, nor written to a log. The answers are kept in the cache too
 * (config exment.lookup.cache_seconds).
 */
class JapanPostApiClient
{
    /**
     * @param array{client_id: string, secret_key: string, forwarded_for: string} $credentials
     */
    public function __construct(protected array $credentials)
    {
    }

    /**
     * The client of the settings, null while they are not set.
     */
    public static function fromSettings(): ?self
    {
        $credentials = [
            'client_id' => trim(strval(System::lookup_japanpost_client_id())),
            'secret_key' => trim(strval(System::lookup_japanpost_secret_key())),
            'forwarded_for' => trim(strval(System::lookup_japanpost_forwarded_for())),
        ];
        if ($credentials['client_id'] === '' || $credentials['secret_key'] === '') {
            return null;
        }
        return new self($credentials);
    }

    public static function apiUrl(): string
    {
        return rtrim(strval(config('exment.lookup.japanpost_api_url', 'https://api.da.pf.japanpost.jp/api/v2')), '/');
    }

    protected function tokenCacheKey(): string
    {
        return 'exment_lookup_japanpost_token:' . substr(hash('sha256', $this->credentials['client_id'] . "\n" . $this->credentials['secret_key']), 0, 24);
    }

    public function forgetToken(): void
    {
        Cache::forget($this->tokenCacheKey());
    }

    /**
     * @return array<string, string>
     */
    protected function headers(): array
    {
        $headers = ['Accept' => 'application/json'];
        if ($this->credentials['forwarded_for'] !== '') {
            $headers['X-Forwarded-For'] = $this->credentials['forwarded_for'];
        }
        return $headers;
    }

    protected function timeout(): int
    {
        return max(1, intval(config('exment.lookup.timeout', 8)));
    }

    /**
     * @throws LookupException
     */
    public function token(): string
    {
        $cached = Cache::get($this->tokenCacheKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        try {
            $response = Http::timeout($this->timeout())
                ->withOptions(['allow_redirects' => false])
                ->withHeaders($this->headers())
                ->asJson()
                ->post(static::apiUrl() . '/j/token', [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->credentials['client_id'],
                    'secret_key' => $this->credentials['secret_key'],
                ]);
        } catch (\Throwable $ex) {
            throw new LookupException('unreachable', 'Japan Post API', $ex);
        }
        if (in_array($response->status(), [400, 401, 403], true)) {
            throw new LookupException('rejected', static::errorCode($response));
        }
        $this->throwUnlessOk($response);
        $token = strval($response->json('token'));
        if ($token === '') {
            throw new LookupException('failed', 'no token');
        }
        $seconds = intval($response->json('expires_in') ?? 600);
        Cache::put($this->tokenCacheKey(), $token, max(30, $seconds - 30));
        return $token;
    }

    /**
     * The addresses of a postal code or a digital address.
     *
     * @return array<int, array<string, mixed>>
     * @throws LookupException
     */
    public function searchCode(string $code): array
    {
        return $this->cached('code:' . $code, function () use ($code) {
            $response = $this->send(function (string $token) use ($code) {
                return Http::timeout($this->timeout())
                    ->withOptions(['allow_redirects' => false])
                    ->withHeaders($this->headers())
                    ->withToken($token)
                    ->get(static::apiUrl() . '/searchcode/' . rawurlencode($code), ['limit' => 100]);
            });
            if ($response->status() === 404) {
                return [];
            }
            $this->throwUnlessOk($response);
            return static::items($response);
        });
    }

    /**
     * The postal codes of an address typed in part.
     *
     * @return array<int, array<string, mixed>>
     * @throws LookupException
     */
    public function searchAddress(string $address): array
    {
        return $this->cached('address:' . $address, function () use ($address) {
            $response = $this->send(function (string $token) use ($address) {
                return Http::timeout($this->timeout())
                    ->withOptions(['allow_redirects' => false])
                    ->withHeaders($this->headers())
                    ->withToken($token)
                    ->asJson()
                    ->post(static::apiUrl() . '/addresszip', ['freeword' => $address, 'limit' => PostalSearch::MAX_RESULTS]);
            });
            if ($response->status() === 404) {
                return [];
            }
            $this->throwUnlessOk($response);
            return static::items($response);
        });
    }

    /**
     * A request with the token; once more with a new token when it was refused.
     *
     * @param \Closure(string): Response $request
     * @throws LookupException
     */
    protected function send(\Closure $request): Response
    {
        try {
            $response = $request($this->token());
            if ($response->status() === 401) {
                $this->forgetToken();
                $response = $request($this->token());
            }
        } catch (LookupException $ex) {
            throw $ex;
        } catch (\Throwable $ex) {
            throw new LookupException('unreachable', 'Japan Post API', $ex);
        }
        if ($response->status() === 401) {
            throw new LookupException('rejected', static::errorCode($response));
        }
        return $response;
    }

    /**
     * @param \Closure(): array<int, array<string, mixed>> $callback
     * @return array<int, array<string, mixed>>
     */
    protected function cached(string $key, \Closure $callback): array
    {
        $seconds = intval(config('exment.lookup.cache_seconds', 86400));
        $cacheKey = 'exment_lookup_japanpost:' . hash('sha256', $key);
        if ($seconds > 0) {
            $value = Cache::get($cacheKey);
            if (is_array($value)) {
                return $value;
            }
        }
        $value = $callback();
        if ($seconds > 0) {
            Cache::put($cacheKey, $value, $seconds);
        }
        return $value;
    }

    /**
     * @throws LookupException
     */
    protected function throwUnlessOk(Response $response): void
    {
        if ($response->successful()) {
            return;
        }
        $status = $response->status();
        if ($status === 429 || $status === 403) {
            throw new LookupException('limited', static::errorCode($response));
        }
        if ($status === 400) {
            throw new LookupException('invalid', static::errorCode($response));
        }
        throw new LookupException('failed', 'HTTP ' . $status . ' ' . static::errorCode($response));
    }

    protected static function errorCode(Response $response): string
    {
        $code = $response->json('error_code');
        return is_scalar($code) ? mb_substr(strval($code), 0, 40) : '';
    }

    /**
     * The addresses of an answer, as the local data gives them (PostalSearch).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function items(Response $response): array
    {
        $addresses = $response->json('addresses');
        if (!is_array($addresses)) {
            throw new LookupException('failed', 'no addresses in the answer');
        }
        $items = [];
        foreach ($addresses as $address) {
            if (!is_array($address)) {
                continue;
            }
            $code = preg_replace('/[^0-9]/', '', strval($address['zip_code'] ?? '')) ?? '';
            $street = trim(strval($address['block_name'] ?? '') . strval($address['other_name'] ?? ''));
            $items[] = PostalSearch::item([
                'postal_code' => $code,
                'prefecture' => strval($address['pref_name'] ?? ''),
                'city' => strval($address['city_name'] ?? ''),
                'town' => strval($address['town_name'] ?? ''),
                'street' => $street,
                'office_name' => strval($address['biz_name'] ?? ''),
                'digital_address' => strval($address['dgacode'] ?? ''),
            ]);
        }
        return $items;
    }
}
