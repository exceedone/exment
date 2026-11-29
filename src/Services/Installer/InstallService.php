<?php

namespace Exceedone\Exment\Services\Installer;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\InitializeStatus;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\CustomTable;

/**
 *
 */
class InstallService
{
    /**
     * The reason of a failed database connection, to show on the setup page
     * and to log: the first line of the message (e.g. "SQLSTATE[HY000] [2002]
     * Connection refused"), without the password typed, at most 300 characters.
     */
    public static function connectionErrorReason(\Throwable $ex, ?string $password = null): string
    {
        $message = trim(strtok($ex->getMessage(), "\n") ?: '');
        if (!is_nullorempty($password)) {
            $message = str_replace(strval($password), '********', $message);
        }
        return mb_strimwidth($message, 0, 300, '...');
    }

    // @phpstan-ignore-next-line
    public static function index()
    {
        static::setSettingTmp();
        $status = static::getStatus();

        // an installed site: only the first setup (/initialize) is left, never the install steps
        if ($status != InitializeStatus::INITIALIZE) {
            InstalledState::refuseIfInstalled();
        }

        if (($response = static::redirect($status)) instanceof \Illuminate\Http\RedirectResponse) {
            return $response;
        }

        // the first setup waits for the setup token too, when the server asks for one (SetupToken):
        // nothing of it is shown or saved before the token is given, by a GET or by a POST
        if ($status == InitializeStatus::INITIALIZE && !SetupToken::passed()) {
            return (new SetupTokenForm())->index();
        }

        $form = static::getForm($status);

        return $form->index();
    }

    // @phpstan-ignore-next-line
    public static function post()
    {
        static::setSettingTmp();
        $status = static::getStatus();

        // an installed site: only the first setup (/initialize) is left, never the install steps
        if ($status != InitializeStatus::INITIALIZE) {
            InstalledState::refuseIfInstalled();
        }

        if (($response = static::redirect($status)) instanceof \Illuminate\Http\RedirectResponse) {
            return $response;
        }

        // the first setup waits for the setup token too, when the server asks for one (SetupToken):
        // nothing of it is shown or saved before the token is given, by a GET or by a POST
        if ($status == InitializeStatus::INITIALIZE && !SetupToken::passed()) {
            return (new SetupTokenForm())->post();
        }

        $form = static::getForm($status);

        return $form->post();
    }

    // @phpstan-ignore-next-line
    public static function getStatus()
    {
        static::setSettingTmp();

        // the install of the last step is going on (InstallRunner): its progress. The session
        // does not tell: it is a new one after the key of the application is made.
        if (InstallRunner::inProgress()) {
            return InitializeStatus::INSTALLING;
        }

        // Hoist session status so we can use it in the shortcut check below.
        $status = static::getInitializeStatus();

        // Only shortcut to INITIALIZE when no install-wizard session is active.
        // If $status is not null the user is mid-install; taking the shortcut here
        // would redirect to /initialize while .env still has the old (wrong) credentials,
        // causing an infinite redirect loop between /install and /initialize.
        if (is_null($status) && \ExmentDB::canConnection() && \Schema::hasTable(SystemTableName::SYSTEM) && CustomTable::count() > 0) {
            return InitializeStatus::INITIALIZE;
        }

        // a setup token is asked (SetupToken): every step waits for it on the first page
        if (!SetupToken::passed()) {
            return InitializeStatus::LANG;
        }

        if (is_null($status)) {
            return InitializeStatus::LANG;
        }

        // if (!\ExmentDB::canConnection()) {
        //     return InitializeStatus::DATABASE;
        // }

        if ($status == InitializeStatus::LANG) {
            return InitializeStatus::DATABASE;
        }

        if ($status == InitializeStatus::DATABASE) {
            return InitializeStatus::SYSTEM_REQUIRE;
        }

        if (!\ExmentDB::canConnection() || !\Schema::hasTable(SystemTableName::SYSTEM) || CustomTable::count() == 0) {
            return InitializeStatus::INSTALLING;
        }

        if ($status == InitializeStatus::SYSTEM_REQUIRE) {
            return InitializeStatus::INSTALLING;
        }

        static::forgetInitializeStatus();

        return InitializeStatus::INITIALIZE;
    }

