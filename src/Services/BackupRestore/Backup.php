<?php

namespace Exceedone\Exment\Services\BackupRestore;

use Exceedone\Exment\Model\BackupRun;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Exceptions\BackupFailedException;
use Exceedone\Exment\Services\Installer\EnvTrait;

class Backup
{
    /** The file of a backup with the names of the secrets of .env left out (ISS00152). */
    public const ENV_LEFT_OUT = '.env.left-out';

    /** @var array<int, string> the names of the secrets of .env left out of this backup */
    protected $leftOut = [];

    use BackupRestoreTrait;
    use EnvTrait;

    /**
     * The files compressed already: stored in the zip as they are.
     */
    public const STORED_EXTENSIONS = [
        'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar',
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'avif',
        'mp3', 'mp4', 'm4a', 'mov', 'webm', 'avi', 'mkv',
        'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp',
        'woff', 'woff2',
    ];

    /**
     * The tables whose rows are not in a backup (their definition is, so a restore makes them
     * empty): data that is imported again from elsewhere. The postal code data of Japan Post
     * (about 150,000 rows): after a restore, php artisan exment:postal-import.
     */
    public const DATA_EXCLUDED_TABLES = [
        \Exceedone\Exment\Services\Lookup\PostalImporter::TABLE,
    ];

    /**
     * Whether the rows of a table are written to a backup (DATA_EXCLUDED_TABLES and config
     * exment.backup_info.exclude_data_tables are not).
     */
    public static function backsUpData(string $table): bool
    {
        $more = array_filter(array_map('trim', explode(',', strval(config('exment.backup_info.exclude_data_tables')))));
        $prefix = strval(\DB::connection()->getTablePrefix());
        if ($prefix !== '' && stripos($table, $prefix) === 0) {
            $table = substr($table, strlen($prefix));
        }
        return !in_array(strtolower($table), array_map('strtolower', array_merge(static::DATA_EXCLUDED_TABLES, $more)), true);
    }

    /** The backup runs (execute() has not ended). */
    protected bool $running = false;

    /** @var resource|null the lock of the marker of the working folder (WorkFolders) */
    protected $workLock = null;

    /** The name of the backup file (without .zip); null: the time. */
    protected ?string $fileName = null;

