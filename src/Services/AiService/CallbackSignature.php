<?php

namespace Exceedone\Exment\Services\AiService;

use Illuminate\Support\Facades\Cache;

/**
 * The signature of a callback of the AI service (ISS03119, push):
 * X-Exment-Signature: t=<unix time>,v1=<hex of HMAC-SHA256(secret, t + "." + body)>
 *
 * Rejected: no or a wrong signature, older (or later) than 5 minutes, and the same request_id and t
 * a second time (a replay), even within the 5 minutes.
 */
class CallbackSignature
{
    public const HEADER = 'X-Exment-Signature';

    public const OK = 'ok';
    public const BAD = 'bad_signature';
    public const EXPIRED = 'expired';
    public const REPLAY = 'replay';

    /** The seconds a signature is good for. */
    public const TOLERANCE = 300;

    public const REPLAY_CACHE_PREFIX = 'exment_ai_service_callback:';

    /**
     * Whether the header signs the body with the secret: OK, BAD or EXPIRED.
     */
    public static function verify(string $header, string $body, string $secret, ?int $now = null): string
    {
        if ($secret === '') {
            return static::BAD;
        }
        $parsed = static::parse($header);
        if (is_null($parsed)) {
            return static::BAD;
        }
        [$t, $signatures] = $parsed;
        $expected = hash_hmac('sha256', $t . '.' . $body, $secret);
        $matched = false;
        foreach ($signatures as $signature) {
            if (hash_equals($expected, strtolower($signature))) {
                $matched = true;
            }
        }
        if (!$matched) {
            return static::BAD;
        }
        $now = $now ?? \Carbon\Carbon::now()->getTimestamp();
        if (abs($now - intval($t)) > static::TOLERANCE) {
            return static::EXPIRED;
        }
        return static::OK;
    }

    /**
     * The time and the signatures (v1) of the header; null when it is not one.
     *
     * @return array{0: string, 1: array<int, string>}|null
     */
    public static function parse(string $header): ?array
    {
        $t = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) !== 2) {
                continue;
            }
            [$name, $value] = [trim($pair[0]), trim($pair[1])];
            if ($name === 't' && preg_match('/\A[0-9]{1,12}\z/', $value) === 1) {
                $t = $value;
            } elseif ($name === 'v1' && preg_match('/\A[0-9a-fA-F]{64}\z/', $value) === 1) {
                $signatures[] = $value;
            }
        }
        if (is_null($t) || count($signatures) === 0) {
            return null;
        }
        return [$t, $signatures];
    }

    /**
     * The time of a header (null: none), to remember the callback with it.
     */
    public static function timeOf(string $header): ?string
    {
        $parsed = static::parse($header);
        return is_null($parsed) ? null : $parsed[0];
    }

    /**
     * Remember a callback (request_id and t): false when it came already (a replay).
     */
    public static function remember(string $requestId, string $t): bool
    {
        $key = static::REPLAY_CACHE_PREFIX . hash('sha256', $requestId . "\n" . $t);
        // kept longer than a signature is good for: a replay after that is rejected as expired
        return Cache::add($key, 1, static::TOLERANCE * 2 + 60);
    }

    /**
     * The header for a body (the service makes it; the tests and the tools of the site use it).
     */
    public static function sign(string $body, string $secret, int $t): string
    {
        return 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $body, $secret);
    }
}
