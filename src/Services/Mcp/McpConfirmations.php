<?php

namespace Exceedone\Exment\Services\Mcp;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Auth\UserApiKeyToken;
use Exceedone\Exment\Services\UserApiKeys;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The confirmation a plan gives, which the tool that writes needs: for one user, one AI app (or API
 * key) and one content, once, for a short time. It proves that the app asked for the plan of this
 * very request, not that the person saw it: the app is told to show it, and showing it is up to it.
 */
class McpConfirmations
{
    public const SECONDS = 600;

    public const REFUSED = 'The confirmation is not the one of this request, was used, or is older than 10 minutes: call %s with the same request, show the plan to the person, and use its confirmation.';

    /**
     * @param array<mixed> $content
     */
    public static function issue(LoginUser $user, string $purpose, array $content): string
    {
        $code = Str::random(32);
        Cache::put(static::key($code), static::signOf($user, $purpose, $content), static::SECONDS);
        return $code;
    }

    /**
     * Use a confirmation. A wrong one uses nothing up.
     *
     * @param array<mixed> $content
     */
    public static function take(LoginUser $user, string $purpose, array $content, mixed $code): bool
    {
        if (!is_string($code) || $code === '' || strlen($code) > 100) {
            return false;
        }
        $kept = Cache::get(static::key($code));
        if (!is_string($kept) || !hash_equals($kept, static::signOf($user, $purpose, $content))) {
            return false;
        }
        // two calls at the same time: only the first one adds it
        if (!Cache::add(static::key($code) . ':used', 1, static::SECONDS)) {
            return false;
        }
        Cache::forget(static::key($code));
        return true;
    }

    protected static function key(string $code): string
    {
        return 'exment-mcp-confirmation:' . UserApiKeys::siteHash() . ':' . hash('sha256', $code);
    }

    /**
     * @param array<mixed> $content
     */
    protected static function signOf(LoginUser $user, string $purpose, array $content): string
    {
        $token = $user->token();
        $app = $token instanceof UserApiKeyToken ? 'key:' . $token->key()->id : 'client:' . strval($token->client_id ?? '');
        return hash_hmac('sha256', strval(json_encode([$purpose, static::sorted($content), $user->id, $app])), 'exment-mcp-confirmation|' . strval(config('app.key')));
    }

    /**
     * An object with its keys in another order is the same content.
     *
     * @param array<mixed> $content
     * @return array<mixed>
     */
    protected static function sorted(array $content): array
    {
        if (!array_is_list($content)) {
            ksort($content);
        }
        return array_map(fn ($value) => is_array($value) ? static::sorted($value) : $value, $content);
    }
}
