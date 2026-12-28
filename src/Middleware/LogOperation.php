<?php

namespace Exceedone\Exment\Middleware;

use Exceedone\Exment\Enums\SystemTableName;
use Encore\Admin\Middleware\LogOperation as BaseLogOperation;
use Encore\Admin\Auth\Database\OperationLog as OperationLogModel;
use Illuminate\Http\Request;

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
                'path'    => substr($request->path(), 0, 255),
                'method'  => $request->method(),
                'ip'      => $request->getClientIp(),
                // masked in the array, before it becomes a text: a value with a quotation mark is masked whole
                'input'   => json_encode(static::maskInputArray((array)$request->input(), $request->path())),
            ];

            try {
                OperationLogModel::create($log);
            } catch (\Exception $exception) {
                // pass
            }
        }

        return $next($request);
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

        return parent::inExceptArray($request);
    }

    /**
     * Replace passwords with stars in operation log (a text of JSON).
     * @see https://github.com/z-song/laravel-admin/issues/625
     *
     * @param string $stringToLog
     * @return string
     */
    protected function hidePasswords($stringToLog)
    {
        $json = json_decode(strval($stringToLog), true);
        if (is_array($json)) {
            return strval(json_encode(static::maskInputArray($json, '')));
        }
        // not an object of JSON: the whole value of a name, with its escaped characters (\" too)
        $columns = implode('|', array_map(function ($column) {
            return preg_quote($column, '#');
        }, static::getHideColumns()));
        return strval(preg_replace('#("(' . $columns . ')"\s*:\s*")((?:[^"\\\\]|\\\\.)*)"#s', '\1***"', strval($stringToLog)));
    }

    /**
     * The input of a request, for the log: every value whose name is a secret becomes "***", in arrays too (a secret
     * that is itself an array is masked whole).
     *
     * @param array<mixed> $data
     * @param string $path the path of the request (Request::path())
     * @return array<mixed>
     */
    public static function maskInputArray(array $data, string $path): array
    {
        return static::maskArrayRecursive($data, static::getHideColumnsByPath($path));
    }

    /**
     * @param array<mixed> $data
     * @param array<int, string> $columns
     * @return array<mixed>
     */
    protected static function maskArrayRecursive(array $data, array $columns): array
    {
        foreach ($data as $key => $value) {
            if (in_array(strval($key), $columns, true)) {
                $data[$key] = '***';
            } elseif (is_array($value)) {
                $data[$key] = static::maskArrayRecursive($value, $columns);
            }
        }
        return $data;
    }

    /**
     * The names masked on every page, and those of the page of the path.
     *
     * @return array<int, string>
     */
    public static function getHideColumnsByPath(string $path): array
    {
        $columns = static::getHideColumns();
        $path = trim($path, '/');
        foreach (static::getHideColumnsByUri() as $pattern => $names) {
            if ($path !== '' && \Illuminate\Support\Str::is(trim(admin_base_path($pattern), '/'), $path)) {
                $columns = array_merge($columns, $names);
            }
        }
        return array_values(array_unique($columns));
    }

    /**
     * The names that are secrets on one page only (below the admin prefix, "*" a wildcard): elsewhere a column of a
     * table may have the same name, and its value stays in the log.
     *
     * @return array<string, array<int, string>>
     */
    public static function getHideColumnsByUri(): array
    {
        return [
            // the secret and the API key of an API client
            'api_setting*' => ['secret', 'client_api_key'],
            // the token of OAuth (the address of the token too): the secret of the client, the API key
            'oauth/*' => ['client_secret', 'api_key'],
            // the token of the mail "reset the password"
            'auth/reset*' => ['token'],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function getHideColumns(): array
    {
        return [
            'password',
            'password_confirmation',
            'current_password',
            '_token',
            'verify_code',
            'access_token',
            'refresh_token',
            // the secrets of the settings pages: the passwords of the mail server and of the database of a plugin, the key
            // and the password of the CRUD API of a plugin, the private key of SAML, the secrets of OAuth and of reCAPTCHA,
            // the address of the webhook of a notification
            'system_mail_password',
            'custom_password',
            'crud_auth_key',
            'crud_auth_password',
            'saml_sp_privatekey',
            'oauth_client_secret',
            'recaptcha_secret_key',
            'webhook_url',
        ];
    }
}