    /**
     * @return $this
     */
    public function setFileName(?string $fileName)
    {
        $this->fileName = $fileName;
        return $this;
    }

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
        $progress = $this->progress();
        // a process that ends without its "finally" (a fatal error: the time limit, the memory)
        // still removes its working folder; a process killed leaves it to WorkFolders::cleanup
        $this->running = true;
        register_shutdown_function(function () {
            if ($this->running) {
                $this->removeWorkFolder();
            }
        });
        try {
            $progress->stage('prepare');

            // check backup execute
            \ExmentDB::checkBackup();

            $target = $target ?? BackupTarget::arrays();

            if (is_string($target)) {
                $target = collect(explode(",", $target))->map(function ($t) {
                    // @phpstan-ignore-next-line
                    return new BackupTarget($t) ?? null;
                })->filter()->toArray();
            }

            $this->initBackupRestore($this->fileName ?? $progress->run()?->file_name);
            // the working folder is this run's while it runs (WorkFolders::cleanup keeps it)
            $this->workLock = WorkFolders::claim($this->diskService->tmpDiskItem()->dirFullPath());
            $this->recordFileName();
            $progress->info('targets', ['targets' => implode(',', array_map('strval', (array) $target)), 'free_bytes' => static::freeBytes($this->diskService->tmpDiskItem()->dirFullPath())]);

            // backup database tables
            $progress->stage('dump');
            if (in_array(BackupTarget::DATABASE, $target)) {
                // a view that cannot be read (its DEFINER is gone, ISS03001): the backup leaves the
                // views out and goes on, but it is told, with how to make it again
                foreach (\Exceedone\Exment\Database\View\SystemViews::unreadable() as $bad) {
                    $progress->warn(strval(exmtrans($bad['exment'] ? 'backup.message.view_unreadable_exment' : 'backup.message.view_unreadable', ['view' => $bad['view'], 'definer' => $bad['definer']])), ['view' => $bad['view'], 'definer' => $bad['definer']]);
                }
                $dir = $this->diskService->tmpDiskItem()->dirFullPath();
                \Exment::makeDirectoryDisk($this->tmpDisk(), $this->diskService->tmpDiskItem()->dirName());
                \ExmentDB::backupDatabase($dir, function (array $info) use ($progress) {
                    $this->databaseProgress($progress, $info);
                });
            } else {
                $progress->info('skipped: not a target');
            }

            // backup directory
            $progress->stage('files');
            if (!$this->copyFiles($target)) {
                return -1;
            }

            // record the versions this backup is taken on
            $this->writeVersionFile();

            // archive whole folder to zip
            $this->createZip();

            // if call as batch; a backup made by hand only when it is chosen (ISS02943)
            if ($schedule || boolval(System::backup_history_include_manual())) {
                $this->removeOldBackups();
            }

            return 0;
        } catch (\Exception $e) {
            throw $e;
        } finally {
            $this->running = false;
            $this->removeWorkFolder();
        }
    }

    /**
     * Remove the working folder of this backup (its dump, the copies of the files and the zip).
     */
    protected function removeWorkFolder(): void
    {
        WorkFolders::release($this->workLock);
        $this->workLock = null;
        try {
            $this->diskService?->deleteTmpDirectory();
        } catch (\Throwable $e) {
            // left to WorkFolders::cleanup
            \Log::warning('[Exment] backup: the working folder could not be removed: ' . SecretMasker::mask($e->getMessage()));
        }
    }

    /**
     * The name of the backup file in the run (the screen and the history show it).
     */
    protected function recordFileName(): void
    {
        $run = $this->progress()->run();
        if (isset($run)) {
            $run->file_name = strval($this->diskService->diskItem()->fileNameNoExtension());
        }
    }

    /**
     * A table of the database is written (ExmentDB::backupDatabase).
     *
     * @param array<string, mixed> $info
     */
    protected function databaseProgress(RunProgress $progress, array $info): void
    {
        if (isset($info['total'])) {
            $progress->total(intval($info['total']));
        }
        if (boolval($info['start'] ?? false)) {
            $progress->info('tables', ['count' => intval($info['total'] ?? 0)]);
            return;
        }
        $path = $info['path'] ?? null;
        $bytes = is_string($path) && is_file($path) ? intval(filesize($path)) : 0;
        $table = $info['table'] ?? '(definition)';
        $exitCode = intval($info['exit_code'] ?? 0);
        if ($exitCode !== 0) {
            $progress->error('the dump of a table failed', ['table' => $table, 'exit_code' => $exitCode]);
        }
        // a dump of mysqldump (*.sql): whether it was written to the end ("-- Dump completed")
        $completed = is_string($path) && str_ends_with($path, '.sql') && is_file($path)
            ? \Exceedone\Exment\Database\MySqlConnection::isDefinitionComplete($path)
            : null;
        $progress->info('table', array_filter(['table' => $table, 'rows' => $info['rows'] ?? null, 'bytes' => $bytes, 'dump_completed' => $completed], fn ($v) => $v !== null));
        $progress->advance(1, 1, $bytes);
    }

    /**
     * The free bytes of the disk of a folder (null: not known).
     */
    public static function freeBytes(string $dir): ?int
    {
        $path = $dir;
        while (!is_dir($path) && dirname($path) !== $path) {
            $path = dirname($path);
        }
        $free = @disk_free_space($path);
        return $free === false ? null : intval($free);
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

        $progress = $this->progress();

        // the files first: the total of the stage
        $lists = [];
        $total = 0;
        foreach ($settings as $index => $setting) {
            $s = $setting[0];
            if (is_string($s)) {
                $lists[$index] = \File::exists($s) ? \File::allFiles($s, true) : [];
            } else {
                $lists[$index] = $s->allFiles('');
            }
            $total += count($lists[$index]);
        }
        $progress->total($total);

        foreach ($settings as $index => $setting) {
            $s = $setting[0];
            $count = 0;
            $bytes = 0;

            // is local file
            if (is_string($s)) {
                $from = $s;
                if (!\File::exists($from)) {
                    $progress->info('folder not found, skipped', ['target' => $setting[2] ?? $setting[1]]);
                    continue;
                }

                $to = path_join($this->diskService->tmpDiskItem()->dirName(), $setting[1]);

                \Exment::makeDirectoryDisk($this->tmpDisk(), $to);

                // as File::copyDirectory, a file at a time (the progress), the empty folders too
                $toFull = $this->tmpDisk()->path($to);
                foreach (\File::allDirectories($from) as $directory) {
                    \File::ensureDirectoryExists(path_join($toFull, ltrim(substr($directory, strlen($from)), '\\/')));
                }
                foreach ($lists[$index] as $file) {
                    /** @var \Symfony\Component\Finder\SplFileInfo $file */
                    $dest = path_join($toFull, $file->getRelativePathname());
                    \File::ensureDirectoryExists(dirname($dest));
                    $size = intval($file->getSize());
                    if (!@copy($file->getPathname(), $dest)) {
                        $progress->warn('a file was not copied', ['target' => $setting[2] ?? $setting[1], 'file' => $file->getRelativePathname()]);
                        $progress->advance(1);
                        continue;
                    }
                    $count++;
                    $bytes += $size;
                    $progress->advance(1, 1, $size);
                }
            }
            // is croud file
            else {
                $disk = $setting[0];

                $to = path_join($this->diskService->tmpDiskItem()->dirName(), $setting[1]);

                \Exment::makeDirectoryDisk($this->tmpDisk(), $to);

                foreach ($lists[$index] as $file) {
                    // Check file exists
                    if (!$disk->exists($file)) {
                        $progress->advance(1);
                        continue;
                    }
                    // copy from crowd to local
                    $stream = $disk->readStream($file);
                    $this->tmpDisk()->writeStream(path_join($to, $file), $stream);

                    try {
                        fclose($stream);
                    } catch (\Exception $ex) {
                    }
                    $size = intval($this->tmpDisk()->size(path_join($to, $file)));
                    $count++;
                    $bytes += $size;
                    $progress->advance(1, 1, $size);
                }
            }
            $progress->info('folder', ['target' => $setting[2] ?? $setting[1], 'files' => $count, 'bytes' => $bytes]);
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
            // the names of the secrets left out (not their values): the restore tells which the
            // server it is restored to does not have (ISS00152)
            \File::put($this->tmpDisk()->path(path_join($this->diskService->tmpDiskItem()->dirName(), static::ENV_LEFT_OUT)), implode("\n", $this->leftOut));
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
            // which APP_KEY encrypted the values of the backup (its fingerprint only, ISS00152)
            'app_key' => static::appKeyFingerprint(strval(config('app.key'))),
            // the tsv files write NULL as the word NULL, an empty string as an empty field (MySqlConnection::tsvLine)
            'tsv_null' => \Exceedone\Exment\Database\MySqlConnection::TSV_NULL_WORD,
        ] + static::storageFormatInfo(), JSON_THROW_ON_ERROR));
    }

    /**
     * The storage format of the values a backup holds: 1, every row keeps its whole value in the JSON `value` (also
     * the tables reading typed columns, which keep the JSON copy); 2, some tables keep no JSON copy of their
     * single-valued columns (physical-only: cleaning, cleaned, rehydrating), which an Exment that does not know that
     * format would read as empty. A restore refuses a backup of a format newer than STORAGE_FORMAT
     * (Restore::refuseNewerBackup); the format is written with the names of those tables.
     */
    public const STORAGE_FORMAT = 2;

    /**
     * The storage format of the data now and, when it is 2, the tables without the JSON copy (their table names).
     *
     * @return array<string, mixed>
     */
    public static function storageFormatInfo(): array
    {
        $names = [];
        try {
            foreach (\Exceedone\Exment\Services\Storage\TableStorage::withoutCopyTableIds() as $id) {
                $names[] = strval(\DB::table('custom_tables')->where('id', $id)->value('table_name'));
            }
        } catch (\Throwable $ex) {
            // no storage columns, no database: the whole value is in the JSON
        }
        if (count($names) === 0) {
            return ['storage_format' => 1];
        }
        sort($names);
        return ['storage_format' => 2, 'storage_physical_only' => $names];
    }

    /**
     * archive whole folder(sql and tsv only) to zip.
     *
     */
    // @phpstan-ignore-next-line
    protected function createZip()
    {
        $progress = $this->progress();
        $progress->stage('archive', 100);

        // open new zip file
        $zip = new \ZipArchive();
        $res = $zip->open($this->diskService->tmpDiskItem()->fileFullPath(), \ZipArchive::CREATE);

        if ($res === true) {
            $count = 0;
            // iterator all files in folder
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->diskService->tmpDiskItem()->dirFullPath()));
            foreach ($files as $name => $file) {
                if ($file->isDir()) {
                    continue;
                }
                $filePath = $file->getRealPath();
                $relativePath = substr($filePath, strlen($this->diskService->tmpDiskItem()->dirFullPath()) + 1);
                $relativePath = \Exment::replaceBackToSlash($relativePath);
                // the marker of the working folder is not a part of the backup
                if ($relativePath === WorkFolders::MARKER) {
                    continue;
                }
                $zip->addFile($filePath, $relativePath);
                // a file compressed already (an image, an Office file, a zip) is stored as it is:
                // compressing it again takes time and saves nothing (ISS02943)
                if (in_array(strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)), static::STORED_EXTENSIONS, true)) {
                    $zip->setCompressionName($relativePath, \ZipArchive::CM_STORE);
                }
                $count++;
            }
            // the files are compressed when the zip is closed: its progress (0 to 1) as percent
            $zip->registerProgressCallback(0.02, function ($rate) use ($progress) {
                $done = intval(round(floatval($rate) * 100));
                $run = $progress->run();
                if (isset($run) && $done > $run->stage_done) {
                    $progress->advance($done - $run->stage_done);
                }
            });
            if (!$zip->close()) {
                throw new \RuntimeException('the zip file could not be written: ' . $zip->getStatusString());
            }
            clearstatcache(true, $this->diskService->tmpDiskItem()->fileFullPath());
            $size = intval(@filesize($this->diskService->tmpDiskItem()->fileFullPath()));
            // a backup without its file is not a backup
            if ($size === 0) {
                throw new BackupFailedException(exmtrans('backup.message.zip_failed'));
            }
            // a restore of this file checks it first (BackupDiskService::verify)
            $sha256 = hash_file('sha256', $this->diskService->tmpDiskItem()->fileFullPath());
            $progress->info('zip', ['files' => $count, 'bytes' => $size, 'sha256' => $sha256 === false ? null : $sha256]);
            $run = $progress->run();
            if (isset($run)) {
                $run->file_size = $size;
                $run->sha256 = $sha256 === false ? null : $sha256;
            }
        } else {
            throw new \RuntimeException('the zip file could not be made: ' . strval($res));
        }

        // upload file
        $progress->stage('upload', 1);

        $uploadPaths = [
            $this->diskService->tmpDiskItem()->filePath() => $this->diskService->diskItem()->filePath()
        ];

        $this->diskService->upload($uploadPaths);
        // a disk that cannot be written (e.g. a folder without the permission to write) does not
        // throw: Laravel answers false. Without the file there, the backup did not succeed
        $this->assertStored(intval(@filesize($this->diskService->tmpDiskItem()->fileFullPath())));
        $progress->advance(1, 1, intval($progress->run()?->file_size));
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
     * Remove old backups: only the last backup_history_files are kept (ISS02943).
     *
     * - the automatic backups count; the backups made by hand (the screen, the command) only
     *   when backup_history_include_manual is on: someone made them on purpose
     * - a backup made before a restore has a limit of its own (BackupRuns::keepSafetyBackups)
     * - a file without a record of its run (made before the runs were recorded, or copied
     *   there) is an automatic one, as before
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
        $filenames = array_values(array_filter($disk->files($this->diskService->diskItem()->dirName()), function ($file) {
            return str_ends_with(strtolower($file), '.zip') && !str_starts_with(basename($file), BackupRuns::SAFETY_PREFIX);
        }));

        if (!boolval(System::backup_history_include_manual())) {
            $manual = static::manualFileNames(array_map(fn ($file) => pathinfo($file, PATHINFO_FILENAME), $filenames));
            $filenames = array_values(array_filter($filenames, fn ($file) => !in_array(pathinfo($file, PATHINFO_FILENAME), $manual, true)));
        }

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
     * The backups of these names made by hand (from the screen or the command), as their runs say.
     *
     * @param array<int, string> $names
     * @return array<int, string>
     */
    public static function manualFileNames(array $names): array
    {
        if (count($names) === 0) {
            return [];
        }
        try {
            return BackupRun::query()->where('kind', BackupRun::KIND_BACKUP)
                ->whereIn('triggered_by', [BackupRun::TRIGGER_SCREEN, BackupRun::TRIGGER_COMMAND])
                ->whereIn('file_name', $names)
                ->pluck('file_name')->map(fn ($name) => strval($name))->unique()->values()->all();
        } catch (\Throwable $e) {
            // no record: as before, all of them count
            return [];
        }
    }

    /**
     * The space of the backups (ISS02943): their files and total size, and the free space of the
     * disk when it is a disk of this server (null: not known), low when it is less than
     * exment.backup.low_free_bytes or than two backups of the size of the largest one.
     *
     * @return array{count: int, bytes: int, free: int|null, low: bool}
     */
    public static function space(): array
    {
        $count = 0;
        $bytes = 0;
        $largest = 0;
        $free = null;
        try {
            $disk = \Storage::disk(Define::DISKNAME_BACKUP_SYNC);
            foreach ($disk->files('list') as $file) {
                if (!str_ends_with(strtolower($file), '.zip')) {
                    continue;
                }
                $size = intval($disk->size($file));
                $count++;
                $bytes += $size;
                $largest = max($largest, $size);
            }
            $root = $disk->path('list');
            if ($root !== '' && is_dir($root)) {
                $value = @disk_free_space($root);
                $free = $value === false ? null : intval($value);
            }
        } catch (\Throwable $e) {
            // not known
        }
        $limit = max(intval(config('exment.backup.low_free_bytes', 1073741824)), $largest * 2);

        return ['count' => $count, 'bytes' => $bytes, 'free' => $free, 'low' => $free !== null && $free < $limit];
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

        // never DATA_ENCRYPTION_KEYS (not matched above): a backup alone must not read the
        // encrypted columns (ISS00148, Services\Encryption\DataKeys)
        $ignoreKeys = ['EXMENT_COMPOSER_PATH', 'EXMENT_MYSQL_BIN_DIR'];

        $results = [];
        foreach ($matchKeys as $item) {
            foreach ($item['keys'] as $key) {
                if (is_null($lines = $this->getEnv($key, $file, $item['prefix']))) {
                    continue;
                }

                $results = array_merge(collect($lines)->filter(function ($line) use ($ignoreKeys) {
                    if (in_array($line[0], $ignoreKeys)) {
                        return false;
                    }
                    if (!static::envKept($line[0], \Exceedone\Exment\Services\Encryption\DataKeys::configured())) {
                        $this->leftOut[] = $line[0];
                        return false;
                    }
                    return true;
                })->map(function ($line) {
                    return "{$line[0]}={$line[1]}";
                })->toArray(), $results);
            }
        }

        return implode("\n", $results);
    }

    /**
     * Whether a line of .env goes into a backup (ISS00152). Not the secrets of the EXMENT_
     * settings (EXMENT_LOG_INTEGRITY_KEYS, a password, a token...), which a backup (a zip without a
     * password, often kept elsewhere) must not carry: they are set again on the server a backup is
     * restored to. A name that ends with "_KEY" alone is often the name of a key, not a key
     * (EXMENT_DATA_KEY_VAULT_KEY): only the kinds of keys that are secrets go.
     *
     * APP_KEY stays, with the keys of the encrypted columns too: values are still encrypted with it
     * directly (the keys of the 2-step verification, the secrets of SSO and LDAP, the password
     * columns, the shared links...), unreadable without it. They move to the keys of the columns
     * with the rotation of APP_KEY (stage 3); then it can go. $hasDataKeys is kept for that.
     */
    public static function envKept(string $name, bool $hasDataKeys = false): bool
    {
        if ($name === 'APP_KEY') {
            return true;
        }
        if (str_starts_with($name, 'EXMENT_')
            && preg_match('/(_KEYS|_API_KEY|_SECRET_KEY|_ACCESS_KEY|_PRIVATE_KEY|_SIGNING_KEY|_SECRETS?|_PASSWORD|_PASS|_TOKEN|_CREDENTIALS?)$/', $name) === 1) {
            return false;
        }
        return true;
    }

    /**
     * The fingerprint of an APP_KEY (the first characters of its SHA-256): a restore tells when the
     * site's is another one, without the key in the file of the versions.
     */
    public static function appKeyFingerprint(?string $key): ?string
    {
        return is_nullorempty($key) ? null : substr(hash('sha256', strval($key)), 0, 12);
    }
}
