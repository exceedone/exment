<?php

namespace Exceedone\Exment\Services\BackupRestore;

use Exceedone\Exment\Database\MySqlConnection;
use Exceedone\Exment\Database\View;
use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Services\CoreExtensions;
use Exceedone\Exment\Services\Installer\EnvTrait;
use Exceedone\Exment\Services\ZipService;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Define;
use File;

class Restore
{
    use BackupRestoreTrait;
    use EnvTrait;

    /**
     * Whether the last restore skipped the backup's config files.
     *
     * @var bool
     */
    protected $configSkipped = false;

    /**
     * Whether the last restore was of a backup whose table definition is cut short.
     *
     * @var bool
     */
    protected $definitionCutShort = false;

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
    }

    /**
     * Get restore target list
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    public function list(): array
    {
        $disk = $this->disk();

        // get all archive files
        // @phpstan-ignore-next-line
        $files = array_filter($disk->files('list'), function ($file) {
            return preg_match('/list\/.+\.zip$/i', $file);
        });
        // edit table row data
        $rows = [];
        foreach ($files as $file) {
            $rows[] = [
                'file_key' => pathinfo($file, PATHINFO_FILENAME),
                'file_name' => mb_basename($file),
                'file_size' => bytesToHuman($disk->size($file)),
                'created' => date("Y/m/d H:i:s", $disk->lastModified($file))
            ];
        }

        return $rows;
    }

    /**
     * Execute restore.
     *
     * @param $file string|null target file
     * @param bool|null $tmp if 1, unzip and restore
     * @return int
     * @throws \Exception
     */
    // @phpstan-ignore-next-line
    public function execute($file = null, ?bool $tmp = null)
    {
        $this->configSkipped = false;
        $this->definitionCutShort = false;

        try {
            \Artisan::call('down');

            // check backup execute
            \ExmentDB::checkBackup();

            // unzip backup file
            $this->unzipFile($file, $tmp);

            // before anything is changed: every file to import has data, and the client connects
            \ExmentDB::checkRestore($this->diskService->tmpDiskItem()->dirFullPath());
            $this->definitionCutShort = $this->hasDefinitionCutShort();

            $result = 0;

            // the rules of an application before the database is replaced (CoreExtensions::addRestoreRule)
            $this->runRestoreRules('before');

            // restore table definition
            $this->restoreDatabase();

            // import tsv file to table
            $this->importTsv();

            // copy directory to temporary folder
            if (!$this->copyFiles()) {
                $result = -1;
            }

            // copy env
            $this->updateEnv();

            $this->runRestoreRules('after');

            // Everything cached so far describes rows that no longer exist, and the migrations
            // below read Exment's own models - clear before, and again after, so the caller
            // starts from a clean cache whichever way the migration step goes.
            System::clearCache();

            if (!$this->migrateToCurrentSchema()) {
                $result = -1;
            }

            // after migrate: the views read the columns of the current schema
            if (!$this->rebuildViews()) {
                $result = -1;
            }

            // here: the log files of the backup replace the log (copyFiles())
            if ($this->definitionCutShort) {
                \Log::warning('Restore: the table definition of the backup is cut short (no "-- Dump completed"): the tables it does not have were kept, and their data was loaded into them.');
            }

            System::clearCache();

            return $result;
        } catch (\Exception $e) {
            throw $e;
        } finally {
            \Artisan::call('up');
            $this->diskService->deleteTmpDirectory();
        }
    }


    /**
     * Bring the restored schema up to the version the running code expects.
     *
     * restoreDatabase() replays the backup's table definitions, so after a restore the schema
     * is whatever it was on the day of the backup while the application code is still current.
     * Every column, index and table added since then is gone, and the code that needs them
     * fails at runtime - often quietly, because callers tend to catch the SQL error and skip
     * the feature rather than stop. That is not a restore succeeding; it is a restore leaving
     * the tenant broken.
     *
     * The restore also rolls back the migrations table (backupDatabase() dumps every table
     * \Schema::getTableListing() reports, that one included), which is what makes a plain
     * `migrate` the right repair and not a heavy-handed one: it replays exactly the migrations
     * whose record the restore removed, and nothing else. A backup taken after a migration
     * still carries that migration's record, so the migration is skipped and whatever the
     * tenant did afterwards - including deleting something the migration had created - is
     * preserved. Restoring stays faithful to the backup.
     *
     * Failure is reported, never swallowed: the caller turns it into a non-zero exit code so
     * the operator finds out now, rather than when a user opens the page that needs the
     * missing column.
     *
     * @return bool true when the schema is in sync with the code afterwards
     */
    protected function migrateToCurrentSchema(): bool
    {
        try {
            // --force: this runs unattended (queue worker, cron applier, CLI restore), and
            // migrate refuses to touch a production database without it.
            $exitCode = \Artisan::call('migrate', ['--force' => true]);
            $output = \Artisan::output();

            if ($exitCode !== 0) {
                \Log::error('Restore: migrate failed after restoring the database. The schema is still at the version of the backup.', [
                    'exit_code' => $exitCode,
                    'output' => $output,
                ]);
                return false;
            }

            \Log::info('Restore: migrate finished after restoring the database.', ['output' => $output]);
            return true;
        } catch (\Throwable $e) {
            // Console commands run with catchExceptions disabled, so a migration that throws
            // lands here. Do not rethrow: the data restore itself did succeed, and the finally
            // block of execute() still has to bring the application back up.
            \Log::error('Restore: migrate threw after restoring the database. The schema is still at the version of the backup.', [
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Make Exment's views (view_workflow_*) again.
     *
     * A backup has the tables only (MySqlConnection::dumpDatabase()): dumping a view needs the
     * SHOW VIEW privilege, which the database user may not have. The views are replaced
     * (CREATE OR REPLACE), so a view an older backup brought back is made again too.
     *
     * @return bool true when the views are made
     */
    protected function rebuildViews(): bool
    {
        try {
            \ExmentDB::createView(SystemTableName::VIEW_WORKFLOW_VALUE_UNION, View\WorkflowValueView::createWorkflowValueUnionView());
            \ExmentDB::createView(SystemTableName::VIEW_WORKFLOW_START, View\WorkflowStartView::createWorkflowStartView());
            return true;
        } catch (\Throwable $e) {
            \Log::error('Restore: the views could not be made after restoring the database.', [
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * insert table data from backup tsv files.
     *
     */
    // @phpstan-ignore-next-line
    protected function importTsv()
    {
        \ExmentDB::importTsv($this->diskService->tmpDiskItem()->dirFullPath());
    }

    /**
     * copy folder from temp directory
     *
     * @return bool true:success/false:fail
     */
    protected function copyFiles()
    {
        $result = true;
        $tmpDisk = $this->diskService->tmpDiskItem()->disk();

        $directories = $tmpDisk->allDirectories($this->diskService->tmpDiskItem()->dirName());

        foreach ($directories as $directory) {
            // check target key name
            $splits = explode("/", $directory);
            if (count($splits) < 2) {
                continue;
            }
            $keyname = $splits[1];

            $setting = BackupTarget::dirOrDisk($splits);
            if (is_null($setting)) {
                continue;
            }
            if (!$this->restoresFile($setting[2], null)) {
                continue;
            }

            // config files of another Laravel version would overwrite the current ones and
            // stop the application from starting (e.g. config/app.php listing providers
            // a Laravel 12 skeleton no longer has)
            if ($setting[2] == BackupTarget::CONFIG && !$this->canRestoreConfig()) {
                $this->configSkipped = true;
                continue;
            }

            $fromDirectory = $tmpDisk->path(path_join($this->diskService->tmpDiskItem()->dirName(), $keyname));

            $s = $setting[0];
            // is local file
            if (is_string($s)) {
                $topath = $s;

                // In a multi-tenant install the framework directories (config, routes,
                // vendor) are symlinks into a shared mount that is deliberately read-only:
                // writing there is impossible, and would overwrite the files of every other
                // tenant on the same pool. Skip such a target instead of letting copy() raise
                // and abort the whole restore - otherwise restore can never succeed there.
                if (!$this->isWritableDirectory($topath)) {
                    \Log::warning('Restore: skipped a directory that is not writable.', [
                        'path' => $topath,
                        'target' => $setting[2] ?? $keyname,
                    ]);
                    continue;
                }

                $success = \File::copyDirectory($fromDirectory, $topath);
                if (!$success) {
                    $result = false;
                }
            }
            // is croud file
            else {
                $disk = $setting[0];

                $to = path_join($this->diskService->tmpDiskItem()->dirName(), $setting[1]);

                \Exment::makeDirectoryDisk($this->tmpDisk(), $to);

                $files = $tmpDisk->files($directory);
                foreach ($files as $file) {
                    $path = path_ltrim($file, $to);
                    if (!$this->restoresFile($setting[2], $path)) {
                        continue;
                    }
                    // copy from crowd to local
                    $stream = $tmpDisk->readStream($file);
                    $disk->delete($path);
                    $disk->writeStream($path, $stream);

                    try {
                        fclose($stream);
                    } catch (\Exception $ex) {
                    } catch (\Throwable $ex) {
                    }
                }
            }
        }

        if ($this->configSkipped) {
            \Log::warning('Exment: restore skipped the config files of the backup: ' . $this->getBackupLaravelVersionText());
        }

        return $result;
    }

    /**
     * Whether a local directory from the backup can actually be written to.
     *
     * Returns false when the path lives on a read-only mount, which is how shared framework
     * code is exposed to each tenant in a multi-tenant install.
     *
     * @param string $path
     * @return bool
     */
    /**
     * Whether the value of $key in the backup's .env is written (the rules of an application).
     */
    protected function restoresEnv(string $key): bool
    {
        foreach (CoreExtensions::restoreRules('env') as $rule) {
            if (!$rule($key)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether a folder of the backup ($path null) or a file in it is restored (the rules of an
     * application).
     */
    protected function restoresFile(string $target, ?string $path): bool
    {
        foreach (CoreExtensions::restoreRules('file') as $rule) {
            if (!$rule($target, $path)) {
                return false;
            }
        }
        return true;
    }

    protected function runRestoreRules(string $kind): void
    {
        foreach (CoreExtensions::restoreRules($kind) as $rule) {
            $rule();
        }
    }

    protected function isWritableDirectory(string $path): bool
    {
        if (\File::isDirectory($path)) {
            return is_writable($path);
        }

        $parent = dirname($path);

        return \File::isDirectory($parent) && is_writable($parent);
    }

    /**
     * Whether the last restore skipped the backup's config files.
     *
     * @return bool
     */
    public function isConfigSkipped(): bool
    {
        return $this->configSkipped;
    }

    /**
     * Whether the last restore was of a backup whose table definition is cut short (a backup
     * before 7.2.9): the tables it does not have were kept, and their data loaded into them.
     *
     * @return bool
     */
    public function isDefinitionCutShort(): bool
    {
        return $this->definitionCutShort;
    }

    /**
     * Whether the table definition of the unzipped backup is cut short.
     *
     * @return bool
     */
    protected function hasDefinitionCutShort(): bool
    {
        $def = path_join($this->diskService->tmpDiskItem()->dirFullPath(), config('exment.backup_info.def_file', 'table_definition.sql'));

        return \File::exists($def) && \DB::connection() instanceof MySqlConnection && !MySqlConnection::isDefinitionComplete($def);
    }

    /**
     * Whether the backup's config files fit this installation.
     *
     * Only a backup taken on the same Laravel major version restores them. A backup without
     * version information was taken before it was recorded (Exment v6 and older): its config
     * files are of Laravel 10 or older.
     *
     * @return bool
     */
    protected function canRestoreConfig(): bool
    {
        $backupVersion = $this->getBackupLaravelVersion();
        if (is_nullorempty($backupVersion)) {
            return false;
        }

        return $this->getMajorVersion($backupVersion) === $this->getMajorVersion(app()->version());
    }

    /**
     * Get the Laravel version the backup was taken on, null if the backup does not record it.
     *
     * @return string|null
     */
    protected function getBackupLaravelVersion(): ?string
    {
        $file = path_join($this->diskService->tmpDiskItem()->dirFullPath(), Define::BACKUP_VERSION_FILE);
        if (!\File::exists($file)) {
            return null;
        }

        $versions = json_decode_ex(\File::get($file), true);
        $laravel = is_array($versions) ? array_get($versions, 'laravel') : null;

        return is_string($laravel) ? $laravel : null;
    }

    /**
     * @return string
     */
    protected function getBackupLaravelVersionText(): string
    {
        return sprintf('backup Laravel version: %s, current: %s', $this->getBackupLaravelVersion() ?? '(not recorded)', app()->version());
    }

    /**
     * @param string $version
     * @return int|null
     */
    protected function getMajorVersion(string $version): ?int
    {
        return preg_match('/^v?(\d+)/', $version, $matches) ? intval($matches[1]) : null;
    }

    /**
     * update env data
     *
     */
    // @phpstan-ignore-next-line
    protected function updateEnv()
    {
        // get env file
        $file = path_join($this->diskService->tmpDiskItem()->dirFullPath(), '.env');
        if (!\File::exists($file)) {
            return;
        }

        $matchKeys = [
            [
                'keys' => ['EXMENT_'],
                'prefix' => true,
            ],
            [
                'keys' => ['APP_KEY', 'APP_LOCALE', 'APP_TIMEZONE'],
                'prefix' => false,
            ],
        ];

        // Never import keys that control external binary paths from a restored .env:
        // a crafted backup could point them at attacker payloads (command injection).
        // Mirrors the exclusion list used when creating a backup (Backup::getMatchedEnv).
        // The options of the mysqldump / mysql client (EXMENT_DB_DUMP_OPTIONS, EXMENT_DB_RESTORE_OPTIONS)
        // belong to this server too: the site keeps its own values, those of the backup are ignored.
        $ignoreKeys = ['EXMENT_COMPOSER_PATH', 'EXMENT_MYSQL_BIN_DIR', 'EXMENT_DB_DUMP_OPTIONS', 'EXMENT_DB_RESTORE_OPTIONS'];

        foreach ($matchKeys as $item) {
            foreach ($item['keys'] as $key) {
                if (is_null($lines = $this->getEnv($key, $file, $item['prefix']))) {
                    continue;
                }

                foreach ($lines as $line) {
                    if (in_array($line[0], $ignoreKeys, true) || !$this->restoresEnv($line[0])) {
                        continue;
                    }
                    $this->setEnv([$line[0] => $line[1]]);
                }
            }
        }
    }

    /**
     * unzip backup file to temporary folder path.
     */
    // @phpstan-ignore-next-line
    protected function unzipFile($file, ?bool $tmp = null)
    {
        // get file
        $targetfile = array_get(pathinfo($file), 'filename');

        $this->initBackupRestore($targetfile);

        // set to tmp zip file
        if (!boolval($tmp)) {
            $this->diskService->isNeedDownload = true;
            $this->diskService->syncFromDisk();
        }
        // if tmp(call from display), copy file
        else {
            $zipPath = getFullpath($file, Define::DISKNAME_ADMIN_TMP);
            // open new zip file
            $zip = new \ZipArchive();
            if ($zip->open($zipPath) !== true) {
                // an unreadable zip must not look like a successful restore: execute()
                // would find an empty folder, restore nothing, still return 0, and the
                // screen would answer "restore succeeded" and log the user out.
                throw new InvalidZipEntryException(strval(exmtrans('backup.message.restore_file_error')));
            }
            // an empty file (0 bytes, or no entries) opens too: nothing would be restored
            if ($zip->numFiles === 0) {
                $zip->close();
                throw \Exceedone\Exment\Exceptions\RestoreFailedException::nothingChanged(strval(exmtrans('backup.message.restore_zip_empty')));
            }

            $zipEntryError = ZipService::validateZipEntries($zip);
            if ($zipEntryError !== null) {
                $zip->close();
                throw new InvalidZipEntryException($zipEntryError);
            }

            $zip->extractTo($this->diskService->tmpDiskItem()->dirFullPath());
            $zip->close();
        }

        return true;
    }


    /**
     * restore backup table definition and table data.
     *
     */
    // @phpstan-ignore-next-line
    protected function restoreDatabase()
    {
        \ExmentDB::restoreDatabase($this->diskService->tmpDiskItem()->dirFullPath());
    }
}
