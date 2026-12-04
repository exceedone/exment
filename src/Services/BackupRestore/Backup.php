<?php

namespace Exceedone\Exment\Services\BackupRestore;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Enums\BackupTarget;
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
    /** @var string|null screen, command or schedule (the log of the run says it) */
    protected $trigger = null;

    /** @var BackupLog|null the log of the last run */
    protected $log = null;

    /**
     * The warnings of the last run (a view that cannot be read, ISS03024): the backup went on.
     *
     * @var array<int, string>
     */
    protected $warnings = [];

    public function __construct()
    {
    }

    /**
     * Who starts the backup, for its log (screen, command or schedule).
     */
    public function setTrigger(string $trigger): self
    {
        $this->trigger = $trigger;
        return $this;
    }

    /** The log of the last run (its file name is told when it fails). */
    /**
     * @return array<int, string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function log(): ?BackupLog
    {
        return $this->log;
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
     */
    // @phpstan-ignore-next-line
    public function execute($target = null, bool $schedule = false)
    {
        // one log file for this run (BackupLog): what was done, and where and why it stopped
        $this->log = BackupLog::start($this->trigger ?? ($schedule ? 'schedule' : 'command'));
        $succeeded = false;
        $reason = null;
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
            $this->warnings = [];
            if (in_array(BackupTarget::DATABASE, $target)) {
                // a view that cannot be read (its definer is gone, ISS03024): told, and the backup
                // goes on without the views
                $connection = \DB::connection();
                if ($connection instanceof \Exceedone\Exment\Database\MySqlConnection) {
                    foreach ($connection->unreadableViews() as $bad) {
                        $message = strval(exmtrans('backup.message.view_unreadable', ['view' => $bad['view'], 'definer' => $bad['definer']]));
                        $this->warnings[] = $message;
                        $this->log->warning('a view cannot be read', $bad);
                    }
                }
                \ExmentDB::backupDatabase($this->diskService->tmpDiskItem()->dirFullPath());
            }

            // backup directory
            if (!$this->copyFiles($target)) {
                $reason = 'some folders were not copied';
                return -1;
            }

            // archive whole folder to zip
            $this->createZip();

            // if call as batch
            if ($schedule) {
                $this->removeOldBackups();
            }

            $succeeded = true;
            return 0;
        } catch (\Throwable $e) {
            $reason = $e->getMessage();
            $this->log->error('stopped', ['exception' => get_class($e), 'message' => mb_substr($e->getMessage(), 0, 1000)]);
            throw $e;
        } finally {
            $this->diskService->deleteTmpDirectory();
            $this->log->finish($succeeded, $reason);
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
                $this->log?->info('folder', ['target' => $setting[1], 'files' => count(\File::allFiles($this->tmpDisk()->path($to), true))]);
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
                $this->log?->info('folder', ['target' => $setting[1], 'files' => count($files)]);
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
            // the settings written: their number only (never the values)
            $this->log?->info('settings', ['lines' => count(array_filter(explode("
", strval($envLines))))]);
        }

        return true;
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

        clearstatcache();
        $this->log?->info('zip', [
            'file' => basename($this->diskService->tmpDiskItem()->fileFullPath()),
            'bytes' => is_file($this->diskService->tmpDiskItem()->fileFullPath()) ? intval(filesize($this->diskService->tmpDiskItem()->fileFullPath())) : 0,
            'files' => isset($files) ? iterator_count($files) : 0,
        ]);

        // upload file

        $uploadPaths = [
            $this->diskService->tmpDiskItem()->filePath() => $this->diskService->diskItem()->filePath()
        ];

        $this->diskService->upload($uploadPaths);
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
