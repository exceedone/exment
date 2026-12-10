<?php

namespace Exceedone\Exment\Services\Automation;

use Exceedone\Exment\Services\WebhookUrlGuard;
use Illuminate\Support\Facades\Http;

/**
 * Sends the JSON of a webhook action of an automation (ISS00165), to a destination an
 * administrator allowed only:
 * - https only, no user or password in the URL;
 * - the destination is one of the list of the site (name => url), chosen by its name;
 * - the name of the host must not lead inside (private, loopback, link local, metadata):
 *   WebhookUrlGuard with the private ranges refused, checked again at each send, and the
 *   connection made to the address checked (not asked to the name again); no redirect followed;
 * - TIMEOUT seconds at most, and at most MAX_RESPONSE bytes of the answer are read.
 *
 * An error of the connection is kept in the record of the run as a short code (errorCode()), its
 * words translated on the screen; the message of the connection goes to the log of the server.
 *
 * The secret of a destination signs the body (header X-Exment-Signature); it is never in the body.
 */
class WebhookSender
{
    public const TIMEOUT = 10;
    public const CONNECT_TIMEOUT = 5;
    public const MAX_RESPONSE = 65536;
    public const MAX_BODY = 262144;

    /** @var (callable(string, string, array<string, string>, array<string, mixed>): array{ok: bool, status: int, error: string})|null for the tests */
    public static $transport = null;

