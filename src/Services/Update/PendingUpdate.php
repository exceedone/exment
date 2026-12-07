<?php

namespace Exceedone\Exment\Services\Update;

/**
 * The migrations not run yet: the files of Exment and of the application were replaced (a zip, or
 * composer update) and nobody has run `php artisan exment:update`. The dashboard then tells the
 * system administrators, with a button that runs the update (SystemController::runUpdate()), so that
 * nobody has to run the command on the server.
 */
class PendingUpdate
{
    /**
     * The names of the migrations not run yet (the paths migrate reads: the application's and
     * Exment's). Empty when they cannot be read (no table of the migrations: not installed).
     *
     * @return array<int, string>
     */
    public static function migrations(): array
    {
        try {
            $migrator = app('migrator');
            if (!$migrator->repositoryExists()) {
                return [];
            }
            $paths = array_merge([database_path('migrations')], $migrator->paths());
            $files = $migrator->getMigrationFiles($paths);
            $ran = array_flip($migrator->getRepository()->getRan());
            return array_values(array_filter(array_keys($files), fn ($name) => !isset($ran[$name])));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Whether an update is waiting.
     */
    public static function waiting(): bool
    {
        return count(static::migrations()) > 0;
    }

    /**
     * The update, as `php artisan exment:update --force` (UpdateService: the site in maintenance
     * meanwhile). True when it went through.
     */
    public static function run(): bool
    {
        try {
            UpdateService::update(['maintenance' => true, 'backup' => false, 'publish' => true]);
        } catch (\Throwable $e) {
            \Log::error('The update from the dashboard failed.', ['exception' => $e]);
            return false;
        }
        return !static::waiting();
    }
}
