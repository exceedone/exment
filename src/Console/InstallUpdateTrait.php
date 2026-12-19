<?php

namespace Exceedone\Exment\Console;

trait InstallUpdateTrait
{
    /**
     * The database of .env, reached before anything is changed. When it refuses the login (a wrong
     * DB_PASSWORD or DB_USERNAME), or cannot be reached (DB_HOST, the server down), the command
     * stops here with one clear message and the reason the database gave, instead of an uncaught
     * error with its stack trace later (migrate). $missingIsNew: a database that does not exist yet
     * is not an error (exment:install: migrate makes it).
     *
     * @return bool false: stopped (the message is written, nothing was changed)
     */
    protected function databaseReachable(bool $missingIsNew = false): bool
    {
        try {
            \DB::connection()->getPdo();
            return true;
        } catch (\Throwable $e) {
            $default = strval(config('database.default'));
            $driver = strval(config("database.connections.{$default}.driver"));
            $database = strval(config("database.connections.{$default}.database"));
            if ($missingIsNew && InstallCommand::databaseMissing($e, $driver, $database)) {
                return true;
            }
            $this->error(strval($this->getName()) . ': the database cannot be reached: ' . static::databaseErrorReason($e));
            $this->error('Nothing was changed. Check DB_* in .env (DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD) and run again.');
            return false;
        }
    }

    /**
     * The reason the database gave, on one line: the message of the innermost PDOException
     * ("SQLSTATE[HY000] [1045] Access denied for user ..."), without the "(Connection: ..., SQL: ...)"
     * Laravel adds.
     */
    public static function databaseErrorReason(\Throwable $e): string
    {
        $reason = $e;
        for ($ex = $e; $ex !== null; $ex = $ex->getPrevious()) {
            if ($ex instanceof \PDOException) {
                $reason = $ex;
            }
        }
        $message = strval(preg_replace('/\s*\(Connection: .*$/s', '', $reason->getMessage()));
        $lines = preg_split('/\R/u', trim($message));
        $line = trim(strval(is_array($lines) ? ($lines[0] ?? '') : $message));
        return $line !== '' ? $line : get_class($reason);
    }

    /**
     * The keys of Passport (the API, the MCP and the apps sign their tokens with them), as the web
     * installer makes them: without them every call of the API stops with "Invalid key supplied".
     * Made only when missing: keys already there (another server of the same site) are kept.
     * exment:install and exment:update (also the update after a restore) call it.
     */
    protected function makePassportKeys(): void
    {
        try {
            $private = \Laravel\Passport\Passport::keyPath('oauth-private.key');
            $public = \Laravel\Passport\Passport::keyPath('oauth-public.key');
            if (file_exists($private) && file_exists($public)) {
                return;
            }
            if (file_exists($private) || file_exists($public)) {
                $this->warn('Only one of the keys of the API is there (' . (file_exists($private) ? $private : $public) . '). Check it, then run: php artisan passport:keys --force');
                return;
            }
            $this->call('passport:keys');
        } catch (\Throwable $e) {
            $this->warn('The keys of the API could not be made: ' . $e->getMessage() . ' Run: php artisan passport:keys');
        }
    }

    /**
     * The database answers, asked with the short timeout of exment.db_connect_timeout before
     * anything is changed: a host that does not answer stops the command in seconds with the
     * message to check DB_* in .env, instead of after the timeout of the OS (often minutes).
     *
     * @param (\Closure(\Throwable): bool)|null $goesOn an error the command goes on with (true)
     * @return bool false: stopped, nothing changed
     */
    protected function databaseAnswers(?\Closure $goesOn = null): bool
    {
        // checked once in the command: the check while the command booted (canConnection()) is used
        $error = \Exceedone\Exment\Database\ConnectTimeout::probeOnce();
        if ($error === null) {
            return true;
        }
        if ($goesOn !== null && $goesOn($error)) {
            // the server answers (e.g. the database is not made yet: migrate makes it): what the
            // check kept is dropped, the command asks the database again
            \Exceedone\Exment\Database\ConnectTimeout::forget();
            \Exceedone\Exment\Model\System::clearRequestSession(\Exceedone\Exment\Model\Define::SYSTEM_KEY_SESSION_CAN_CONNECTION_DATABASE);
            return true;
        }
        $this->error($this->getName() . ': the database cannot be reached: ' . \Exceedone\Exment\Services\BackupRestore\SecretMasker::mask(mb_substr($error->getMessage(), 0, 500)));
        $this->error('Nothing was changed. Check DB_* in .env (and that the database server answers), then run again.');
        return false;
    }

    /**
     * Install directory.
     *
     * @var string
     */
    protected $directory = '';

    /**
     * Publish static files
     *
     * @return void
     */
    public function publishStaticFiles()
    {
        $this->call('vendor:publish', ['--provider' => \Exceedone\Exment\ExmentServiceProvider::class, '--tag' => 'open-admin-lang-exment', '--force' => true]);
        $this->call('vendor:publish', ['--provider' => \Exceedone\Exment\ExmentServiceProvider::class, '--tag' => 'open-admin-assets-exment', '--force' => true]);
        $this->call('vendor:publish', ['--provider' => \Exceedone\Exment\ExmentServiceProvider::class, '--tag' => 'public', '--force' => true]);
        $this->call('vendor:publish', ['--provider' => \Exceedone\Exment\ExmentServiceProvider::class, '--tag' => 'views_vendor', '--force' => true]);

        // not force
        $this->call('vendor:publish', ['--provider' => \Exceedone\Exment\ExmentServiceProvider::class, '--tag' => 'lang_vendor']);
    }

    /**
     * Create routes file.
     *
     * @return void
     */
    protected function createExmentBootstrapFile()
    {
        $this->directory = config('exment.directory');

        $this->makeExmentDir();

        $file = path_join($this->directory, 'bootstrap.php');

        if (\File::exists($file)) {
            return;
        }

        $contents = $this->getExmentStub('bootstrap');

        // @phpstan-ignore-next-line
        $this->laravel['files']->put($file, $contents);
        $this->line('<info>Bootstrap file was created:</info> '.str_replace(base_path(), '', $file));
    }

    /**
     * Get stub contents.
     *
     * @param string $name
     *
     * @return string
     */
    protected function getExmentStub($name)
    {
        // @phpstan-ignore-next-line
        return $this->laravel['files']->get(path_join(__DIR__, "stubs", "$name.stub"));
    }

    /**
     * Make new directory.
     *
     * @param string $path
     */
    // @phpstan-ignore-next-line
    protected function makeExmentDir($path = '')
    {
        $dirpath = $this->directory;

        if (\File::exists($dirpath)) {
            return;
        }

        // @phpstan-ignore-next-line
        $this->laravel['files']->makeDirectory($dirpath, 0755, true, true);
    }
}
