<?php

namespace Exceedone\Exment\Services\BackupRestore;

use Carbon\Carbon;
use Exceedone\Exment\Model\BackupRun;
use Exceedone\Exment\Model\Define;

/**
 * The working folders of the backup and the restore: admin_tmp/<YmdHis> (BackupDiskService).
 *
 * A run removes its folder at its end (Backup::execute, Restore::execute). A process that is
 * killed (a time limit, the memory, a worker stopped) does not, and the folder (the dump and a
 * copy of the files: some GB) stays and fills the disk. So:
 *
 * - a backup holds a lock on a marker file in its folder while it runs (released by its end or
 *   by the death of its process): a folder whose marker is locked is never removed
 * - cleanup() removes the folders left behind: only while no run is queued or running (after
 *   BackupRuns::markStalled) and no process of this server holds the lock of the runs, only the
 *   folders that are a backup's or a restore's (the marker, the file of the versions, the
 *   definition of the tables or the zip), and only when the folder has not changed for
 *   exment.backup.stale_minutes. The backup files (backup/list) are never touched.
 */
class WorkFolders
{
    /** The marker file of a backup's folder (left out of the zip). */
    public const MARKER = '.exment-backup-work';

    /** The name of a working folder: the time it was made. */
    public const NAME_PATTERN = '/^\d{14}$/';

    /**
     * Make the folder and hold the lock of its marker while the backup runs.
     *
     * @return resource|null null: not held (the folder is then protected by the lock of the runs only)
     */
    public static function claim(string $dirFullPath)
    {
        try {
            if (!is_dir($dirFullPath)) {
                @mkdir($dirFullPath, 0755, true);
            }
            $handle = @fopen(path_join($dirFullPath, static::MARKER), 'c');
            if ($handle === false) {
                return null;
            }
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                return null;
            }
            ftruncate($handle, 0);
            fwrite($handle, strval(json_encode(['pid' => getmypid(), 'host' => gethostname(), 'started_at' => date('c')])));
            fflush($handle);
            return $handle;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @param resource|null $handle
     */
    public static function release($handle): void
    {
        BackupRuns::releaseProcessLock($handle);
    }

    /**
     * Whether a process holds the lock of the folder's marker (the backup still runs).
     */
    public static function inUse(string $dirFullPath): bool
    {
        $path = path_join($dirFullPath, static::MARKER);
        if (!is_file($path)) {
            return false;
        }
        try {
            $handle = @fopen($path, 'r');
            if ($handle === false) {
                // not readable: kept
                return true;
            }
            $free = flock($handle, LOCK_EX | LOCK_NB);
            if ($free) {
                flock($handle, LOCK_UN);
            }
            fclose($handle);
            return !$free;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Whether a folder is the working folder of a backup or a restore.
     */
    public static function isWorkFolder(string $dirFullPath): bool
    {
        $files = [
            static::MARKER,
            Define::BACKUP_VERSION_FILE,
            strval(config('exment.backup_info.def_file', 'table_definition.sql')),
            basename($dirFullPath) . '.zip',
        ];
        foreach ($files as $file) {
            if ($file !== '' && is_file(path_join($dirFullPath, $file))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Remove the working folders that runs which stopped left behind.
     *
     * @return array<string, int> the names of the folders removed, and their bytes
     */
    public static function cleanup(?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now();
        // a run goes on in this server, or anywhere (one run at a time): nothing is removed
        if (BackupRuns::processLocked()) {
            return [];
        }
        try {
            if (BackupRun::query()->whereIn('status', BackupRun::ACTIVE)->exists()) {
                return [];
            }
            $root = \Storage::disk(Define::DISKNAME_ADMIN_TMP)->path('');
        } catch (\Throwable $e) {
            return [];
        }
        if ($root === '' || !is_dir($root)) {
            return [];
        }

        $limit = $now->copy()->subMinutes(BackupRuns::staleMinutes())->getTimestamp();
        $removed = [];
        foreach (scandir($root) ?: [] as $name) {
            if (!preg_match(static::NAME_PATTERN, $name)) {
                continue;
            }
            $dir = path_join($root, $name);
            if (is_link($dir) || !is_dir($dir)) {
                continue;
            }
            if (!static::unchangedSince($dir, $name, $limit) || !static::isWorkFolder($dir) || static::inUse($dir)) {
                continue;
            }
            try {
                $bytes = static::removeDirectory($dir);
            } catch (\Throwable $e) {
                \Log::warning('[Exment] backup: the working folder left by a run that stopped could not be removed: ' . $name . ': ' . SecretMasker::mask($e->getMessage()));
                continue;
            }
            $removed[$name] = $bytes;
            \Log::info('[Exment] backup: removed the working folder left by a run that stopped', ['folder' => $name, 'bytes' => $bytes]);
        }
        return $removed;
    }

    /**
     * The folder (its name, the folder and its marker) has not changed since $limit.
     */
    protected static function unchangedSince(string $dir, string $name, int $limit): bool
    {
        $named = \DateTime::createFromFormat('YmdHis', $name);
        if ($named === false || $named->getTimestamp() > $limit) {
            return false;
        }
        clearstatcache(true, $dir);
        $times = [intval(@filemtime($dir))];
        $marker = path_join($dir, static::MARKER);
        if (is_file($marker)) {
            clearstatcache(true, $marker);
            $times[] = intval(@filemtime($marker));
        }
        return max($times) <= $limit;
    }

    /**
     * Remove a folder and all in it (a link is removed, not followed).
     *
     * @return int the bytes of the files removed
     */
    protected static function removeDirectory(string $dir): int
    {
        $bytes = 0;
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $path = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($path);
                continue;
            }
            $bytes += $item->isLink() ? 0 : intval($item->getSize());
            @unlink($path);
        }
        if (!@rmdir($dir)) {
            throw new \RuntimeException('the folder is not empty');
        }
        return $bytes;
    }
}
