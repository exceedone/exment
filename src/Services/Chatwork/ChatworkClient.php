<?php

namespace Exceedone\Exment\Services\Chatwork;

use Exceedone\Exment\Services\WebhookUrlGuard;
use Illuminate\Support\Facades\Http;

/**
 * The Chatwork API v2 for the notifications: a message to a room.
 *
 *   POST {api}/rooms/{room_id}/messages   header x-chatworktoken, form body "body" (1 to 65535 characters)
 *
 * Chatwork limits the requests (300 in 5 minutes for a token, 10 messages in 10 seconds for a
 * room) and answers 429 over them, with x-ratelimit-reset (the Unix time the limit ends): the
 * wait is given to the job (ChatworkException::$waitSeconds).
 *
 * The address is checked as a webhook's is (WebhookUrlGuard: https, not the server itself nor a
 * private range), the connection goes to the address checked, and a redirect is not followed.
 * The token is never written to a log nor to a message.
 */
class ChatworkClient
{
    public const HEADER_TOKEN = 'X-ChatWorkToken';

    /** A wait asked by Chatwork is at most this (a wrong clock must not hold the job long). */
    public const MAX_WAIT = 300;

    /** The seconds for a request and for the connection (a queue worker sends it). */
    public const TIMEOUT = 15;
    public const CONNECT_TIMEOUT = 5;

    /**
     * @param int|null $timeout the seconds for a request; null: TIMEOUT
     * @param int|null $connectTimeout the seconds for the connection; null: CONNECT_TIMEOUT
     */
    public function __construct(protected string $token, protected ?int $timeout = null, protected ?int $connectTimeout = null)
    {
    }

    public static function apiUrl(): string
    {
        return rtrim(strval(config('exment.chatwork.api_url', 'https://api.chatwork.com/v2')), '/');
    }

    /**
     * Post a message to a room.
     *
     * @throws ChatworkException
     */
    public function send(string $roomId, string $body): void
    {
        if (!preg_match('/\A[0-9]{1,20}\z/', $roomId)) {
            throw new ChatworkException('The room id of Chatwork is not a number.', false);
        }
        $url = static::apiUrl() . '/rooms/' . $roomId . '/messages';
        $ips = preg_match('#\Ahttps://#i', $url) ? WebhookUrlGuard::allowedIps($url) : null;
        if ($ips === null) {
            throw new ChatworkException('The address of Chatwork is not allowed: ' . strval(parse_url($url, PHP_URL_HOST)), false);
        }

        try {
            $timeout = max(1, $this->timeout ?? static::TIMEOUT);
            $response = Http::timeout($timeout)
                ->connectTimeout(max(1, min($timeout, $this->connectTimeout ?? static::CONNECT_TIMEOUT)))
                ->withOptions(static::connectOptions($url, $ips))
                ->withHeaders([static::HEADER_TOKEN => $this->token, 'User-Agent' => 'Exment'])
                ->asForm()
                ->post($url, ['body' => $body]);
        } catch (\Throwable $e) {
            throw new ChatworkException('Chatwork could not be reached (' . strval(parse_url($url, PHP_URL_HOST)) . '): ' . get_class($e), true);
        }

        if ($response->successful()) {
            return;
        }
        $status = $response->status();
        $errors = $response->json('errors');
        $detail = is_array($errors) ? implode(' ', array_map('strval', array_filter($errors, 'is_scalar'))) : '';
        $message = 'Chatwork answered HTTP ' . $status . ($detail === '' ? '' : ': ' . mb_substr($detail, 0, 200));
        if ($status === 429) {
            throw new ChatworkException($message, true, static::waitOf($response->header('x-ratelimit-reset')));
        }
        // a client error (a wrong token, not a member of the room...) is not mended by trying again
        throw new ChatworkException($message, $status >= 500 || $status === 408);
    }

    /**
     * The seconds to wait until x-ratelimit-reset (a Unix time), at least 1, at most MAX_WAIT.
     * Null when there is no such header: the job waits as it would.
     */
    public static function waitOf(?string $reset, ?int $now = null): ?int
    {
        $reset = trim(strval($reset));
        if ($reset === '' || !ctype_digit($reset)) {
            return null;
        }
        $wait = intval($reset) - ($now ?? time());
        return max(1, min(static::MAX_WAIT, $wait));
    }

    /**
     * Not redirected, and connected to the address checked (as JsonWebhookJob).
     *
     * @param array<string> $ips
     * @return array<string, mixed>
     */
    public static function connectOptions(string $url, array $ips): array
    {
        $options = ['allow_redirects' => false];
        $parts = parse_url($url);
        $host = trim(strval($parts['host'] ?? ''), '[]');
        if (empty($ips) || filter_var($host, FILTER_VALIDATE_IP) || !defined('CURLOPT_RESOLVE')) {
            return $options;
        }
        $port = intval($parts['port'] ?? 443);
        $ip = $ips[0];
        $options['curl'] = [CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)]];
        return $options;
    }
}
