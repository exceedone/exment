<?php

namespace Exceedone\Exment\Services\Mcp;

use Exceedone\Exment\Model\LoginUser;

/**
 * The name of the AI app a person uses with the MCP server (BYO AI, ISS03067): what the app says
 * of itself when it connects (clientInfo of "initialize"), kept for a day by the person. The MCP
 * server has no sessions, so the later calls read it from here; without it, the first word of the
 * User-Agent. It is what the app says (not checked): only a label on the work of an AI worker.
 */
class McpClients
{
    /** How long the name is kept (seconds). */
    public const KEEP_SECONDS = 86400;

    /** The longest name kept. */
    public const NAME_LENGTH = 100;

    /**
     * Keep the name an app gave when it connected.
     *
     * @param mixed $clientInfo the clientInfo of initialize: name, version (title)
     */
    public static function remember(LoginUser $user, $clientInfo): void
    {
        $name = static::nameOf($clientInfo);
        if (!isset($name)) {
            return;
        }
        try {
            \Cache::put(static::key($user), $name, static::KEEP_SECONDS);
        } catch (\Throwable $e) {
            // only a label: nothing breaks without it
        }
    }

    /**
     * The name of the app of the person, or null.
     */
    public static function of(LoginUser $user): ?string
    {
        try {
            $name = \Cache::get(static::key($user));
        } catch (\Throwable $e) {
            $name = null;
        }
        if (is_string($name) && $name !== '') {
            return $name;
        }
        $agent = app()->bound('request') ? strval(request()->userAgent()) : '';
        $first = trim(strval(strtok($agent, ' ')));
        return $first === '' ? null : mb_substr(static::clean($first), 0, static::NAME_LENGTH);
    }

    /**
     * @param mixed $clientInfo
     */
    public static function nameOf($clientInfo): ?string
    {
        if (!is_array($clientInfo)) {
            return null;
        }
        $name = $clientInfo['title'] ?? $clientInfo['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            return null;
        }
        $text = trim($name);
        $version = $clientInfo['version'] ?? null;
        if (is_string($version) && trim($version) !== '') {
            $text .= ' ' . trim($version);
        }
        $text = static::clean($text);
        return $text === '' ? null : mb_substr($text, 0, static::NAME_LENGTH);
    }

    protected static function key(LoginUser $user): string
    {
        return 'exment_mcp_client_' . intval($user->base_user_id);
    }

    /**
     * Printable characters only (no control characters).
     */
    protected static function clean(string $text): string
    {
        return trim(strval(preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', $text)));
    }
}
