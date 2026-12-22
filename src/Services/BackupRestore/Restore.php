<?php

namespace Exceedone\Exment\Services\BackupRestore;

use Exceedone\Exment\Database\MySqlConnection;
use Exceedone\Exment\Database\View;
use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Exceptions\RestoreFailedException;
use Exceedone\Exment\Services\CoreExtensions;
use Exceedone\Exment\Services\Installer\EnvTrait;
use Exceedone\Exment\Services\ZipService;
use Exceedone\Exment\Storage\Disk\BackupDiskService;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\BulkLoad\BulkLoadContext;
use Exceedone\Exment\Services\BulkLoad\BulkLoadPreflight;
use Exceedone\Exment\Model\CustomTable;
use File;

class Restore
{
    /**
     * The warnings that some values may not be read after the restore (secrets not on this server,
     * another APP_KEY): the run ends as "warning" and the end screen shows them.
     *
     * @var array<int, string>
     */
    protected $keyWarnings = [];

    /** @return array<int, string> */
    public function keyWarnings(): array
    {
        return $this->keyWarnings;
    }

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
     * What the last restore changed so that the backup fits this version (tables made, index
     * columns made, the migrations run): told on the screen, each one in the log of the run, one
     * line each after the count (what, and the names of its tables, columns or migrations).
     *
     * @var array<int, array{what: string, context: array<string, mixed>}>
     */
    protected $conversions = [];

    /**
     * Whether the update after the last restore (exment:update) was done: the end screen says it.
     *
     * @var bool
     */
    protected $updated = false;

    /**
     * What the last restore converted, in order.
     *
     * @return array<int, array{what: string, context: array<string, mixed>}>
     */
    public function conversions(): array
    {
        return $this->conversions;
    }

    /**
     * Whether the update after the last restore (the same as `php artisan exment:update`) was done.
     */
    public function isUpdated(): bool
    {
        return $this->updated;
    }

    /**
     * The tables with rows set aside by settleAppMigrations() for a migration of the application,
     * put back after migrate (SchemaCheck::putBackKept()).
     *
     * @var array<string, string>
     */
    protected $keptTables = [];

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
        $progress = $this->progress();
        $this->definitionCutShort = false;

