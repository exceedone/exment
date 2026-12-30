<?php

namespace Exceedone\Exment\Services\Installer;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Enums\DatabaseType;
use Exceedone\Exment\Enums\InitializeStatus;

/**
 *
 */
class DatabaseForm
{
    use EnvTrait;

    // @phpstan-ignore-next-line
    protected $database_default = null;

    /**
     * The reason of the last failed connection (InstallService::connectionErrorReason), or null.
     *
     * @var string|null
     */
    protected $connection_error = null;

    public const settings = [
        'connection',
        'host',
        'port',
        'database',
        'username',
        'password',
    ];

    // @phpstan-ignore-next-line
    public function index()
    {
        $database_default = config('database.default', 'mysql');
        $database_connection = config("database.connections.$database_default");

        $args = [
            'connection_options' => Define::DATABASE_TYPE,
            'connection_default' => $database_default,
        ];

        foreach (static::settings as $s) {
            $args[$s] = array_get($database_connection, $s);
        }
        // the password is never sent back to the browser: only whether one is set
        $args['password_set'] = !is_nullorempty(array_get($database_connection, 'password'));
        $args['password'] = null;

        return view('exment::install.database', $args);
    }

    // @phpstan-ignore-next-line
    public function post()
    {
        // the installer does not run again on an installed site
        InstalledState::refuseIfInstalled();

        $request = request();

        // an empty password keeps the one already set (the .env, or the one entered before), but only
        // for the same server, database and user: the password is never sent to another server
        $current = (array) config('database.connections.' . strval($request->get('connection')), []);
        $request->merge(['password' => static::passwordToUse($request->get('password'), static::currentPasswordFor($request->all(), $current))]);

        $rules = [];
        foreach (static::settings as $s) {
            if ($s == 'password') {
                continue;
            }

            $rules[$s] = 'required';
        }

        $validation = \Validator::make($request->all(), $rules);
        if ($validation->fails()) {
            return back()->withInput($request->except('password'))->withErrors($validation);
        }

        if (($result = $this->checkPhpVersion()) !== true) {
            return back()->withInput($request->except('password'))->withErrors([
                'database_canconnection' => $result,
            ]);
        }

        if (($result = DatabaseRequirement::prefixRefused(strval($request->get('connection')))) !== null) {
            return back()->withInput($request->except('password'))->withErrors([
                'database_canconnection' => $result,
            ]);
        }

        if (!$this->canDatabaseConnection($request)) {
            $message = exmtrans('install.error.database_canconnection');
            if (!is_nullorempty($this->connection_error)) {
                $message .= ' (' . $this->connection_error . ')';
            }
            return back()->withInput($request->except('password'))->withErrors([
                'database_canconnection' => $message,
            ]);
        }

        if (($result = $this->checkDatabaseMatch()) !== true) {
            return back()->withInput($request->except('password'))->withErrors([
                'database_canconnection' => $result,
            ]);
        }

        if (($result = $this->checkDatabaseVersion()) !== true) {
            return back()->withInput($request->except('password'))->withErrors([
                'database_canconnection' => $result,
            ]);
        }

        $inputs = [];
        foreach (static::settings as $s) {
            $inputs['DB_' . strtoupper($s)] = $request->get($s);
        }


        // try {
        //     $this->setEnv($inputs);
        // } catch (\Exception $ex) {
        //     return back()->withInput()->withErrors([
        //         'database_canconnection' => exmtrans('install.error.cannot_write_env'),
        //     ]);
        // }

        InstallService::setInputParams($inputs);
        InstallService::setInitializeStatus(InitializeStatus::DATABASE);

        // \Artisan::call('cache:clear');
        // \Artisan::call('config:clear');

        return redirect(admin_url('install'));
    }

