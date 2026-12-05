<?php

namespace Exceedone\Exment\Services\Installer;

/**
 * The one-time setup token of the web installer.
 *
 * An installer that sets up the server (as installer/linux/install.sh) writes a random token to
 * a file only the administrator of the server can read, and only its sha256 to the .env
 * (EXMENT_SETUP_TOKEN_SHA256). The web installer then asks for the token before the database
 * step: who only knows the URL of a new site cannot set it up. Without the setting, the web
 * installer works as before.
 */
class SetupToken
{
    public const SESSION_KEY = 'exment_setup_token_passed';

    /**
     * The sha256 (64 hex) the token must have, or null when no token is asked.
     */
    public static function expectedHash(): ?string
    {
        $hash = strtolower(trim(strval(config('exment.setup_token_sha256', ''))));
        return preg_match('/^[0-9a-f]{64}$/', $hash) === 1 ? $hash : null;
    }

    public static function required(): bool
    {
        return !is_null(static::expectedHash());
    }

    /**
     * Whether a token is the one of the setting (compared in constant time).
     */
    public static function matches(?string $token, ?string $expectedHash): bool
    {
        if (is_null($expectedHash) || is_null($token)) {
            return false;
        }
        $token = trim($token);
        if ($token === '') {
            return false;
        }
        return hash_equals($expectedHash, hash('sha256', $token));
    }

    /**
     * Whether this browser may go on: no token is asked, or it gave the right one.
     */
    public static function passed(): bool
    {
        return !static::required() || session(static::SESSION_KEY) === static::expectedHash();
    }

    public static function pass(): void
    {
        session()->migrate(true);
        session([static::SESSION_KEY => static::expectedHash()]);
    }
}