        try {
            $progress->stage('verify');
            // the page of the maintenance tells a restore is going on (and comes again by itself);
            // the pages of the backup still answer (BackupRestoreGuard, before the maintenance): the
            // page of "down --render" is given before Laravel starts, but not for its exceptions
            // (a restore of the command: the plain maintenance for every page)
            $through = static::lettingBackupPagesThrough($progress->run());
            try {
                static::downFor($through, function () {
                    \Artisan::call('down', static::downOptions());
                });
            } catch (\Throwable $e) {
                // the page could not be made: the plain one
                static::downFor($through, function () {
                    \Artisan::call('down');
                });
            }

            // check backup execute
            \ExmentDB::checkBackup();

            // unzip backup file (the stage "extract" starts when the file is checked)
            $this->unzipFile($file, $tmp);

            // ask before the first table, file or .env of this installation is replaced
            $this->preflight($file);

            // a backup of a newer Exment is not restored: nothing is changed yet
            $this->refuseNewerBackup();
            // a backup whose database cannot be brought to this version (4.x or older, no rows of
            // the migrations): refused here, nothing is changed yet
            $this->refuseUnusableBackup();

            // before anything is changed: every file to import has data, and the client connects
            \ExmentDB::checkRestore($this->diskService->tmpDiskItem()->dirFullPath());
            $this->definitionCutShort = $this->hasDefinitionCutShort();
            // what the check found, in the log of the run (names and counts, never a value)
            $this->logRestoreChecks($progress);
            $this->conversions = [];
            $this->updated = false;

            $result = 0;

            $progress->stage('load', $this->countDatabaseFiles());

            // the rules of an application before the database is replaced (CoreExtensions::addRestoreRule)
            $this->runRestoreRules('before');

            // the runs of the backup are kept, and put back when the database is replaced
            $progress->databaseReplacing();

            // restore table definition
            $this->restoreDatabase();
            $this->logTablesMade($progress);

            // import tsv file to table
            $this->importTsv();

            // copy directory to temporary folder
            $progress->stage('files');
            if (!$this->copyFiles()) {
                $progress->error('some folders were not copied');
                $result = -1;
            }

            // copy env
            $progress->stage('finish', 2);
            $this->updateEnv();
            // the APP_KEY of the backup is used from here (migrate and exment:update encrypt with it)
            $this->useRestoredAppKey($progress);
            // the secrets the backup did not carry, and this server does not have (ISS00152)
            $missing = $this->missingSecrets();
            if (count($missing) > 0) {
                $this->keyWarnings[] = strval(exmtrans('backup.message.restore_secrets_missing', ['names' => implode(', ', $missing)]));
                $progress->warn(end($this->keyWarnings));
            }
            // the values encrypted with APP_KEY in the data: unreadable with another one
            if ($this->appKeyDiffers()) {
                $this->keyWarnings[] = strval(exmtrans('backup.message.restore_app_key_differs'));
                $progress->warn(end($this->keyWarnings));
            }

            $this->runRestoreRules('after');

            // the data left out of a backup (Backup::DATA_EXCLUDED_TABLES) is imported again
            try {
                \Exceedone\Exment\Services\Lookup\PostalImporter::afterRestore();
            } catch (\Throwable $e) {
                $progress->error('the state of the postal code data was not reset: ' . $e->getMessage());
            }

            // Everything cached so far describes rows that no longer exist, and the migrations
            // below read Exment's own models - clear before, and again after, so the caller
            // starts from a clean cache whichever way the migration step goes.
            System::clearCache();
            $progress->advance(1);

            if (!$this->settleAppMigrations($progress)) {
                // a table with rows in the way of a migration of the application that could not be
                // set aside: a person decides
                $result = -1;
            } elseif (!$this->migrateToCurrentSchema()) {
                $this->putBackKeptTables($progress);
                $progress->error('migrate failed after the database was restored: the schema is still at the version of the backup');
                $result = -1;
            } elseif (!$this->putBackKeptTables($progress) || !$this->checkTables($progress)) {
                // the tables of Exment are not all there: the site cannot be used as it is
                $result = -1;
            } else {
                // the tables made for an older backup: their index columns, as the settings say
                $this->makeIndexColumns($progress);
                // the rest of what `php artisan exment:update` does (the data of the install, the
                // files to publish...): nobody has to run it by hand after a restore
                if (!$this->runUpdate($progress)) {
                    $result = -1;
                }
                // the encrypted values of the backup: read with the keys of this site?
                $this->checkReadableValues($progress);
            }

            // after migrate: the views read the columns of the current schema
            if (!$this->rebuildViews()) {
                $progress->error('the views could not be made after the database was restored');
                $result = -1;
            }

            // the log of the run, the command and the history of the screen. Here: the log files
            // of the backup replace the log (copyFiles())
            if ($this->definitionCutShort) {
                $progress->warn(strval(exmtrans('backup.message.restore_definition_incomplete')));
            }
            // the backup was changed to fit this version: said on the screen, the details in the log
            if (count($this->conversions) > 0) {
                $this->logConversions($progress);
            }

            System::clearCache();

            $progress->databaseReplaced();
            $progress->advance(1);

            return $result;
        } catch (\Exception $e) {
            throw $e;
        } finally {
            // a restore that stopped half way: the record is written again all the same
            $progress->databaseReplaced();
            \Artisan::call('up');
            $this->diskService?->deleteTmpDirectory();
        }
    }


    /**
     * What a restore of a stored backup replaces (ISS02943), read from its entries without
     * extracting it: the database (its tables), the folders (their files and size), the
     * settings, and the versions it was made on. Null when the file cannot be read here (a
     * backup on another disk is not downloaded only for this).
     *
     * @return array<string, mixed>|null
     */
    public function preview(string $fileKey): ?array
    {
        if (!static::isListedFileKey($fileKey)) {
            return null;
        }
        $this->initBackupRestore($fileKey);
        try {
            $path = $this->disk()->path($this->diskService->diskItem()->filePath());
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_file($path)) {
            return null;
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return null;
        }
        try {
            $tables = 0;
            $hasDefinition = false;
            $folders = [];
            $env = false;
            $versions = null;
            $def = strval(config('exment.backup_info.def_file', 'table_definition.sql'));
            // only the list of the entries is read (and the small file of the versions): a very
            // large backup is counted up to a number of entries, and said so
            $count = min($zip->numFiles, static::previewMaxEntries());
            for ($i = 0; $i < $count; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    continue;
                }
                $name = strval($stat['name']);
                if (str_ends_with($name, '/')) {
                    continue;
                }
                if (!str_contains($name, '/')) {
                    if ($name === $def) {
                        $hasDefinition = true;
                    } elseif (preg_match('/\.(sql|tsv)$/i', $name)) {
                        $tables++;
                    } elseif ($name === '.env') {
                        $env = true;
                    } elseif ($name === Define::BACKUP_VERSION_FILE && intval($stat['size']) <= static::PREVIEW_MAX_VERSION_BYTES) {
                        $versions = json_decode_ex(strval($zip->getFromIndex($i)), true);
                    }
                    continue;
                }
                $setting = BackupTarget::dirOrDisk(explode('/', '/' . $name));
                $key = isset($setting) ? strval($setting[2]) : strval(explode('/', $name)[0]);
                $folders[$key] = [
                    'files' => intval($folders[$key]['files'] ?? 0) + 1,
                    'bytes' => intval($folders[$key]['bytes'] ?? 0) + intval($stat['size']),
                ];
            }
            return [
                'database' => $hasDefinition || $tables > 0,
                'tables' => $tables,
                'folders' => $folders,
                'env' => $env,
                'exment' => is_array($versions) ? array_get($versions, 'exment') : null,
                'laravel' => is_array($versions) ? array_get($versions, 'laravel') : null,
                'current_exment' => \Exment::getExmentCurrentVersion(),
                'current_laravel' => app()->version(),
                'bytes' => intval(@filesize($path)),
                // no file of the versions: a backup made before v7.0 (or not by Exment)
                'old_format' => !is_array($versions),
                'partial' => $zip->numFiles > $count,
            ];
        } finally {
            $zip->close();
        }
    }

    /** The entries of a zip read at most for the preview (config exment.backup.preview_max_entries). */
    public static function previewMaxEntries(): int
    {
        return max(1, intval(config('exment.backup.preview_max_entries', 200000)));
    }

    /** The file of the versions in a zip is read for the preview up to this size. */
    public const PREVIEW_MAX_VERSION_BYTES = 65536;

    /**
     * Whether a name can be of a backup in the list: the names Exment gives (and the screen
     * allows), or the name of a zip put in the folder of the list by hand, as the list shows it
     * (Restore::list(): any *.zip there, e.g. a backup of v6 copied there as "v6_backup.zip").
     * Never a path: no separator, no control character, no hidden file ("..").
     */
    public static function isListedFileKey(string $fileKey): bool
    {
        if (preg_match('/^' . Define::RULES_REGEX_BACKUP_FILENAME . '$/u', $fileKey)) {
            return true;
        }
        if ($fileKey === '' || !mb_check_encoding($fileKey, 'UTF-8') || mb_strlen($fileKey) > 200) {
            return false;
        }
        if (str_starts_with($fileKey, '.') || preg_match('/[\/\\\\\x00-\x1f\x7f]/u', $fileKey)) {
            return false;
        }

        return true;
    }

    /**
     * Whether the maintenance of this restore lets the pages of the backup through: a restore
     * started on the screen only (it has the token of its state, BackupRestoreGuard answers them).
     * A restore of the command: the plain maintenance (503) for every page.
     */
    public static function lettingBackupPagesThrough(?\Exceedone\Exment\Model\BackupRun $run): bool
    {
        return isset($run) && BackupRuns::hasStateToken($run->uuid);
    }

    protected static function downFor(bool $through, \Closure $down): void
    {
        if ($through) {
            static::passBackupPagesThroughMaintenance($down);
            return;
        }
        $down();
    }

    /**
     * Run the "down" of a restore with the pages of the backup among its exceptions (written in
     * the file of the maintenance): those requests reach Laravel, where BackupRestoreGuard answers
     * them while the restore goes on (or the maintenance answers 503). Only this "down": an
     * ordinary one has no exception.
     */
    protected static function passBackupPagesThroughMaintenance(\Closure $down): void
    {
        $middleware = \Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance::class;
        $prefix = trim(strval(config('admin.route.prefix')), '/');
        $base = $prefix === '' ? '' : $prefix . '/';
        $middleware::except([$base . 'backup', $base . 'backup/runs/*']);
        try {
            $down();
        } finally {
            $middleware::flushState();
        }
    }

    /**
     * The options of "down" during a restore (ISS02943): the page "a restore is going on".
     *
     * @return array<string, mixed>
     */
    public static function downOptions(): array
    {
        return ['--render' => 'exment::backup.restoring', '--retry' => 30, '--refresh' => 15];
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
            // the schema of the backup, not the one this process started with
            SchemaCheck::forgetProcessCaches();
            $before = static::ranMigrations();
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
            // the migrations run for the version of the backup, in the log of the run
            // from the table of the migrations (the output of migrate differs between the versions
            // of Laravel; it is read too, for a migration the table does not show)
            $ran = array_values(array_unique(array_merge(array_values(array_diff(static::ranMigrations(), $before)), static::migrationsRan(strval($output)))));
            if (count($ran) > 0) {
                $this->progress()->info('migrate: the database brought to this version', ['migrations' => $ran]);
                $this->converted('the database brought to this version (migrate)', ['migrations' => $ran]);
            }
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
     * BulkLoadPreflight for this restore: the target is the whole database of the connection;
     * the tables the unzipped backup holds data files for are backup metadata. Throws to refuse.
     *
     * @param string|null $file
     */
    protected function preflight($file): void
    {
        $directory = $this->diskService->tmpDiskItem()->dirFullPath();
        $definition = config('exment.backup_info.def_file');
        $tables = [];
        if (\File::isDirectory($directory)) {
            foreach (\File::files($directory) as $item) {
                if (!preg_match('/\.(sql|tsv)$/i', $item->getFilename()) || $item->getFilename() === $definition) {
                    continue;
                }
                $tables[] = $item->getBasename('.' . $item->getExtension());
            }
        }
        $tables = array_values(array_unique($tables));
        sort($tables);

        app(BulkLoadPreflight::class)->check(BulkLoadContext::restore(
            \DB::getDefaultConnection(),
            is_null($file) ? null : strval($file),
            $directory,
            $tables,
            is_string($definition) && \File::exists(path_join($directory, $definition))
        ));
    }

    /**
     * After migrate: the tables with rows set aside for a migration of the application, back under
     * their names. False (told) when one stays under its kept name.
     */
    protected function putBackKeptTables(RunProgress $progress): bool
    {
        if (count($this->keptTables) === 0) {
            return true;
        }
        $left = SchemaCheck::putBackKept($this->keptTables);
        $this->keptTables = [];
        if (count($left) === 0) {
            return true;
        }
        $progress->error('tables set aside for a migration could not be put back: ' . json_encode($left));
        \Log::error('Restore: tables set aside for a migration of the application not put back.', $left);
        return false;
    }

    /**
     * After the database is brought to this version: `php artisan exment:update --force`, as a
     * person would run it after a restore of an older backup (the data of the install, the files to
     * publish, the site marked installed). Said on the screen; false when it fails.
     */
    protected function runUpdate(RunProgress $progress): bool
    {
        // the rows are the ones of the backup: the update looks at the encrypted columns again
        try {
            \Exceedone\Exment\Services\Encryption\PlainValues::forgetChecked();
        } catch (\Throwable $e) {
        }
        try {
            $exitCode = \Artisan::call('exment:update', ['--force' => true, '--no-composer' => true]);
        } catch (\Throwable $e) {
            \Log::error('Restore: exment:update threw after restoring the database.', ['exception' => $e]);
            $progress->error(strval(exmtrans('backup.message.restore_update_failed')));
            return false;
        }
        if ($exitCode !== 0) {
            \Log::error('Restore: exment:update failed after restoring the database.', ['exitCode' => $exitCode, 'output' => \Artisan::output()]);
            $progress->error(strval(exmtrans('backup.message.restore_update_failed')));
            return false;
        }
        // on the screen too (the end of the progress, the command), not only in the log
        $progress->notice(strval(exmtrans('backup.message.restore_updated')));
        $this->updated = true;
        return true;
    }

    /**
     * Before migrate: the migrations of the application (the default ones of the Laravel skeleton)
     * whose tables the backup of an older Exment has under other records (SchemaCheck). In the log;
     * false when a table with rows is in the way.
     */
    protected function settleAppMigrations(RunProgress $progress): bool
    {
        try {
            $settled = SchemaCheck::settleAppMigrations();
        } catch (\Throwable $e) {
            $progress->error('the migrations of the application could not be checked: ' . $e->getMessage());
            return false;
        }
        $this->keptTables = $settled['kept'];
        if (count($settled['recorded']) > 0 || count($settled['dropped']) > 0 || count($this->keptTables) > 0) {
            $progress->info('migrations of the application whose tables the backup has: recorded as run, or their empty tables made again', $settled);
            $this->converted('migrations of the application whose tables the backup has: recorded as run, or their empty tables made again', array_filter([
                'recorded' => $settled['recorded'],
                'dropped' => $settled['dropped'],
                'kept' => $this->keptTables,
            ], fn ($value) => count($value) > 0));
        }
        if (count($settled['conflicts']) > 0) {
            $tables = implode(', ', array_unique(array_merge(...array_values($settled['conflicts']))));
            $progress->error(strval(exmtrans('backup.message.restore_app_migration_conflict', ['tables' => $tables, 'migrations' => implode(', ', array_keys($settled['conflicts']))])));
            \Log::error('Restore: migrations of the application in the way of tables with rows.', $settled['conflicts']);
            return false;
        }
        return true;
    }

    /**
     * After migrate: the tables of Exment's migrations are all there. A migration recorded as run
     * whose tables are missing (the backup had its record, not its table) is run again; a table
     * still missing after that is an error, with the tables named (SchemaCheck).
     */
    protected function checkTables(RunProgress $progress): bool
    {
        try {
            $missing = SchemaCheck::missing();
            if (count($missing) === 0) {
                return true;
            }
            $forgotten = SchemaCheck::forget($missing);
            $progress->info('tables missing although their migrations are recorded: the migrations run again', ['missing' => $missing, 'run again' => $forgotten]);
            if (count($forgotten) > 0) {
                $this->converted('tables missing although their migrations were recorded: the migrations run again', ['missing' => $missing, 'run again' => $forgotten]);
                if (!$this->migrateToCurrentSchema()) {
                    $progress->error('migrate failed after the database was restored: the schema is still at the version of the backup');
                    return false;
                }
                $missing = SchemaCheck::missing();
            }
            if (count($missing) === 0) {
                return true;
            }
            $tables = implode(', ', array_unique(array_merge(...array_values($missing))));
            $progress->error(strval(exmtrans('backup.message.restore_tables_missing', ['tables' => $tables])));
            \Log::error('Restore: tables of Exment missing after migrate.', ['missing' => $missing]);
            return false;
        } catch (\Throwable $e) {
            $progress->error('the tables could not be checked after the database was restored: ' . $e->getMessage());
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
            View\SystemViews::rebuild();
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
        \ExmentDB::importTsv($this->diskService->tmpDiskItem()->dirFullPath(), function (array $info) {
            $this->databaseProgress($info);
        });
    }

    /**
     * The files of the database in the backup (the units of the stage "database").
     */
    protected function countDatabaseFiles(): int
    {
        $dir = $this->diskService->tmpDiskItem()->dirFullPath();
        if (!\File::isDirectory($dir)) {
            return 0;
        }
        return count(array_filter(\File::files($dir), function ($file) {
            return preg_match('/.+\.(sql|tsv)$/i', $file->getFilename()) && !preg_match('/^view_.*/i', $file->getFilename());
        }));
    }

    /**
     * A file of the database is restored (ExmentDB::restoreDatabase / importTsv).
     *
     * @param array<string, mixed> $info
     */
    protected function databaseProgress(array $info): void
    {
        $progress = $this->progress();
        $table = $info['table'] ?? '(definition)';
        $exitCode = intval($info['exit_code'] ?? 0);
        if ($exitCode !== 0) {
            $progress->error('a file of the database was not restored', ['table' => $table, 'exit_code' => $exitCode]);
        }
        $progress->info('table', array_filter(['table' => $table, 'rows' => $info['rows'] ?? null, 'bytes' => $info['bytes'] ?? null], fn ($v) => $v !== null));
        $progress->advance(1, 1, intval($info['bytes'] ?? 0));
        $progress->heartbeat();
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
        $progress = $this->progress();
        $progress->total(count($directories));
        // a folder of this server is copied whole once (it was copied again for each of its
        // folders, ISS02943)
        $copiedLocal = [];
        // the files of a disk (attachments, plugins): written and the same, for each target
        $diskCounts = [];

        foreach ($directories as $directory) {
            $progress->advance(1);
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
            // the logs of now are kept: what this restore logs, and what came before it
            if ($setting[2] == BackupTarget::LOG) {
                if (!isset($logsKept)) {
                    $logsKept = true;
                    $progress->info('the log files of now are kept (not replaced)');
                }
                continue;
            }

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
                    $progress->warn('a folder that is not writable was skipped', ['target' => $setting[2] ?? $keyname]);
                    continue;
                }

                if (isset($copiedLocal[$keyname])) {
                    continue;
                }
                $copiedLocal[$keyname] = true;

                [$success, $copied, $same] = $this->copyLocalDirectory($fromDirectory, $topath);
                if (!$success) {
                    $progress->error('a folder was not copied', ['target' => $setting[2] ?? $keyname]);
                    $result = false;
                } else {
                    $progress->info('folder', ['target' => $setting[2] ?? $keyname, 'copied' => $copied, 'unchanged' => $same]);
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
                    $target = strval($setting[2]);
                    $diskCounts[$target] = $diskCounts[$target] ?? ['copied' => 0, 'unchanged' => 0];
                    // the same file is there already: not written again (ISS02943)
                    if ($this->isSameOnDisk($disk, $path, $tmpDisk->path($file))) {
                        $diskCounts[$target]['unchanged']++;
                        continue;
                    }
                    $diskCounts[$target]['copied']++;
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

        foreach ($diskCounts as $target => $counts) {
            $progress->info('folder', ['target' => $target, 'copied' => $counts['copied'], 'unchanged' => $counts['unchanged']]);
        }

        if ($this->configSkipped) {
            \Log::warning('Exment: restore skipped the config files of the backup: ' . $this->getBackupLaravelVersionText());
            $progress->info('config skipped', ['versions' => $this->getBackupLaravelVersionText()]);
        }

        return $result;
    }

    /**
     * Copy a folder of the backup over a folder of this server, as File::copyDirectory, without
     * writing again a file that is the same already (its size and its sha1) (ISS02943).
     *
     * @return array{0: bool, 1: int, 2: int} done, the files written, the files the same
     */
    protected function copyLocalDirectory(string $from, string $to): array
    {
        if (!\File::isDirectory($from)) {
            return [false, 0, 0];
        }
        $skip = boolval(config('exment.backup.skip_unchanged', true));
        $copied = 0;
        $same = 0;
        try {
            \File::ensureDirectoryExists($to);
            foreach (\File::allDirectories($from) as $directory) {
                \File::ensureDirectoryExists(path_join($to, ltrim(substr($directory, strlen($from)), '\\/')));
            }
            foreach (\File::allFiles($from, true) as $file) {
                $dest = path_join($to, $file->getRelativePathname());
                if ($skip && static::isSameFile($file->getPathname(), $dest)) {
                    $same++;
                    continue;
                }
                \File::ensureDirectoryExists(dirname($dest));
                if (!@copy($file->getPathname(), $dest)) {
                    return [false, $copied, $same];
                }
                $copied++;
            }
        } catch (\Throwable $e) {
            return [false, $copied, $same];
        }
        return [true, $copied, $same];
    }

    /**
     * Whether two files of this server are the same (their size, then their sha1).
     */
    public static function isSameFile(string $a, string $b): bool
    {
        if (!is_file($a) || !is_file($b) || filesize($a) !== filesize($b)) {
            return false;
        }
        $hashA = hash_file('sha1', $a);
        return $hashA !== false && $hashA === hash_file('sha1', $b);
    }

    /**
     * Whether the file of a disk is the same as the file of the backup (its size, then its md5).
     *
     * @param \Illuminate\Contracts\Filesystem\Filesystem $disk
     */
    protected function isSameOnDisk($disk, string $path, string $local): bool
    {
        if (!boolval(config('exment.backup.skip_unchanged', true))) {
            return false;
        }
        try {
            if (!is_file($local) || !$disk->exists($path) || intval($disk->size($path)) !== intval(filesize($local))) {
                return false;
            }
            if (!method_exists($disk, 'checksum')) {
                return false;
            }
            $checksum = $disk->checksum($path, ['checksum_algo' => 'md5']);
            return is_string($checksum) && $checksum !== '' && hash_equals(strval(md5_file($local)), $checksum);
        } catch (\Throwable $e) {
            return false;
        }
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
    /**
     * The check before a restore, in the log of the run: the definition (complete or cut short,
     * and how many tables), and each table it does not have with what is done with it.
     */
    protected function logRestoreChecks(RunProgress $progress): void
    {
        $connection = \DB::connection();
        if (!$connection instanceof MySqlConnection) {
            return;
        }
        foreach ($connection->restoreChecks() as $check) {
            $progress->info('check: ' . strval($check['check'] ?? ''), $check);
        }
    }

    /**
     * One thing the restore changed so that the backup fits this version.
     *
     * @param array<string, mixed> $context the names of its tables, columns or migrations (never a value)
     */
    protected function converted(string $what, array $context = []): void
    {
        $this->conversions[] = ['what' => $what, 'context' => $context];
    }

    /**
     * The count of the conversions on the screen, then each of them in the log, one line each
     * ("converted 1/2: ..."), so the count can be checked.
     */
    protected function logConversions(RunProgress $progress): void
    {
        $count = count($this->conversions);
        $progress->warn(strval(exmtrans('backup.message.restore_converted', ['count' => $count])));
        foreach (array_values($this->conversions) as $index => $conversion) {
            $progress->info(sprintf('converted %d/%d: %s', $index + 1, $count, $conversion['what']), $conversion['context']);
        }
    }

    /**
     * The tables made because the definition of the backup did not have them, in the log.
     */
    protected function logTablesMade(RunProgress $progress): void
    {
        $connection = \DB::connection();
        if (!$connection instanceof MySqlConnection) {
            return;
        }
        foreach ($connection->tablesMade() as $table => $like) {
            $progress->info('converted: table made', ['table' => $table, 'like' => $like, 'reason' => 'not in the table definition of the backup']);
            $this->converted('table made (not in the table definition of the backup)', ['table' => $table, 'like' => $like]);
        }
    }

    /**
     * The index columns of the custom tables whose table was made by this restore, as their
     * columns say (index_enabled), after the schema is at this version.
     */
    protected function makeIndexColumns(RunProgress $progress): void
    {
        $connection = \DB::connection();
        if (!$connection instanceof MySqlConnection) {
            return;
        }
        foreach (array_keys($connection->tablesMade()) as $table) {
            if (!preg_match('/^exm__(.+)$/', $table, $m)) {
                continue;
            }
            try {
                $customTable = CustomTable::query()->where('suuid', $m[1])->first();
                if (!isset($customTable)) {
                    $progress->warn('converted: no table settings for the table made', ['table' => $table]);
                    continue;
                }
                foreach ($customTable->custom_columns as $column) {
                    if (!boolval($column->index_enabled)) {
                        continue;
                    }
                    // the index column as the backup had it; never the numeric index column (exment:index-numeric)
                    $resume = \Exceedone\Exment\Services\Search\NumericIndexColumn::suspendAutoCreate();
                    try {
                        $column->alterColumn();
                    } finally {
                        $resume();
                    }
                    $progress->info('converted: index column made', ['table' => $table, 'column' => strval($column->column_name)]);
                    $this->converted('index column made', ['table' => $table, 'column' => strval($column->column_name)]);
                }
            } catch (\Throwable $e) {
                // the data is restored: the index columns can be made again by saving the columns
                $progress->error('the index columns of a table made were not made', ['table' => $table, 'reason' => get_class($e)]);
            }
        }
    }

    /**
     * The migrations recorded as run ([] when the table is not there).
     *
     * @return array<int, string>
     */
    protected static function ranMigrations(): array
    {
        try {
            if (!\Schema::hasTable('migrations')) {
                return [];
            }
            return array_map('strval', \DB::table('migrations')->pluck('migration')->all());
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * The names of the migrations in the output of migrate.
     *
     * @return array<int, string>
     */
    protected static function migrationsRan(string $output): array
    {
        preg_match_all('/^\s*(\d{4}_\d{2}_\d{2}_\d{6}_[A-Za-z0-9_]+)/m', $output, $m);

        return array_values(array_unique($m[1]));
    }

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
        return $this->getBackupRecordedVersion('laravel');
    }

    /**
     * Get the Exment version the backup was taken on, null if the backup does not record it.
     */
    protected function getBackupExmentVersion(): ?string
    {
        return $this->getBackupRecordedVersion('exment');
    }

    /**
     * A version written in the version file of the unzipped backup ('exment', 'laravel').
     */
    protected function getBackupRecordedVersion(string $key): ?string
    {
        $file = path_join($this->diskService->tmpDiskItem()->dirFullPath(), Define::BACKUP_VERSION_FILE);
        if (!\File::exists($file)) {
            return null;
        }

        return static::versionOf(\File::get($file), $key);
    }

    /**
     * A version in the text of a version file, null when it is not there.
     */
    protected static function versionOf(?string $json, string $key): ?string
    {
        $versions = is_string($json) ? json_decode_ex($json, true) : null;
        $version = is_array($versions) ? array_get($versions, $key) : null;

        return is_string($version) && $version !== '' ? $version : null;
    }

    /**
     * Stop the restore of a backup made by a newer Exment than the one running.
     *
     * The tables of a newer Exment have the migrations and columns of that version: this code
     * cannot use them, and `migrate` cannot take them back. A backup that does not say its
     * version (made before it was recorded), or a version that cannot be compared (a development
     * build), is restored all the same with a warning: an existing backup is never blocked.
     *
     * @throws RestoreFailedException nothing was restored
     */
    protected function refuseNewerBackup(): void
    {
        $file = path_join($this->diskService->tmpDiskItem()->dirFullPath(), Define::BACKUP_VERSION_FILE);
        static::refuseNewerStorageFormat(\File::exists($file) ? \File::get($file) : null);
        $backup = $this->getBackupExmentVersion();
        $current = \Exment::getExmentCurrentVersion();
        $newer = static::isNewerExmentVersion($backup, $current);
        if ($newer === true) {
            throw static::newerBackupException(strval($backup), strval($current));
        }
        if ($newer === null) {
            $context = ['backup' => $backup ?? '(not recorded)', 'current' => $current ?? '(unknown)'];
            if ($this->isOlderLineBackup()) {
                // a backup of 7.3 or before on this Exment: expected, not a warning
                \Log::info('Restore: the Exment version of the backup could not be compared with the running one; the backup is of an older line of Exment. It is restored.', $context);
                $this->progress()->notice(strval(exmtrans('backup.message.restore_version_older')), $context);
                return;
            }
            \Log::warning('Restore: the Exment version of the backup could not be compared with the running one. The backup is restored all the same.', $context);
            $this->progress()->warn(strval(exmtrans('backup.message.restore_version_not_compared', [
                'backup' => $backup ?? '-',
                'current' => $current ?? '-',
            ])), $context);
        }
    }

    /**
     * Whether a backup whose Exment version could not be compared is clearly of an older line of
     * Exment than this one: it has no version file (backups of 6.x and older did not write it), or the
     * Laravel version it records is of an older major version than the running one (7.3 runs on
     * Laravel 12, 8.0 on Laravel 13).
     */
    protected function isOlderLineBackup(): bool
    {
        $file = path_join($this->diskService->tmpDiskItem()->dirFullPath(), Define::BACKUP_VERSION_FILE);
        if (!\File::exists($file)) {
            return true;
        }
        $laravel = $this->getBackupLaravelVersion();
        $backupMajor = is_null($laravel) ? null : $this->getMajorVersion($laravel);
        $currentMajor = $this->getMajorVersion(app()->version());

        return !is_null($backupMajor) && !is_null($currentMajor) && $backupMajor < $currentMajor;
    }

    /**
     * The same check before the restore starts (before the backup of the data now and the
     * maintenance), read from the zip without extracting it: a stored backup of this server, or
     * an uploaded file (with $tmp). Nothing is said when the file cannot be read here: execute()
     * checks it again once it is extracted.
     *
     * @throws RestoreFailedException nothing was restored
     */
    public static function refuseNewerBackupFile(?string $file, ?bool $tmp = null): void
    {
        $path = static::localZipPath($file, $tmp);
        if (is_null($path)) {
            return;
        }
        // read only: closing an archive without entries (a file of 0 bytes) would delete it
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return;
        }
        try {
            $json = $zip->getFromName(Define::BACKUP_VERSION_FILE);
            $unusable = BackupCompatibility::problemOfZip($zip);
        } finally {
            $zip->close();
        }
        static::refuseNewerStorageFormat(is_string($json) ? $json : null);
        $backup = static::versionOf(is_string($json) ? $json : null, 'exment');
        $current = \Exment::getExmentCurrentVersion();
        if (static::isNewerExmentVersion($backup, $current) === true) {
            throw static::newerBackupException(strval($backup), strval($current));
        }
        if (isset($unusable)) {
            throw RestoreFailedException::nothingChanged($unusable);
        }
    }

    /**
     * Stop the restore of a backup whose database cannot be brought to this version
     * (BackupCompatibility): made by Exment 4.x or older, or without the rows of the migrations.
     *
     * @throws RestoreFailedException nothing was restored
     */
    protected function refuseUnusableBackup(): void
    {
        $dir = $this->diskService->tmpDiskItem()->dirFullPath();
        $def = path_join($dir, strval(config('exment.backup_info.def_file', 'table_definition.sql')));
        $file = path_join($dir, BackupCompatibility::migrationsFile());
        $sql = \File::exists($file) ? strval(\File::get($file)) : null;
        $migrations = is_null($sql) ? [] : BackupCompatibility::migrationsIn($sql);
        $this->progress()->info('check: the migrations of the backup', [
            'count' => count($migrations),
            'newest' => BackupCompatibility::newest($migrations) ?? '(none)',
        ]);
        $problem = BackupCompatibility::problem(\File::exists($def), $sql, fn () => strval(\File::get($def)));
        if (isset($problem)) {
            throw RestoreFailedException::nothingChanged($problem);
        }
    }

    /**
     * After .env is restored: its APP_KEY (the one of the backup) for the rest of this process.
     * The migrations and exment:update after the restore encrypt values (the tokens of the shared
     * links, the secrets moved): with the key this process started with, those values could not
     * be read by the restored site.
     */
    protected function useRestoredAppKey(RunProgress $progress): void
    {
        $env = \File::exists(base_path('.env')) ? strval(\File::get(base_path('.env'))) : '';
        if (preg_match('/^[ \t]*APP_KEY[ \t]*=[ \t]*"?([^"\r\n]*)"?/m', $env, $m) !== 1) {
            return;
        }
        $key = trim($m[1]);
        if ($key === '' || hash_equals(strval(config('app.key')), $key)) {
            return;
        }
        static::useAppKey($key);
        $progress->info('the APP_KEY of the restored .env is used for the rest of the restore (migrate, update)');
    }

    /**
     * Use an APP_KEY in this process: the config, and the encrypter made again with it.
     */
    public static function useAppKey(string $key): void
    {
        config(['app.key' => $key]);
        app()->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('encrypter');
    }

    /**
     * After the update: whether the encrypted values of the restored data are read with the keys of
     * this site. Values encrypted with the APP_KEY of another site (a backup without .env, or the
     * APP_KEY changed by hand), and values of encrypted columns whose keys (DATA_ENCRYPTION_KEYS)
     * this site does not have, are told with the steps; the run ends as "warning". Counts and key
     * ids only, never a value.
     */
    protected function checkReadableValues(RunProgress $progress): void
    {
        try {
            $unreadable = [];
            foreach (\Exceedone\Exment\Services\Encryption\AppKeyMigration::status() as $kind => $counts) {
                $count = intval($counts['unreadable'] ?? 0);
                if ($count > 0) {
                    $unreadable[$kind] = $count;
                }
            }
            if (count($unreadable) > 0) {
                $progress->info('encrypted values not read with the keys of this site', $unreadable);
                // the fingerprint of the backup already told another APP_KEY: the counts in the log only
                if (!in_array(strval(exmtrans('backup.message.restore_app_key_differs')), $this->keyWarnings, true)) {
                    $this->keyWarnings[] = strval(exmtrans('backup.message.restore_values_unreadable', [
                        'count' => array_sum($unreadable),
                        'kinds' => implode(', ', array_keys($unreadable)),
                    ]));
                    $progress->warn(end($this->keyWarnings));
                }
            }
        } catch (\Throwable $e) {
            $progress->info('the encrypted values could not be checked: ' . get_class($e));
        }

        try {
            $check = \Exceedone\Exment\Services\Encryption\DataKeyCheck::run();
            if (\Exceedone\Exment\Services\Encryption\DataKeyCheck::hasProblem($check)) {
                $ids = array_values(array_unique(array_merge(array_keys($check['missing']), array_keys($check['failed']))));
                $progress->info('values of encrypted columns not read with the keys of this site', ['missing' => $check['missing'], 'failed' => $check['failed']]);
                $this->keyWarnings[] = strval(exmtrans('backup.message.restore_data_keys_missing', ['ids' => implode(', ', array_map('strval', $ids))]));
                $progress->warn(end($this->keyWarnings));
            }
        } catch (\Throwable $e) {
            $progress->info('the keys of the encrypted columns could not be checked: ' . get_class($e));
        }
    }

    /**
     * The path of the zip of a restore on this server, null when it is not here (a backup on
     * another disk is read once it is downloaded, in execute()).
     */
    protected static function localZipPath(?string $file, ?bool $tmp): ?string
    {
        if (is_nullorempty($file)) {
            return null;
        }
        try {
            if (boolval($tmp)) {
                $path = getFullpath(strval($file), Define::DISKNAME_ADMIN_TMP);
            } else {
                $fileKey = strval(pathinfo(strval($file), PATHINFO_FILENAME));
                if (!static::isListedFileKey($fileKey)) {
                    return null;
                }
                $restore = (new self())->initBackupRestore($fileKey);
                $path = $restore->disk()->path($restore->diskService()->diskItem()->filePath());
            }
        } catch (\Throwable $e) {
            return null;
        }

        return is_string($path) && is_file($path) ? $path : null;
    }

    /**
     * Whether a backup made by Exment $backup is newer than the running Exment $current. Compared
     * as Exment::classifyVersion() does (version_compare, without the leading "v"): a pre-release
     * is older than its release (7.3.0-rc2 < 7.3.0).
     *
     * A development build (installed from a branch: composer records "dev-develop/7.3.3", or the
     * alias "7.3.x-dev") has no version of its own, only the line of Exment it is on: it is
     * compared by that line (major.minor). A backup of another line is older or newer than it; a
     * release of the same line is not newer than the development branch of that line (the branch
     * carries every release of its line; develop/7.3.3 is the 7.3 line, of 7.3.10 and after).
     *
     * Null when they cannot be compared: a version that is not known, a development build whose
     * line is not in its name (dev-master, dev-fix/...), or a development build of the same line
     * as a release or another development build.
     */
    public static function isNewerExmentVersion(?string $backup, ?string $current): ?bool
    {
        $backup = ltrim(trim(strval($backup)), 'vV');
        $current = ltrim(trim(strval($current)), 'vV');
        $released = [];
        $lines = [];
        foreach (['backup' => $backup, 'current' => $current] as $key => $version) {
            if ($version === '') {
                return null;
            }
            $released[$key] = !\Exment::isDevVersion($version) && !static::isLineBranch($version)
                && preg_match('/^\d+\.\d+/', $version) === 1;
            $lines[$key] = static::lineOfVersion($version);
            if (!$released[$key] && is_null($lines[$key])) {
                return null;
            }
        }

        if ($released['backup'] && $released['current']) {
            return version_compare($backup, $current, '>');
        }

        $byLine = version_compare(strval($lines['backup']), strval($lines['current']));
        if ($byLine !== 0) {
            return $byLine > 0;
        }
        // the same line: a release is not newer than the development branch of its line
        if ($released['backup'] && static::isLineBranch($current)) {
            return false;
        }

        return null;
    }

    /**
     * The line of Exment (major.minor, "7.3") of a version: of a release ("v7.3.9", "7.3.0-rc2"),
     * of the development branch of a line ("dev-develop/7.3.3", "dev-release/7.3.10") or of its
     * alias ("7.3.x-dev", "7.3.x", "7.3.9999999.9999999-dev"). Null when it is not in the name.
     */
    protected static function lineOfVersion(string $version): ?string
    {
        $version = ltrim(trim($version), 'vV');
        if (preg_match('/^dev-(?:develop|release)\/v?(\d+)\.(\d+)(?:\.\d+)?$/i', $version, $matches) === 1
            || preg_match('/^(\d+)\.(\d+)(?:\.|-|$)/', $version, $matches) === 1) {
            return $matches[1] . '.' . $matches[2];
        }
        return null;
    }

    /**
     * Whether a development build is of the development branch of a whole line ("dev-develop/7.3.3",
     * "7.3.x-dev"), which carries every release of that line. A release branch (dev-release/7.3.10)
     * is of one version still being made, not of the line.
     */
    protected static function isLineBranch(string $version): bool
    {
        $version = ltrim(trim($version), 'vV');
        return preg_match('/^dev-develop\/v?\d+\.\d+(?:\.\d+)?$/i', $version) === 1
            || preg_match('/^\d+\.\d+\.(?:x|9999999(?:\.9999999)?)(?:-dev)?$/i', $version) === 1;
    }

    /**
     * Stop the restore of a backup whose values are stored in a format this Exment does not read (Backup::STORAGE_FORMAT:
     * tables without the JSON copy of their single-valued columns, physical-only storage). A backup without the format
     * (made before it was recorded) is of format 1.
     *
     * @param string|null $json the text of the version file of the backup
     * @throws RestoreFailedException nothing was restored
     */
    public static function refuseNewerStorageFormat(?string $json): void
    {
        $info = is_string($json) ? json_decode_ex($json, true) : null;
        if (!is_array($info)) {
            return;
        }
        $format = intval($info['storage_format'] ?? 1);
        if ($format <= Backup::STORAGE_FORMAT) {
            return;
        }
        $list = $info['storage_physical_only'] ?? null;
        $tables = is_array($list) ? implode(', ', array_map('strval', $list)) : '-';
        throw RestoreFailedException::nothingChanged(strval(exmtrans('backup.message.restore_storage_format', [
            'tables' => $tables,
            'backup' => strval($info['exment'] ?? '-'),
        ])));
    }

    protected static function newerBackupException(string $backup, string $current): RestoreFailedException
    {
        return RestoreFailedException::nothingChanged(strval(exmtrans('backup.message.restore_newer_version', [
            'backup' => $backup,
            'current' => $current,
        ])));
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
     * The names of the secrets of .env a backup left out (Backup::ENV_LEFT_OUT) that the .env of
     * this server does not have: to be set again by hand (their values were never in the backup).
     *
     * @return array<int, string>
     */
    public function missingSecrets(): array
    {
        $file = path_join($this->diskService->tmpDiskItem()->dirFullPath(), Backup::ENV_LEFT_OUT);
        if (!\File::exists($file)) {
            return [];
        }
        $env = \File::exists(base_path('.env')) ? strval(\File::get(base_path('.env'))) : '';
        return static::missingNames(strval(\File::get($file)), $env);
    }

    /**
     * Whether the APP_KEY of this site (after the restore of .env) is not the one that encrypted
     * the data of the backup (its fingerprint in the file of the versions); false when it is not known.
     */
    public function appKeyDiffers(): bool
    {
        $file = path_join($this->diskService->tmpDiskItem()->dirFullPath(), Define::BACKUP_VERSION_FILE);
        $versions = \File::exists($file) ? json_decode(strval(\File::get($file)), true) : null;
        // the .env as the restore left it (the config of this process is the one before)
        $env = \File::exists(base_path('.env')) ? strval(\File::get(base_path('.env'))) : '';
        return static::appKeyDiffersFrom(is_array($versions) ? $versions : null, $env, strval(config('app.key')));
    }

    /**
     * @param array<string, mixed>|null $versions the file of the versions of a backup
     * @param string $env the text of the .env of this site
     * @param string $configKey the APP_KEY of the config, when .env has none
     */
    public static function appKeyDiffersFrom(?array $versions, string $env, string $configKey): bool
    {
        $backup = is_array($versions) ? ($versions['app_key'] ?? null) : null;
        if (!is_string($backup) || $backup === '') {
            return false;
        }
        $key = null;
        if (preg_match('/^[ \t]*APP_KEY[ \t]*=[ \t]*"?([^"\r\n]*)"?/m', $env, $m) === 1) {
            $key = trim($m[1]);
        }
        $key = $key ?: $configKey;
        return !hash_equals($backup, strval(Backup::appKeyFingerprint($key)));
    }

    /**
     * The names of a list (one a line) not set in a .env (a line "NAME=...") nor in the environment.
     *
     * @return array<int, string>
     */
    public static function missingNames(string $names, string $env): array
    {
        $missing = [];
        foreach (preg_split('/\r?\n/', $names) ?: [] as $name) {
            $name = trim($name);
            if (preg_match('/^[A-Z][A-Z0-9_]*$/', $name) !== 1) {
                continue;
            }
            if (preg_match('/^\s*(export\s+)?' . preg_quote($name, '/') . '[ \t]*=[ \t]*\S/m', $env) === 1 || getenv($name) !== false) {
                continue;
            }
            $missing[] = $name;
        }
        return array_values(array_unique($missing));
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
        $this->diskService->progress = $this->progress();
        $run = $this->progress()->run();
        if (isset($run) && !isset($run->file_name)) {
            $run->file_name = mb_substr(strval($targetfile), 0, 100);
        }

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

            $this->progress()->info('zip', ['files' => $zip->numFiles, 'bytes' => intval(@filesize($zipPath))]);
            BackupDiskService::verify($zip, $zipPath, null, $this->progress());
            BackupDiskService::extract($zip, $this->diskService->tmpDiskItem()->dirFullPath(), $this->progress());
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
        \ExmentDB::restoreDatabase($this->diskService->tmpDiskItem()->dirFullPath(), function (array $info) {
            $this->databaseProgress($info);
        });
    }
}
