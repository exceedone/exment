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
     * meanwhile), with a backup first (named "before-update-<time>", on the backup page): when the
     * backup fails, nothing is updated. A server that cannot make a backup is told, and updated.
     *
     * @return array{ok: bool, backup: string, backup_name: string|null, backup_note: string|null}
     *     backup: "taken", "skipped" (backup_note says why), "failed" (nothing updated) or "off"
     */
    public static function run(): array
    {
        $name = 'before-update-' . date('YmdHis');
        try {
            $result = UpdateService::update(['maintenance' => true, 'backup' => true, 'backup_name' => $name, 'publish' => true]);
        } catch (\Exceedone\Exment\Exceptions\BackupFailedException $e) {
            \Log::error('The update from the dashboard stopped: the backup before it failed.', ['exception' => $e]);
            return ['ok' => false, 'backup' => 'failed', 'backup_name' => null, 'backup_note' => $e->getMessage()];
        } catch (\Throwable $e) {
            \Log::error('The update from the dashboard failed.', ['exception' => $e]);
            return ['ok' => false, 'backup' => 'off', 'backup_name' => null, 'backup_note' => null];
        }
        return ['ok' => !static::waiting()] + $result;
    }

    /**
     * What to tell after run(), as one message: whether the update is done, and the backup taken
     * first (its name, to go back with) or why there is none.
     *
     * @param array{ok: bool, backup: string, backup_name: string|null, backup_note: string|null} $result
     * @return array{0: string, 1: string, 2: string} the kind ("success" or "error"), the title, the message
     */
    public static function report(array $result): array
    {
        if ($result['backup'] === 'failed') {
            // the backup before the update failed: nothing was updated
            return ['error', strval(exmtrans('system.pending_update_title')), strval(exmtrans('system.pending_update_backup_failed'))];
        }
        $backup = '';
        if ($result['backup'] === 'taken') {
            $backup = strval(exmtrans('system.pending_update_backup_taken', ['name' => strval($result['backup_name'])]));
        } elseif ($result['backup'] === 'skipped') {
            $backup = strval(exmtrans('system.pending_update_backup_skipped', ['reason' => strval($result['backup_note'])]));
        }
        if ($result['ok']) {
            return ['success', strval(exmtrans('system.pending_update_done')), $backup];
        }
        return ['error', strval(exmtrans('system.pending_update_title')), trim(strval(exmtrans('system.pending_update_failed')) . ' ' . $backup)];
    }
}
