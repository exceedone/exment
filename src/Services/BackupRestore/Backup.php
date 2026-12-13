<?php

namespace Exceedone\Exment\Services\BackupRestore;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Exceptions\BackupFailedException;
use Exceedone\Exment\Services\Installer\EnvTrait;

class Backup
{
    use BackupRestoreTrait;
    use EnvTrait;

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
    }

    /**
     * Can check execute backup
     *
     * @return mixed
     */
    public function check()
    {
        return \ExmentDB::checkBackup();
    }

    /**
     * Execute backup.
     *
     * @return int
     * @throws \Exceedone\Exment\Exceptions\BackupRestoreCheckException
     * @throws BackupFailedException when the database dump or the backup file fails
     */
    // @phpstan-ignore-next-line
    public function execute($target = null, bool $schedule = false)
    {
        try {
            // check backup execute
            \ExmentDB::checkBackup();

            $target = $target ?? BackupTarget::arrays();

            if (is_string($target)) {
                $target = collect(explode(",", $target))->map(function ($t) {
                    // @phpstan-ignore-next-line
                    return new BackupTarget($t) ?? null;
                })->filter()->toArray();
            }

            $this->initBackupRestore();

            // backup database tables
            if (in_array(BackupTarget::DATABASE, $target)) {
                \ExmentDB::backupDatabase($this->diskService->tmpDiskItem()->dirFullPath());
            }

            // backup directory
            if (!$this->copyFiles($target)) {
                return -1;
            }

            // record the versions this backup is taken on
            $this->writeVersionFile();

            // archive whole folder to zip
            $this->createZip();

            // if call as batch
            if ($schedule) {
                $this->removeOldBackups();
            }

            return 0;
        } catch (\Exception $e) {
            throw $e;
        } finally {
            $this->diskService->deleteTmpDirectory();
        }
    }

    /**
     * copy folder to temp directory
     *
     * @return bool true:success/false:fail
     */
    // @phpstan-ignore-next-line
    protected function copyFiles($target)
    {
        // get directory paths
        $settings = collect($target)->map(function ($val) {
            return BackupTarget::dirOrDisk($val);
        })->filter(function ($val) {
            return $val !== null;
        })->toArray();

        foreach ($settings as $setting) {
            $s = $setting[0];

            // is local file
            if (is_string($s)) {
                $from = $s;
                if (!\File::exists($from)) {
                    continue;
                }

                $to = path_join($this->diskService->tmpDiskItem()->dirName(), $setting[1]);

                \Exment::makeDirectoryDisk($this->tmpDisk(), $to);

                \File::copyDirectory($from, $this->tmpDisk()->path($to));
            }
            // is croud file
            else {
                $disk = $setting[0];

                $to = path_join($this->diskService->tmpDiskItem()->dirName(), $setting[1]);

                \Exment::makeDirectoryDisk($this->tmpDisk(), $to);

                $files = $disk->allFiles('');
                foreach ($files as $file) {
                    // Check file exists
                    if (!$disk->exists($file)) {
                        continue;
                    }
                    // copy from crowd to local
                    $stream = $disk->readStream($file);
                    $this->tmpDisk()->writeStream(path_join($to, $file), $stream);

                    try {
                        fclose($stream);
                    } catch (\Exception $ex) {
                    }
                }
            }
        }

        // if contains 'config' in $settings, copy env file
        if (collect($settings)->contains(function ($setting) {
            if (is_array($setting)) {
                return count($setting) >= 3 && $setting[2] == BackupTarget::CONFIG;
            }
            return $setting == BackupTarget::CONFIG;
        })) {
            $envLines = $this->getMatchedEnv();
            $to_env = $this->tmpDisk()->path(path_join($this->diskService->tmpDiskItem()->dirName(), '.env'));

            \File::put($to_env, $envLines);
        }

        return true;
    }

    /**
     * Write the Exment and Laravel versions to the backup.
     *
     * Restore reads it to tell whether the backup's config files fit this installation:
     * config files of another Laravel version must not overwrite the current ones.
     *
     * @return void
     */
    protected function writeVersionFile()
    {
        $dirName = $this->diskService->tmpDiskItem()->dirName();
        \Exment::makeDirectoryDisk($this->tmpDisk(), $dirName);

        \File::put($this->tmpDisk()->path(path_join($dirName, Define::BACKUP_VERSION_FILE)), json_encode([
            'exment' => \Exment::getExmentCurrentVersion(),
            'laravel' => app()->version(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * archive whole folder(sql and tsv only) to zip.
     *
     */
    // @phpstan-ignore-next-line
    protected function createZip()
    {
        // open new zip file
        $zip = new \ZipArchive();
        $res = $zip->open($this->diskService->tmpDiskItem()->fileFullPath(), \ZipArchive::CREATE);

        if ($res === true) {
            // iterator all files in folder
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->diskService->tmpDiskItem()->dirFullPath()));
            foreach ($files as $name => $file) {
                if ($file->isDir()) {
                    continue;
                }
                $filePath = $file->getRealPath();
                $relativePath = substr($filePath, strlen($this->diskService->tmpDiskItem()->dirFullPath()) + 1);
                $relativePath = \Exment::replaceBackToSlash($relativePath);
                $zip->addFile($filePath, $relativePath);
            }
            $zip->close();
        }

        // a backup without its file is not a backup
        $zipPath = $this->diskService->tmpDiskItem()->fileFullPath();
        clearstatcache(true, $zipPath);
        if ($res !== true || !is_file($zipPath) || filesize($zipPath) === 0) {
            throw new BackupFailedException(exmtrans('backup.message.zip_failed'));
        }

        // upload file

        $uploadPaths = [
            $this->diskService->tmpDiskItem()->filePath() => $this->diskService->diskItem()->filePath()
        ];

        $this->diskService->upload($uploadPaths);
        // a disk that cannot be written (e.g. a folder without the permission to write) does not
        // throw: Laravel answers false. Without the file there, the backup did not succeed
        $this->assertStored(intval(@filesize($zipPath)));
    }

    /**
     * The backup file is in the folder of the backups, with all its bytes.
     *
     * @throws BackupFailedException
     */
    protected function assertStored(int $size): void
    {
        $item = $this->diskService->diskItem();
        $stored = null;
        try {
            if ($item->disk()->exists($item->filePath())) {
                $stored = intval($item->disk()->size($item->filePath()));
            }
        } catch (\Throwable $e) {
            $stored = null;
        }
        if ($stored !== null && $stored > 0 && $stored === $size) {
            return;
        }
        try {
            $path = $item->disk()->path($item->filePath());
        } catch (\Throwable $e) {
            $path = $item->filePath();
        }
        if ($stored !== null) {
            // a part of the file: not kept
            try {
                $item->disk()->delete($item->filePath());
            } catch (\Throwable $e) {
            }
        }
        throw new BackupFailedException(strval(exmtrans('backup.message.upload_failed', ['path' => $path])), BackupFailedException::NOT_STORED);
    }

    /**
     * Remove old backup
     *
     * @return void
     */
    protected function removeOldBackups()
    {
        // get history file counts
        $backup_history_files = System::backup_history_files();
        if (is_nullorempty($backup_history_files) || $backup_history_files <= 0) {
            return;
        }

        $disk = $this->disk();

        // get files
        $filenames = $disk->files($this->diskService->diskItem()->dirName());

        // get file infos
        $files = collect($filenames)->map(function ($filename) use ($disk) {
            return [
                'name' => $filename,
                'lastModified' => $disk->lastModified($filename),
            ];
        })->sortByDesc('lastModified');

        // remove file
        foreach ($files->values()->all() as $index => $file) {
            if ($index < $backup_history_files) {
                continue;
            }

            $disk->delete(array_get($file, 'name'));
        }
    }

    /**
     * get matched env data
     *
     */
    // @phpstan-ignore-next-line
    protected function getMatchedEnv()
    {
        // get env file
        $file = path_join(base_path(), '.env');
        if (!\File::exists($file)) {
            return null;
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

        $ignoreKeys = ['EXMENT_COMPOSER_PATH', 'EXMENT_MYSQL_BIN_DIR'];

        $results = [];
        foreach ($matchKeys as $item) {
            foreach ($item['keys'] as $key) {
                if (is_null($lines = $this->getEnv($key, $file, $item['prefix']))) {
                    continue;
                }

                $results = array_merge(collect($lines)->filter(function ($line) use ($ignoreKeys) {
                    return !in_array($line[0], $ignoreKeys);
                })->map(function ($line) {
                    return "{$line[0]}={$line[1]}";
                })->toArray(), $results);
            }
        }

        return implode("\n", $results);
    }
}
