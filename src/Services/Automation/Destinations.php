<?php

namespace Exceedone\Exment\Services\Automation;

use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\Crypt;

/**
 * The webhook destinations a system administrator allows (ISS00165, PR 4): a webhook action of a
 * flow names one of them, never a URL of its own. Kept in the system setting
 * "automation_webhooks" (name => url, secret); the secret is kept encrypted, used only to sign the
 * body (WebhookSender) and never shown again. Only https URLs to a public address
 * (WebhookSender::urlAllowed), checked when saved and at each send.
 */
class Destinations
{
    /** At most this many destinations. */
    public const MAX = 20;

    /**
     * The destinations for WebhookSender: name => ['url' => ..., 'secret' => ... or null].
     *
     * @return array<string, array{url: string, secret: string|null}>
     */
    public static function all(): array
    {
        $out = [];
        foreach (static::stored() as $name => $destination) {
            $secret = null;
            if (is_string($destination['secret'] ?? null) && $destination['secret'] !== '') {
                try {
                    $secret = Crypt::decryptString($destination['secret']);
                } catch (\Throwable $ex) {
                    // a secret that cannot be read (APP_KEY changed): sent without a signature
                    $secret = null;
                }
            }
            $out[$name] = ['url' => strval($destination['url']), 'secret' => $secret];
        }
        return $out;
    }

    /**
     * The destinations to show: name => url and whether it has a secret (never the secret).
     *
     * @return array<string, array{url: string, has_secret: bool}>
     */
    public static function listed(): array
    {
        $out = [];
        foreach (static::stored() as $name => $destination) {
            $out[$name] = ['url' => strval($destination['url']), 'has_secret' => is_string($destination['secret'] ?? null) && $destination['secret'] !== ''];
        }
        return $out;
    }

    /**
     * Add or replace a destination. Returns the code of what is wrong (name, url, max), or null.
     */
    public static function put(string $name, string $url, ?string $secret): ?string
    {
        $name = trim($name);
        $url = trim($url);
        if (!FlowDefinition::isName($name)) {
            return 'name';
        }
        if (!WebhookSender::urlAllowed($url)) {
            return 'url';
        }
        $stored = static::stored();
        if (!array_key_exists($name, $stored) && count($stored) >= static::MAX) {
            return 'max';
        }
        $previous = $stored[$name]['secret'] ?? null;
        $stored[$name] = [
            'url' => $url,
            // an empty secret keeps the one before (it is not shown, so it cannot be typed again)
            'secret' => isset($secret) && $secret !== '' ? Crypt::encryptString($secret) : $previous,
        ];
        static::store($stored);
        return null;
    }

    public static function remove(string $name): void
    {
        $stored = static::stored();
        unset($stored[$name]);
        static::store($stored);
    }

    /**
     * @return array<string, array{url: string, secret?: string|null}>
     */
    protected static function stored(): array
    {
        try {
            $value = System::automation_webhooks();
        } catch (\Throwable $ex) {
            return [];
        }
        // the setting may come back as objects or as a JSON string: as arrays here
        $value = is_string($value) ? json_decode($value, true) : json_decode(strval(json_encode($value)), true);
        $out = [];
        foreach ((array) $value as $name => $destination) {
            if (FlowDefinition::isName($name) && is_array($destination) && is_string($destination['url'] ?? null)) {
                $out[strval($name)] = $destination;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $destinations */
    protected static function store(array $destinations): void
    {
        ksort($destinations);
        System::automation_webhooks($destinations);
        System::clearRequestSession();
    }
}