    // @phpstan-ignore-next-line
    public static function redirect($status)
    {
        $isInstallPath = collect(explode('/', request()->getRequestUri()))->last() == 'install';
        switch ($status) {
            case InitializeStatus::LANG:
                if (!$isInstallPath) {
                    return redirect(admin_url('install'));
                }
                return new LangForm();
            case InitializeStatus::DATABASE:
                if (!$isInstallPath) {
                    return redirect(admin_url('install'));
                }
                return new DatabaseForm();
            case InitializeStatus::SYSTEM_REQUIRE:
                if (!$isInstallPath) {
                    return redirect(admin_url('install'));
                }
                return new SystemRequireForm();
            case InitializeStatus::INSTALLING:
                if (!$isInstallPath) {
                    return redirect(admin_url('install'));
                }
                return new InstallingForm();
            case InitializeStatus::INITIALIZE:
                if ($isInstallPath) {
                    return redirect(admin_url('initialize'));
                }
                return new InitializeForm();
        }
    }

    // @phpstan-ignore-next-line
    public static function getForm($status)
    {
        switch ($status) {
            case InitializeStatus::LANG:
                return new LangForm();
            case InitializeStatus::DATABASE:
                return new DatabaseForm();
            case InitializeStatus::SYSTEM_REQUIRE:
                return new SystemRequireForm();
            case InitializeStatus::INSTALLING:
                return new InstallingForm();
            case InitializeStatus::INITIALIZE:
                return new InitializeForm();
        }

        return new InitializeForm();
    }

    // @phpstan-ignore-next-line
    public static function getInitializeStatus()
    {
        return session(Define::SYSTEM_KEY_SESSION_INITIALIZE);
    }

    // @phpstan-ignore-next-line
    public static function setInitializeStatus($status)
    {
        session([Define::SYSTEM_KEY_SESSION_INITIALIZE => $status]);
    }

    // @phpstan-ignore-next-line
    public static function forgetInitializeStatus()
    {
        session()->forget(Define::SYSTEM_KEY_SESSION_INITIALIZE);
    }



    // @phpstan-ignore-next-line
    public static function setInputParams(array $inputs)
    {
        $session_inputs = session(Define::SYSTEM_KEY_SESSION_INITIALIZE_INPUTS, []);
        foreach ($inputs as $key => $input) {
            $session_inputs[$key] = $input;
        }
        session([Define::SYSTEM_KEY_SESSION_INITIALIZE_INPUTS => $session_inputs]);
    }

    // @phpstan-ignore-next-line
    public static function getInputParams(): array
    {
        return session(Define::SYSTEM_KEY_SESSION_INITIALIZE_INPUTS, []);
    }

    // @phpstan-ignore-next-line
    public static function forgetInputParams()
    {
        session()->forget(Define::SYSTEM_KEY_SESSION_INITIALIZE_INPUTS);
    }


    /**
     * input parameters info tmp
     *
     * @return void
     */
    public static function setSettingTmp()
    {
        $inputs = static::getInputParams();
        //// set from env
        if (!is_null($env = array_get($inputs, 'APP_LOCALE'))) {
            \App::setLocale($env);
        }
        if (!is_null($env = array_get($inputs, 'APP_TIMEZONE'))) {
            \Config::set('app.timezone', $env);
            date_default_timezone_set($env);
        }

        ////// set db setting
        // set database.default
        $val = array_get($inputs, 'DB_CONNECTION');
        if (!is_nullorempty($val)) {
            \Config::set("database.default", $val);
        }
        $database_default = config('database.default', 'mysql');
        $config_keyname = "database.connections.$database_default";
        $database_connection = config($config_keyname);
        $hasDbSetting = false;

        foreach (DatabaseForm::settings as $s) {
            $db_input = array_get($inputs, 'DB_' . strtoupper($s));
            if (\is_nullorempty($db_input)) {
                continue;
            }
            \Config::set("{$config_keyname}.{$s}", $db_input);
            $hasDbSetting = true;
        }

        if ($hasDbSetting) {
            try {
                \DB::reconnect();
            } catch (\Exception $ex) {
            }
        }
    }
}
