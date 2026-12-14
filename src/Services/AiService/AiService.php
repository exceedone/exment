<?php

namespace Exceedone\Exment\Services\AiService;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;

/**
 * The AI of exments.com (ISS03119, stage 1): a site with a contract calls the AI service of
 * exments.com with the token of the site. Not BYO AI (the AI of the users themselves, Services\Ai):
 * here the AI is the service of exments.com.
 *
 * The settings (config exment.ai_service.*): .env first (EXMENT_AI_SERVICE_HOST, _KEY, _CALLBACK,
 * _CALLBACK_SECRET, _RAG), else what the system administrators entered on the page "exments.com AI"
 * (the key kept encrypted with Encryption\Secrets, only its last 4 characters shown again).
 *
 * - host: https only (default https://api.exments.com)
 * - callback: poll (the site asks the service for the result). In 8.0 every site polls: the service
 *   does not call a site back (push) yet, so push is not offered (callback() is always poll, and
 *   the receiver AiServiceCallbackController is not routed).
 * - rag: whether the attachments are given to the search of the service (used by the features)
 *
 * Off until the feature "exments.com AI" is turned on (Feature management, the AI tab).
 */
class AiService
{
    public const FEATURE = 'ai_service';

    public const DEFAULT_HOST = 'https://api.exments.com';

    public const CALLBACK_POLL = 'poll';
    public const CALLBACK_PUSH = 'push';

    /** Where a setting comes from. */
    public const SOURCE_SERVER = 'server';
    public const SOURCE_SCREEN = 'screen';

    /** The system settings of the page. */
    public const SETTING_HOST = 'ai_service_host';
    public const SETTING_KEY = 'ai_service_key';
    public const SETTING_RAG = 'ai_service_rag';
    public const SETTING_TOKEN_NOTICE = 'ai_service_token_notice_at';

    /** Fewer credits than this: the page warns (the service says it too, credits.low). */
    public const LOW_CREDITS = 500;

    public static function enabled(): bool
    {
        return Features::enabled(static::FEATURE);
    }

    // ---------------------------------------------------------------- the host

    /**
     * The host of the service, without a "/" at the end: .env, else the page, else the default.
     * A host of .env that is not https is not used (''): nothing is sent.
     */
    public static function host(): string
    {
        $server = trim(strval(config('exment.ai_service.host', '')));
        if ($server !== '') {
            return static::normalizeHost($server) ?? '';
        }
        $screen = trim(strval(static::screenValue(static::SETTING_HOST)));
        if ($screen !== '') {
            $host = static::normalizeHost($screen);
            if (!is_null($host)) {
                return $host;
            }
        }
        return static::DEFAULT_HOST;
    }

    public static function hostSource(): string
    {
        return trim(strval(config('exment.ai_service.host', ''))) !== '' ? static::SOURCE_SERVER : static::SOURCE_SCREEN;
    }

    /**
     * The host as it may be used (https, a host name, no user, no query), without the "/" at its
     * end; null when it may not.
     */
    public static function normalizeHost(string $host): ?string
    {
        $host = rtrim(trim($host), '/');
        if ($host === '' || preg_match('/\s/u', $host) === 1) {
            return null;
        }
        $parts = parse_url($host);
        if (!is_array($parts) || strtolower(strval($parts['scheme'] ?? '')) !== 'https' || strval($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        return $host;
    }

    // ---------------------------------------------------------------- the key

    /**
     * The token of the site (null: none).
     */
    public static function key(): ?string
    {
        return static::keyWithSource()[0];
    }

    /**
     * Where the key comes from: server (.env or the secrets service), screen, or null (no key).
     */
    public static function keySource(): ?string
    {
        return static::keyWithSource()[1];
    }

    /**
     * The last 4 characters of the key, the only part shown again (null: no key).
     */
    public static function keyLast4(): ?string
    {
        $key = static::key();
        if (is_null($key)) {
            return null;
        }
        return mb_substr($key, -4);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    protected static function keyWithSource(): array
    {
        $server = trim(strval(config('exment.ai_service.key', '')));
        if ($server !== '') {
            return [$server, static::SOURCE_SERVER];
        }
        try {
            $screen = trim(strval(System::ai_service_key() ?? ''));
        } catch (\Throwable $e) {
            // the keys of the encrypted columns not reached: as no key (the reason in the log, never the key)
            \Log::warning('[AiService] the key saved on the screen cannot be read: ' . get_class($e));
            $screen = '';
        }
        return $screen !== '' ? [$screen, static::SOURCE_SCREEN] : [null, null];
    }

    /**
     * Save the key entered on the screen (encrypted; null or '' removes it).
     */
    public static function saveScreenKey(?string $key): void
    {
        $key = is_null($key) ? '' : trim($key);
        AiServiceClient::forgetSite();
        System::ai_service_key($key === '' ? null : $key);
        System::clearCache();
    }

    // ---------------------------------------------------------------- the callback and the search

    /**
     * How the site gets the results: poll, in 8.0 always (EXMENT_AI_SERVICE_CALLBACK is not read).
     * The push of the service (exments.com calling the site back) is not offered yet: the service
     * does not sign its callbacks as the site checks them (CallbackSignature).
     */
    public static function callback(): string
    {
        return static::CALLBACK_POLL;
    }

    /**
     * Whether the service gives this site its results by push (as the last connection test said:
     * site.callback). 8.0 only polls, so then the results cannot be asked for (404): the features
     * that wait for a result (AI-OCR) are not offered, and the page warns.
     */
    public static function siteNeedsPoll(): bool
    {
        try {
            return strval(System::ai_service_site_callback()) === static::CALLBACK_PUSH;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Keep how the service gives this site its results (site.callback of GET /api/ai/site); null:
     * not known (the host or the token changed).
     */
    public static function rememberSiteCallback(?string $callback): void
    {
        $value = in_array($callback, [static::CALLBACK_POLL, static::CALLBACK_PUSH], true) ? $callback : null;
        if (System::ai_service_site_callback() !== $value) {
            System::ai_service_site_callback($value);
            System::clearCache();
        }
    }

    /**
     * The secret the service signs the callbacks with (the server only; not the token).
     */
    public static function callbackSecret(): ?string
    {
        $secret = trim(strval(config('exment.ai_service.callback_secret', '')));
        return $secret === '' ? null : $secret;
    }

    /**
     * Whether the attachments are given to the search of the service (RAG).
     */
    public static function rag(): bool
    {
        $server = config('exment.ai_service.rag');
        if (!is_null($server) && $server !== '') {
            return filter_var($server, FILTER_VALIDATE_BOOLEAN);
        }
        return boolval(static::screenValue(static::SETTING_RAG));
    }

    public static function ragSource(): string
    {
        $server = config('exment.ai_service.rag');
        return !is_null($server) && $server !== '' ? static::SOURCE_SERVER : static::SOURCE_SCREEN;
    }

    /**
     * Whether a site may call the service now: the feature on, a host and a key.
     */
    public static function configured(): bool
    {
        return static::host() !== '' && !is_null(static::key());
    }

    protected static function screenValue(string $name): mixed
    {
        return System::{$name}();
    }
}
