<?php

namespace Exceedone\Exment\Services;

use Illuminate\Http\Request;

/**
 * Whether what a request does came through an AI (ISS00150): the MCP server of Exment, or an AI
 * assistant (the task support of ExmentPM, a chatbot, a script of an AI). The operation log and the
 * change history (revisions) keep it in their column "via", and the screens show a small mark.
 *
 * How a request is marked (the first that says it):
 * 1. Code in the request: AiVia::mark($request, AiVia::AI) (a plugin or a service of Exment that
 *    acts for an AI assistant, before it writes).
 * 2. The MCP server of Exment (McpController): "mcp", always.
 * 3. A request of the API (an API key or an OAuth token) with the header "X-Exment-Via: ai" or
 *    "X-Exment-Via: mcp" (an AI tool outside Exment that calls the API). The header of a request
 *    of the screens is not read: a person on the screens is never marked by a header.
 *
 * It is a mark to read the logs by, not a permission: the user and the permissions are those of the
 * key or the login, as without it.
 */
class AiVia
{
    public const MCP = 'mcp';
    public const AI = 'ai';
    public const VALUES = [self::MCP, self::AI];

    public const ATTRIBUTE = 'exment_via';
    public const HEADER = 'X-Exment-Via';
    public const COLUMN = 'via';

    /** @var array<string, bool> whether a table has the column (asked once a process) */
    protected static array $hasColumn = [];

    /**
     * Mark the request as done through an AI.
     */
    public static function mark(?Request $request = null, string $via = self::AI): void
    {
        $request = $request ?? static::request();
        if (isset($request) && in_array($via, static::VALUES, true)) {
            $request->attributes->set(static::ATTRIBUTE, $via);
        }
    }

    /**
     * How the request came: "mcp", "ai", or null (a person, or a system job).
     */
    public static function of(?Request $request = null): ?string
    {
        $request = $request ?? static::request();
        if (!isset($request)) {
            return null;
        }
        $marked = $request->attributes->get(static::ATTRIBUTE);
        if (is_string($marked) && in_array($marked, static::VALUES, true)) {
            return $marked;
        }
        $route = $request->route();
        $action = $route instanceof \Illuminate\Routing\Route ? strval($route->getActionName()) : '';
        if (str_contains($action, 'McpController@')) {
            return static::MCP;
        }
        $header = strtolower(trim(strval($request->headers->get(static::HEADER, ''))));
        if ($header !== '' && in_array($header, static::VALUES, true) && static::isApi($request)) {
            return $header;
        }
        return null;
    }

    /**
     * The value to write in a row of a table that has the column "via" (null otherwise: the row is
     * written as before the column).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function withVia(string $table, array $row, ?Request $request = null): array
    {
        if (!static::tableHasColumn($table)) {
            return $row;
        }
        $via = static::of($request);
        if (isset($via)) {
            $row[static::COLUMN] = $via;
        }
        return $row;
    }

    public static function tableHasColumn(string $table): bool
    {
        if (!array_key_exists($table, static::$hasColumn)) {
            try {
                // kept from one request to the next under the version of the schema (every request
                // asks it: the operation log, the logs of the data)
                static::$hasColumn[$table] = SchemaColumns::hasColumn($table, static::COLUMN);
            } catch (\Throwable $e) {
                static::$hasColumn[$table] = false;
            }
        }
        return static::$hasColumn[$table];
    }

    /** Forget what was asked (the tests, a migration). */
    public static function reset(): void
    {
        static::$hasColumn = [];
    }

    /**
     * The words of the mark (the screens).
     */
    public static function label(?string $via): ?string
    {
        if (!is_string($via) || !in_array($via, static::VALUES, true)) {
            return null;
        }
        return strval(exmtrans('ai_via.' . $via));
    }

    /** The small mark of the screens (escaped). */
    public static function badge(?string $via): string
    {
        $label = static::label($via);
        if (!isset($label)) {
            return '';
        }
        return '<span class="label label-info exm-ai-via" title="' . e(exmtrans('ai_via.help')) . '">' . e($label) . '</span>';
    }

    /**
     * A call of the API with an API key or an OAuth token (api/*, webapi/*, with a Bearer token).
     * Not the screens: they call webapi/* too (the bells, the badges...), with the session's cookie
     * and no token, and their header is never read. Not the public forms (nobody signed in).
     */
    protected static function isApi(Request $request): bool
    {
        if (strval($request->bearerToken()) === '') {
            return false;
        }
        $base = trim(strval(admin_base_path()), '/');
        $base = $base === '' ? '' : $base . '/';
        // the API under its own prefix (EXMENT_API_ROUTE_PREFIX, ISS03105; the app prefix when not set)
        $api = ltrim(\Exceedone\Exment\Services\Site\RoutePrefixes::apiBasePath('api'), '/');
        return $request->is($api . '/*') || $request->is($base . 'webapi/*');
    }

    protected static function request(): ?Request
    {
        if (!app()->bound('request')) {
            return null;
        }
        return app('request');
    }
}
