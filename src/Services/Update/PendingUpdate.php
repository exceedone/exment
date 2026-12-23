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
     * Whether the person may run the update from the screen (and see that it is waiting). The rule of the backup
     * (BackupController::denyUnlessSystem()): with the roles, the permission of the system; without the roles,
     * where everybody who logs in passes the pages, only the system administrators of the settings.
     */
    public static function mayRun(?\Exceedone\Exment\Model\LoginUser $user): bool
    {
        if (!isset($user)) {
            return false;
        }
        return boolval(\Exceedone\Exment\Model\System::permission_available())
            ? boolval($user->hasPermission(\Exceedone\Exment\Enums\Permission::SYSTEM))
            : boolval($user->isAdministrator());
    }

    /**
     * A site without the roles and with no system administrator in the settings: nobody may run the update from the
     * screen, and the notice tells everybody how to go on.
     */
    public static function noAdministrator(): bool
    {
        return !boolval(\Exceedone\Exment\Model\System::permission_available())
            && count(array_filter((array) \Exceedone\Exment\Model\System::system_admin_users())) === 0;
    }

    /**
     * Whether an update is waiting.
     */
    public static function waiting(): bool
    {
        return count(static::migrations()) > 0;
    }

    /**
     * Why the update cannot run on this site, or null: the database is older than this version
     * needs (exment:update stops on it). Checked before the button is shown, and before the backup.
     */
    public static function blocked(): ?string
    {
        return \Exceedone\Exment\Services\Installer\DatabaseRequirement::tooOld();
    }

    /**
     * The update, as `php artisan exment:update --force` (UpdateService: the site in maintenance
     * meanwhile), with a backup first (named "before-update-<time>", on the backup page): when the
     * backup fails, nothing is updated. A server that cannot make a backup is told, and updated.
     * A database too old: nothing is done (no backup either), and the reason is given. When
     * exment:update fails, what it wrote is kept in the log, and its last lines are the reason.
     *
     * @return array{ok: bool, backup: string, backup_name: string|null, backup_note: string|null, reason?: string|null, blocked?: bool}
     *     backup: "taken", "skipped" (backup_note says why), "failed" (nothing updated) or "off";
     *     reason: why the update failed; blocked: nothing was done (the database is too old)
     */
    public static function run(): array
    {
        if (($blocked = static::blocked()) !== null) {
            return ['ok' => false, 'backup' => 'off', 'backup_name' => null, 'backup_note' => null, 'reason' => $blocked, 'blocked' => true];
        }
        $name = 'before-update-' . date('YmdHis');
        $output = new \Symfony\Component\Console\Output\BufferedOutput();
        try {
            $result = UpdateService::update(['maintenance' => true, 'backup' => true, 'backup_name' => $name, 'publish' => true, 'output' => $output]);
        } catch (\Exceedone\Exment\Exceptions\BackupFailedException $e) {
            \Log::error('The update from the dashboard stopped: the backup before it failed.', ['exception' => $e]);
            return ['ok' => false, 'backup' => 'failed', 'backup_name' => null, 'backup_note' => $e->getMessage()];
        } catch (\Exceedone\Exment\Exceptions\DatabaseTooOldException $e) {
            return ['ok' => false, 'backup' => 'off', 'backup_name' => null, 'backup_note' => null, 'reason' => $e->getMessage(), 'blocked' => true];
        } catch (\Throwable $e) {
            \Log::error('The update from the dashboard failed.', ['exception' => $e, 'output' => $output->fetch()]);
            return ['ok' => false, 'backup' => 'off', 'backup_name' => null, 'backup_note' => null, 'reason' => $e->getMessage()];
        }
        $code = intval($result['publish_code'] ?? 0);
        unset($result['publish_code']);
        $ok = $code === 0 && !static::waiting();
        if ($ok) {
            return ['ok' => true] + $result;
        }
        $written = $output->fetch();
        \Log::error('The update from the dashboard failed.', ['exit_code' => $code, 'output' => $written]);
        return ['ok' => false, 'reason' => static::reasonOf($written)] + $result;
    }

    /**
     * The reason in what exment:update wrote: its last lines (the error is written last).
     */
    public static function reasonOf(string $written): ?string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $written) ?: []), fn ($line) => $line !== ''));
        if (count($lines) === 0) {
            return null;
        }
        $reason = implode(' ', array_slice($lines, -3));
        return mb_strlen($reason) > 500 ? '…' . mb_substr($reason, -500) : $reason;
    }

    /**
     * What to tell after run(), as one message: whether the update is done, and the backup taken
     * first (its name, to go back with) or why there is none.
     *
     * @param array{ok: bool, backup: string, backup_name: string|null, backup_note: string|null, reason?: string|null, blocked?: bool} $result
     * @return array{0: string, 1: string, 2: string} the kind ("success" or "error"), the title, the message
     */
    public static function report(array $result): array
    {
        if (boolval($result['blocked'] ?? false)) {
            // the database is too old: nothing was done, not even the backup
            return ['error', strval(exmtrans('system.pending_update_title')), trim(strval($result['reason'] ?? '') . ' ' . strval(exmtrans('system.pending_update_database_too_old')))];
        }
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
        $reason = isset($result['reason']) && $result['reason'] !== '' ? strval(exmtrans('system.pending_update_failed_reason', ['reason' => $result['reason']])) : '';
        return ['error', strval(exmtrans('system.pending_update_title')), trim(strval(exmtrans('system.pending_update_failed')) . ' ' . $reason . ' ' . $backup)];
    }
}
