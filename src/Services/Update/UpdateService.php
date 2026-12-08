<?php

namespace Exceedone\Exment\Services\Update;

use Exceedone\Exment\Services\BackupRestore\Backup;
use Exceedone\Exment\Exceptions\BackupRestoreCheckException;
use Exceedone\Exment\Exceptions\BackupRestoreNotSupportedException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * System update service: maintenance mode, backup and exment:update.
 * The packages themselves are updated with composer before this.
 */
class UpdateService
{
    /**
     * @param array<string, mixed> $options maintenance, backup, publish (bool); output (OutputInterface|null: where exment:update writes); backup_name (string|null: the name of the backup file, without .zip)
     * @return array{backup: string, backup_name: string|null, backup_note: string|null} backup: "taken", "skipped" (this server cannot make one: backup_note says why) or "off"
     * @throws \Exceedone\Exment\Exceptions\BackupFailedException when the backup fails (the update is not run)
     */
    public static function update(array $options = []): array
    {
        \Exment::setTimeLimitLong();

        $options = array_merge([
            'maintenance' => true, // whether execute maintenance
            'backup' => true, // whether execute backup
            'publish' => true, // whether execute publish(update)
            'output' => null, // where exment:update writes (its notices)
            'backup_name' => null, // the name of the backup file (null: the time)
        ], $options);

        $result = ['backup' => 'off', 'backup_name' => null, 'backup_note' => null];
        try {
            if (boolval($options['maintenance'])) {
                \Artisan::call('down');
            }

            if (boolval($options['backup'])) {
                $name = is_string($options['backup_name']) && $options['backup_name'] !== '' ? $options['backup_name'] : null;
                $note = static::callBackup($name);
                $result = isset($note)
                    ? ['backup' => 'skipped', 'backup_name' => null, 'backup_note' => $note]
                    : ['backup' => 'taken', 'backup_name' => $name, 'backup_note' => null];
            }

            if (boolval($options['publish'])) {
                static::callPublish($options['output'] instanceof OutputInterface ? $options['output'] : null);
            }
        } finally {
            if (boolval($options['maintenance'])) {
                \Artisan::call('up');
            }
        }
        return $result;
    }


    /**
     * The backup before an update. A server that cannot make a backup (no mysqldump, a database
     * not supported) gives the reason, and the update goes on; a backup that fails throws.
     *
     * @param string|null $name the name of the backup file (without .zip); null: the time
     * @return string|null null: taken; else why this server could not make one
     * @throws \Exceedone\Exment\Exceptions\BackupFailedException when the backup fails
     */
    public static function callBackup(?string $name = null): ?string
    {
        $backup = new Backup();

        // check backup execute
        try {
            $backup->check();
            $code = $backup->setFileName($name)->initBackupRestore($name)->execute();
            // the files could not be copied (it says so without throwing): not a backup to trust
            if (intval($code) !== 0) {
                throw new \Exceedone\Exment\Exceptions\BackupFailedException(strval(exmtrans('backup.message.backup_error')));
            }
            return null;
        } catch (BackupRestoreNotSupportedException $ex) {
            return $ex->getMessage() !== '' ? $ex->getMessage() : 'not supported';
        } catch (BackupRestoreCheckException $ex) {
            return $ex->getMessage() !== '' ? $ex->getMessage() : 'not possible on this server';
        } finally {
            $backup->diskService()->deleteTmpDirectory();
        }
    }

    /**
     * @param OutputInterface|null $output where exment:update writes (its notices), null: nowhere
     * @return void
     */
    public static function callPublish(?OutputInterface $output = null)
    {
        // the administrator chose the update: the database is updated also on a production site
        \Artisan::call('exment:update', ['--force' => true], $output);
    }
}
