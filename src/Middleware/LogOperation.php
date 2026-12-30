<?php

namespace Exceedone\Exment\Middleware;

use Exceedone\Exment\Enums\SystemTableName;
use ExmentAdminCore\Admin\Middleware\LogOperation as BaseLogOperation;
use ExmentAdminCore\Admin\Auth\Database\OperationLog as OperationLogModel;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class LogOperation extends BaseLogOperation
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure                 $next
     *
     * @return mixed
     */
    public function handle(Request $request, \Closure $next)
    {
        if ($this->shouldLogOperation($request)) {
            $login_user = \Exment::user();

            // this "user_id" is login_user_id OK. because OperationLogModel relations to LoginUser modal.
            $log = [
                'user_id' => ($login_user ? $login_user->id : 0),
                'path'    => substr(static::hidePathParams($request->path()), 0, 255),
                'method'  => $request->method(),
                'ip'      => \Exceedone\Exment\Services\LogManagement\LogPrivacy::ip($request->getClientIp()),
                'input'   => json_encode(static::maskInputArray((array)$request->input(), $request->path())),
            ];
            // through an AI (ISS00150): known when the row is written (after the response, by
            // default), so that an AI assistant that marks the request while it runs is kept too
            $table = (new OperationLogModel())->getTable();
            if (\Exceedone\Exment\Services\AiVia::tableHasColumn($table)) {
                $log[\Exceedone\Exment\Services\AiVia::COLUMN] = function () use ($request) {
                    return \Exceedone\Exment\Services\AiVia::of($request);
                };
            }

            // written after the response (ISS02903); a row that cannot be written is kept in a file
            try {
                \Exceedone\Exment\Services\LogManagement\LogWriter::insert(OperationLogModel::class, $log);
            } catch (\Exception $exception) {
                // pass
            }
        }

        return $next($request);
    }

    /**
     * A row for a request this request stands for (files/urls: one for each file, as a request to
     * /files/<...> wrote): the same conditions, the same hidden path and the same masking.
     *
     * @param Request $request the request made (its user and its address)
     * @param string $path the path of the request it stands for, without the leading slash
     * @param string $method the method of the request it stands for
     * @param array<mixed> $input
     */
    public function logAlso(Request $request, string $path, string $method, array $input = []): void
    {
        $standsFor = Request::create('/' . ltrim($path, '/'), $method);
        if (!(canConnection() && hasTable(SystemTableName::LOGIN_USER)
            && !$this->inExceptArray($standsFor) && $this->inAllowedMethods($method))) {
            return;
        }
        $login_user = \Exment::user();
        $log = [
            'user_id' => ($login_user ? $login_user->id : 0),
            'path'    => substr(static::hidePathParams($standsFor->path()), 0, 255),
            'method'  => $method,
            'ip'      => \Exceedone\Exment\Services\LogManagement\LogPrivacy::ip($request->getClientIp()),
            'input'   => json_encode(static::maskInputArray($input, $standsFor->path())),
        ];
        $table = (new OperationLogModel())->getTable();
        if (\Exceedone\Exment\Services\AiVia::tableHasColumn($table)) {
            $log[\Exceedone\Exment\Services\AiVia::COLUMN] = function () use ($request) {
                return \Exceedone\Exment\Services\AiVia::of($request);
            };
        }
        try {
            \Exceedone\Exment\Services\LogManagement\LogWriter::insert(OperationLogModel::class, $log);
        } catch (\Exception $exception) {
            // pass
        }
    }

    /**
     * @param Request $request
     *
     * @return bool
     */
    protected function shouldLogOperation(Request $request)
    {
        return canConnection()
            && hasTable(SystemTableName::LOGIN_USER)
            && !$this->inExceptArray($request)
            && $this->inAllowedMethods($request->method());
    }

    /**
     * The methods kept: as the config says, and as the log management says (ISS02839: only the
     * requests that change something, when it is chosen).
     *
     * @param string $method
     * @return bool
     */
    protected function inAllowedMethods($method)
    {
        return \Exceedone\Exment\Services\LogManagement\LogSettings::logsMethod(strval($method)) && parent::inAllowedMethods($method);
    }

    /**
     * Determine if the request has a URI that should pass through CSRF verification.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return bool
     */
    protected function inExceptArray($request)
    {
        if ($request->is(ltrim(admin_base_path('webapi/notifyPage'), '/'))) {
            return true;
        }
        if ($request->is(ltrim(admin_base_path('safety/answer'), '/'))) {
            return true;
        }
        // the signed urls of the files when they are off: a 404 as an address that is not there
        if (!\Exceedone\Exment\Controllers\FileController::fileUrlsBatchOn() && $request->is(ltrim(admin_base_path('files/urls'), '/'))) {
            return true;
        }
        // the log of the browsers is a log itself (ISS02904)
        if ($request->is(ltrim(admin_base_path('webapi/browser_log'), '/'))) {
            return true;
        }
        // the MCP server logs each tool call itself, marked "MCP" (Services\Mcp\McpServer)
        // (under the API's own prefix: EXMENT_API_ROUTE_PREFIX, ISS03105)
        if ($request->is(ltrim(\Exceedone\Exment\Services\Site\RoutePrefixes::apiBasePath('api/mcp'), '/'))) {
            return true;
        }

        return parent::inExceptArray($request);
    }

    /**
     * Mask a request input array for logging: mask keys resolved for $path
     * (global + URI-scoped), recursively, and mask sensitive path segments
     * inside the "_previous_" url posted by laravel-admin forms.
     *
     * @param array<mixed> $data decoded request input
     * @param string $path request path (Request::path() style, without leading slash)
     * @return array<mixed>
     */
    public static function maskInputArray(array $data, string $path): array
    {
        // the logs keep no values unless "keep the input in the logs" is on (ISS02839)
        if (!\Exceedone\Exment\Services\LogManagement\LogPrivacy::storeInput()) {
            return \Exceedone\Exment\Services\LogManagement\LogPrivacy::keysOnly($data);
        }
        $data = \Exceedone\Exment\Services\LogManagement\LogPrivacy::maskSecrets($data);
        $data = static::maskArrayRecursive($data, array_merge(
            static::getHideColumnsByPath($path),
            // what is kept encrypted in the row is not written here as plain text (ISS00148)
            \Exceedone\Exment\Services\Encryption\EncryptedColumns::namesOfRequest($path, $data)
        ));

        // laravel-admin posts the previous page url as "_previous_"; it can contain
        // sensitive path segments (e.g. api_setting/{client_id}/edit). The log view
        // strips "_previous_" only on display - the stored/exported value keeps it.
        if (isset($data['_previous_']) && is_string($data['_previous_'])) {
            $data['_previous_'] = static::hideUrlPathParams($data['_previous_']);
        }

        return $data;
    }

    /**
     * Recursively replace every value whose key is in $columns with '***'.
     * A matched key is masked whole (scalar, object or array).
     *
     * @param array<mixed> $data
     * @param array<int, string> $columns
     * @return array<mixed>
     */
    public static function maskArrayRecursive(array $data, array $columns): array
    {
        foreach ($data as $key => &$value) {
            if (in_array($key, $columns, true)) {
                $value = '***';
            } elseif (is_array($value)) {
                $value = static::maskArrayRecursive($value, $columns);
            }
        }
        return $data;
    }

    /**
     * Keys masked on every URI, from config "exment.operation_log.mask_columns".
     * Keys that are credentials only on specific screens/APIs belong to
     * "mask_columns_by_uri" instead, otherwise unrelated business data with the
     * same column name (e.g. a "client_id" column on a user-defined table) would
     * be masked too.
     *
     * requiredHideColumns() is unioned in and cannot be removed by config.
     *
     * @return array<int, string>
     */
    public static function getHideColumns(): array
    {
        return array_values(array_unique(array_merge(
            static::requiredHideColumns(),
            static::normalizeColumnList(config('exment.operation_log.mask_columns'))
        )));
    }

    /**
     * Keys masked whatever the config says: the credentials that authenticate a
     * user or a session, where logging one in plain text cannot be undone.
     * Only names that are unambiguous belong here - a generic name such as
     * "token" is scoped to the screen that posts it (config mask_columns_by_uri)
     * so a user-defined column of the same name is not masked everywhere.
     *
     * This is the safety net for an install whose config/exment.php is out of
     * date, hand-edited or emptied - that file is published once per install and
     * "exment:update" never refreshes it (see InstallUpdateTrait::
     * publishStaticFiles(), which force-publishes assets and lang but not
     * config). The settings a published "operation_log" block does not have are
     * filled in from the package (Services\ConfigDefaults), but a list it has
     * ("mask_columns") replaces the list of the package as a whole.
     *
     * @return array<int, string>
     */
    protected static function requiredHideColumns(): array
    {
        return [
            'password',
            'password_confirmation',
            'current_password',
            '_token',
            'verify_code',
            'access_token',
            'refresh_token',
            // LINE Messaging API channel credentials: re-posted (decrypted) by the
            // admin/system?advanced=1 form on every save; the token can push to every
            // follower, the secret authenticates the webhook.
            'system_line_channel_token',
            'system_line_channel_secret',
            // the same credentials as named by a LINE plugin's settings. The bare names
            // "channel_secret" / "channel_access_token" are not listed: outside the values
            // of a record LogPrivacy::maskSecrets() masks them already (suffix _secret /
            // _token), and inside one they may be a user-defined column, like client_secret.
            'line_channel_secret',
            'line_channel_access_token',
            // the key of the search engine (Meilisearch): the system setting, and the input of its settings page (a
            // new key; "_new" at the end: not caught by the suffixes of LogPrivacy::maskSecrets). Here and not only in
            // the config: a site keeps its own config/exment.php
            'meili_key',
            'meili_key_new',
            // the password of the mail server (system setting) and of the database of a plugin: here, whatever the list of
            // the config has
            'system_mail_password',
            'custom_password',
            // the private key of SAML (a text pasted on the login settings) and the password of the CRUD API of a
            // plugin (->encpassword)
            'saml_sp_privatekey',
            'crud_auth_password',
            // the address of the Teams workflow: whoever has it can post to the chats
            'system_teams_workflow_url',
            'system_teams_workflow_url_new',
            // the LINE WORKS app: whoever has them posts as its bot
            'system_lineworks_client_secret',
            'system_lineworks_client_secret_new',
            'system_lineworks_private_key',
            'system_lineworks_private_key_new',
            // the Chatwork API token: whoever has it posts as its account
            'system_chatwork_api_token',
            'system_chatwork_api_token_new',
            'chatwork_api_token',
            // the address of an incoming webhook (the notification settings: Slack, Teams, JSON
            // webhook), posted as action_settings[n][webhook_url]: whoever has it can post to it
            'webhook_url',
            // the application of the mail with OAuth (ISS02913)
            'system_mail_oauth_client_secret',
            // the refresh token of the mailbox (Google): whoever has it sends mail as the mailbox
            'system_mail_oauth_refresh_token',
            // the secret of the Japan Post API and the application ID of the National Tax Agency
            'lookup_japanpost_secret_key',
            'lookup_japanpost_secret_key_new',
            'lookup_nta_app_id',
            'lookup_nta_app_id_new',
            // the key of the AI agents (ISS03067): whoever has it uses the AI at the cost of the site
            'ai_agent_anthropic_api_key',
            'ai_agent_anthropic_api_key_new',
            // the keys of the other providers of BYO AI (ISS03119)
            'ai_openai_api_key',
            'ai_gemini_api_key',
            'ai_key_new_anthropic',
            'ai_key_new_openai',
            'ai_key_new_gemini',
        ];
    }

    /**
     * URI-scoped mask rules: URI pattern (below the admin prefix, Str::is wildcard)
     * => keys masked only when the request path matches. Use this for key names
     * that are credentials on specific screens/APIs but plain business data
     * elsewhere.
     *
     * Driven entirely by config "exment.operation_log.mask_columns_by_uri":
     * none of these keys is a session credential, so freezing this list on an
     * install cannot leak a login. A key that must never be configurable away
     * belongs to requiredHideColumns() instead.
     *
     * @return array<string, array<int, string>>
     */
    public static function getHideColumnsByUri(): array
    {
        $config = config('exment.operation_log.mask_columns_by_uri');
        if (!is_array($config)) {
            return [];
        }

        $uriColumns = [];
        foreach ($config as $pattern => $columns) {
            $columns = static::normalizeColumnList($columns);
            if (!is_string($pattern) || $pattern === '' || empty($columns)) {
                continue;
            }
            $uriColumns[$pattern] = array_values(array_unique($columns));
        }

        return $uriColumns;
    }

    /**
     * Read a config value as a list of key names. Anything that is not a
     * non-empty string is dropped, so a malformed config cannot break logging.
     *
     * @param mixed $value
     * @return array<int, string>
     */
    protected static function normalizeColumnList($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $columns = [];
        foreach ($value as $column) {
            if (is_string($column) && $column !== '') {
                $columns[] = $column;
            }
        }
        return $columns;
    }

    /**
     * Get mask target keys for a request path: global keys + URI-scoped keys.
     *
     * @param string $path request path (Request::path() style, without leading slash)
     * @return array<int, string>
     */
    public static function getHideColumnsByPath(string $path): array
    {
        $columns = static::getHideColumns();
        foreach (static::getHideColumnsByUri() as $pattern => $keys) {
            // "oauth/*" also under the API's own prefix (EXMENT_API_ROUTE_PREFIX, ISS03105)
            $patterns = \Exceedone\Exment\Services\Site\RoutePrefixes::requestPatterns($pattern);
            // "/oauth/token" without the prefix (v7's URL, kept for the API clients) is masked as "<api>/oauth/token"
            if (\Exceedone\Exment\Services\Site\RoutePrefixes::isLegacyOAuthTokenPath($path)) {
                $patterns[] = trim($pattern, '/');
            }
            foreach ($patterns as $full) {
                if (Str::is($full, trim($path, '/'))) {
                    $columns = array_merge($columns, (array)$keys);
                    break;
                }
            }
        }
        return $columns;
    }

    /**
     * URI prefixes (below the admin prefix) whose next path segment is sensitive,
     * e.g. api_setting/{client_id}. The segment is masked in the logged path.
     * Value = whether to keep the first characters of a long segment: true for
     * record ids (so the record can still be traced), false for bearer
     * credentials (a partial token has no traceability value - mask it whole).
     *
     * Driven entirely by config "exment.operation_log.mask_path_prefixes" - there
     * is no hard-coded fallback, so an install that drops an entry really does
     * stop masking that url. "auth/reset" in particular carries a raw
     * password-reset token, so that entry must stay in the config block.
     *
     * @return array<string, bool>
     */
    protected static function getHidePathPrefixes(): array
    {
        $config = config('exment.operation_log.mask_path_prefixes');
        if (!is_array($config)) {
            return [];
        }

        $prefixes = [];
        foreach ($config as $prefix => $keepIdPrefix) {
            if (!is_string($prefix) || $prefix === '') {
                continue;
            }
            $prefixes[$prefix] = boolval($keepIdPrefix);
        }

        return $prefixes;
    }

    /**
     * Partially mask sensitive path segments (e.g. the client_id in
     * api_setting/{client_id}/edit) before logging.
     *
     * @param string $path request path (without leading slash)
     * @return string
     */
    public static function hidePathParams(string $path): string
    {
        foreach (static::getHidePathPrefixes() as $prefix => $keepIdPrefix) {
            // "oauth/clients" also under the API's own prefix (EXMENT_API_ROUTE_PREFIX, ISS03105)
            foreach (\Exceedone\Exment\Services\Site\RoutePrefixes::requestPatterns($prefix) as $base) {
                $path = preg_replace_callback(
                    '#^(' . preg_quote($base, '#') . '/)([^/]+)#',
                    function ($m) use ($keepIdPrefix) {
                        // fixed route words are not record ids; already-masked segments stay as-is
                        if (in_array($m[2], ['create'], true) || Str::endsWith($m[2], '***')) {
                            return $m[0];
                        }
                        // keep a short prefix for traceability - but only for record ids
                        // long enough (uuid etc.) that the prefix does not give them away
                        if ($keepIdPrefix && strlen($m[2]) > 12) {
                            return $m[1] . substr($m[2], 0, 8) . '***';
                        }
                        return $m[1] . '***';
                    },
                    $path
                );
            }
        }
        return $path;
    }

    /**
     * Apply hidePathParams() to the path part of a full url string.
     *
     * @param string $url
     * @return string
     */
    public static function hideUrlPathParams(string $url): string
    {
        $path = ltrim(parse_url($url, PHP_URL_PATH) ?: '', '/');
        if ($path === '') {
            return $url;
        }

        $maskedPath = static::hidePathParams($path);
        if ($maskedPath === $path) {
            return $url;
        }

        // Match the path without its leading slash: a relative url
        // ("admin/api_setting/{id}") has no slash to anchor on, and an absolute
        // one contains the path either way. Every occurrence is replaced, so a
        // copy of the path inside the query string is masked too.
        return str_replace($path, $maskedPath, $url);
    }
}