    /**
     * Whether a URL may be a destination at all (when an administrator saves it, and at each send).
     */
    public static function urlAllowed(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || strtolower(strval($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        return static::addresses($url) !== null;
    }

    /**
     * @param array<string, mixed> $destinations the list of the site: name => ['url' => ..., 'secret' => ...]
     * @param array<string, string> $body
     * @return array{ok: bool, status: int, error: string}
     */
    public static function send(string $target, array $body, array $destinations): array
    {
        $destination = $destinations[$target] ?? null;
        if (!is_array($destination) || !is_string($destination['url'] ?? null)) {
            return ['ok' => false, 'status' => 0, 'error' => 'destination_unknown'];
        }
        $url = $destination['url'];
        if (strtolower(strval(parse_url($url, PHP_URL_SCHEME))) !== 'https') {
            return ['ok' => false, 'status' => 0, 'error' => 'not_https'];
        }
        $ips = static::addresses($url);
        if ($ips === null) {
            return ['ok' => false, 'status' => 0, 'error' => 'destination_not_allowed'];
        }
        $json = strval(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (strlen($json) > static::MAX_BODY) {
            return ['ok' => false, 'status' => 0, 'error' => 'body_too_large'];
        }
        $timestamp = strval(time());
        $headers = ['User-Agent' => 'Exment-Automation', 'X-Exment-Timestamp' => $timestamp];
        $secret = strval($destination['secret'] ?? '');
        if ($secret !== '') {
            $headers['X-Exment-Signature'] = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $json, $secret);
        }
        $limit = new \stdClass();
        $limit->cutOff = false;
        $options = static::options($url, $ips, $limit);
        if (is_callable(static::$transport)) {
            return (static::$transport)($url, $json, $headers, $options);
        }

        try {
            $response = Http::withHeaders($headers)
                ->withOptions($options)
                ->timeout(static::TIMEOUT)
                ->connectTimeout(static::CONNECT_TIMEOUT)
                ->withBody($json, 'application/json')
                ->post($url);
        } catch (\Throwable $ex) {
            $error = static::errorCode($ex, static::wasCutOff($limit));
            // the details for the administrator of the server, not on the screen
            \Log::warning('[Exment] automation webhook "' . $target . '": ' . $error . ': ' . static::short($ex->getMessage()));
            return ['ok' => false, 'status' => 0, 'error' => $error];
        }
        // set by the limits of options() while the answer came
        if (static::wasCutOff($limit)) {
            return ['ok' => false, 'status' => $response->status(), 'error' => 'response_too_large'];
        }
        if ($response->successful()) {
            return ['ok' => true, 'status' => $response->status(), 'error' => ''];
        }
        return ['ok' => false, 'status' => $response->status(), 'error' => 'HTTP ' . $response->status()];
    }

    /**
     * The code of an error of the connection, for the record of the run (FlowText::actionError
     * gives its words): response_too_large, timeout or send_failed. The message of the exception
     * (in English, with the details of the connection) goes to the log only.
     */
    public static function errorCode(\Throwable $ex, bool $cutOff = false): string
    {
        for ($e = $ex; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof WebhookResponseTooLarge) {
                return 'response_too_large';
            }
        }
        if ($cutOff) {
            return 'response_too_large';
        }
        // cURL error 28: the time is over (TIMEOUT, CONNECT_TIMEOUT)
        if (preg_match('/cURL error 28:|timed out/i', $ex->getMessage()) === 1) {
            return 'timeout';
        }
        return 'send_failed';
    }

    /**
     * The options of the connection: no redirect, the address checked, the answer read up to
     * MAX_RESPONSE bytes (a longer answer stops the transfer).
     *
     * The size is watched with the request options of Guzzle ("on_headers" for the length the
     * server announces, "progress" for what comes), not with CURLOPT_NOPROGRESS /
     * CURLOPT_PROGRESSFUNCTION in "curl": Guzzle refuses those (it sets them itself). Only
     * CURLOPT_RESOLVE goes in "curl" (allowed by Guzzle 7 and 8).
     *
     * @param array<int, string> $ips
     * @param \stdClass|null $limit its "cutOff" is set to true when the answer was cut off
     * @return array<string, mixed>
     */
    public static function options(string $url, array $ips, ?\stdClass $limit = null): array
    {
        $max = static::MAX_RESPONSE;
        $tooLarge = function () use ($limit, $max) {
            if ($limit !== null) {
                $limit->cutOff = true;
            }
            throw new WebhookResponseTooLarge('The answer is longer than ' . $max . ' bytes.');
        };
        $options = [
            'allow_redirects' => false,
            // the length announced (Content-Length): stopped before the body
            'on_headers' => function (\Psr\Http\Message\ResponseInterface $response) use ($max, $tooLarge) {
                $length = $response->getHeaderLine('Content-Length');
                if (is_numeric($length) && intval($length) > $max) {
                    $tooLarge();
                }
            },
            // what comes (also without Content-Length): an exception stops the transfer
            'progress' => function ($downloadTotal, $downloaded) use ($max, $tooLarge) {
                if (intval($downloadTotal) > $max || intval($downloaded) > $max) {
                    $tooLarge();
                }
            },
        ];
        $parts = parse_url($url);
        $host = trim(strval($parts['host'] ?? ''), '[]');
        if (count($ips) > 0 && !filter_var($host, FILTER_VALIDATE_IP) && defined('CURLOPT_RESOLVE')) {
            $port = intval($parts['port'] ?? 443);
            $ip = $ips[0];
            $options['curl'] = [CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)]];
        }
        return $options;
    }

    /**
     * The addresses of the host, all allowed (the private ranges refused); null if not.
     *
     * @return array<int, string>|null
     */
    protected static function addresses(string $url): ?array
    {
        $ips = WebhookUrlGuard::allowedIps($url, true);
        // an empty list is a host the administrator listed in EXMENT_NOTIFY_WEBHOOK_ALLOW_HOSTS
        // (a server inside): not for automations, whose destinations must be outside
        if ($ips === null || count($ips) === 0) {
            return null;
        }
        return array_values($ips);
    }

    protected static function wasCutOff(\stdClass $limit): bool
    {
        return boolval($limit->cutOff ?? false);
    }

    protected static function short(string $message): string
    {
        // no URL with its query in the record
        return mb_substr(preg_replace('#https?://\S+#', '(url)', $message) ?? '', 0, 300);
    }
}