    /**
     * The password already set, when the host, the port, the database and the user entered are the
     * ones it was set for; else null (a changed one: the password is not given to it).
     *
     * @param array<string, mixed> $entered
     * @param array<string, mixed> $current the connection already set (config database.connections.*)
     */
    public static function currentPasswordFor(array $entered, array $current): ?string
    {
        foreach (['host', 'port', 'database', 'username'] as $key) {
            if (trim(strval(array_get($entered, $key))) !== trim(strval(array_get($current, $key)))) {
                return null;
            }
        }
        $password = array_get($current, 'password');
        return is_null($password) ? null : strval($password);
    }

    /**
     * The password to use: the one entered, or, when the field is left empty, the one already set.
     */
    public static function passwordToUse(mixed $entered, mixed $current): ?string
    {
        if (!is_nullorempty($entered)) {
            return strval($entered);
        }
        if (is_nullorempty($current)) {
            return is_null($entered) ? null : strval($entered);
        }
        return strval($current);
    }

    /**
     * Check Database Connection
     *
     * @param \Illuminate\Http\Request $request
     * @return boolean is connect database
     */
    protected function canDatabaseConnection($request)
    {
        $inputs = $request->all(static::settings);
        // check connection
        $database_default = $inputs['connection'];
        $this->database_default = $database_default;

        $newConfig = config("database.connections.$database_default");
        $newConfig = array_merge($newConfig, $inputs);

        // set config
        config(["database.connections.$database_default" => $newConfig]);

        try {
            $this->connection()->disconnect();
            $this->connection()->reconnect();
            if (!$this->connection()->canConnection()) {
                $this->connection()->getPdo();
            }
        } catch (\Throwable $exception) {
            $this->connection_error = InstallService::connectionErrorReason($exception, array_get($inputs, 'password'));
            \Log::warning('Exment install: the database connection failed: ' . $this->connection_error);
            return false;
        }

        return $this->connection()->canConnection();
    }

    /**
     * Check database minimum version.
     *
     * @return bool|string if true, success, if false, return message.
     */
    protected function checkDatabaseVersion()
    {
        $version = $this->connection()->getVersion();

        $database_version = Define::DATABASE_VERSION[$this->database_default];

        // check min
        if (version_compare($version, $database_version['min']) >= 0) {
            return true;
        }

        $errorMessage = exmtrans('install.error.not_require_database_version_min', [
            'min' => $database_version['min'],
            'database' => Define::DATABASE_TYPE[$this->database_default],
            'current' => $version
        ]);

        return $errorMessage;
    }

    /**
     * Check database mariadb and mysql mistake/
     *
     * @return bool|string if true, success, if false, return message.
     */
    protected function checkDatabaseMatch()
    {
        switch ($this->database_default) {
            case DatabaseType::SQLSRV:
                return true;
            case DatabaseType::MYSQL:
                if (!$this->connection()->isMariaDB() === true) {
                    return true;
                }
                $current = Define::DATABASE_TYPE[DatabaseType::MARIADB];
                $select = Define::DATABASE_TYPE[DatabaseType::MYSQL];
                break;
            case DatabaseType::MARIADB:
                if ($this->connection()->isMariaDB() === true) {
                    return true;
                }
                $current = Define::DATABASE_TYPE[DatabaseType::MYSQL];
                $select = Define::DATABASE_TYPE[DatabaseType::MARIADB];
                break;
        }
        return exmtrans('install.error.mistake_mysql_mariadb', [
            'database' => $current ?? null,
            'database_select' => $select ?? null,
        ]);
    }

    /**
     * Check PHP version
     *
     * @return bool|string if true, success, if false, return message.
     */
    protected function checkPhpVersion()
    {
        $version = phpversion();

        $errorMessage = exmtrans('install.error.not_require_php_version', [
            'min' => Define::PHP_VERSION[0],
            'max' => Define::PHP_VERSION[1],
            'current' => $version
        ]);
        if (version_compare($version, Define::PHP_VERSION[0]) < 0) {
            return $errorMessage;
        }
        if (version_compare($version, Define::PHP_VERSION[1]) >= 0) {
            return $errorMessage;
        }
        return true;
    }

    // @phpstan-ignore-next-line
    protected function connection()
    {
        return \DB::connection($this->database_default);
    }
}
