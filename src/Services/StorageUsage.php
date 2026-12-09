<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\BackupRun;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\BackupRestore\BackupRuns;
use Exceedone\Exment\Services\BackupRestore\WorkFolders;
use Exceedone\Exment\Services\DbMaintenance\DbMaintenance;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * The page "Storage usage" (ISS03075): what the site uses, for the system administrators while
 * the feature is on.
 *
 * - The breakdown: the database (its tables, from the statistics of the database), the
 *   attachments, the backups, the plugins, the logs, the temporary files and the rest of storage/.
 *   The folders on this server are read by PHP (no shell, the links are not followed); the disks
 *   on an object storage (S3, Azure, ...) are listed. Both within a limit of time and of entries:
 *   past it the result says it is partial. Kept in the cache for CACHE_SECONDS, so the page does
 *   not read the disk each time it is opened ("Calculate again" measures now).
 * - The temporary files: the known folders only (temps()). Only the files not changed for
 *   minAgeMinutes() are deleted, never the working folder of a backup that runs (its marker is
 *   locked) and nothing in admin_tmp while a backup or a restore runs (busy()). Every path is
 *   checked to be inside its folder (realpath) and the links are neither followed nor deleted.
 */
class StorageUsage
{
    public const FEATURE = 'storage_usage';

    public const CACHE_SECONDS = 600;

    /** The limits of one measure (the folders and the listings together). */
    public const SCAN_SECONDS = 8.0;
    public const SCAN_ENTRIES = 300000;

    /** The limit of time of one cleaning. */
    public const CLEAN_SECONDS = 20.0;

    /** The temporary files are deleted only when not changed for this long (a day). */
    public const DEFAULT_MIN_AGE_MINUTES = 1440;

    /** The largest tables and folders shown. */
    public const TOP = 10;

    /** The entries of a temporary folder shown (the largest). */
    public const TOP_ENTRIES = 20;

    /** The folders are counted to this depth under their area (app/admin/<table>). */
    public const FOLDER_DEPTH = 3;

    /** The groups of the breakdown, in the order of the page. */
    public const GROUPS = ['db', 'files', 'backup', 'plugins', 'logs', 'temp', 'other'];

    /** The folders of the logs under storage/. */
    public const LOG_FOLDERS = ['logs', 'app/log_archive', 'app/backup-runs'];

    /** Files a temporary folder keeps. */
    public const KEEP = ['.gitignore', '.gitkeep'];

    /** @var string|null tests: in place of storage_path() */
    public static $root = null;

    /** @var array<string, string>|null tests: the temporary folders (key => path) */
    public static $temps = null;

    /** @var array<int, array<string, mixed>>|\Throwable|null tests: the tables of the database, or the error reading them */
    public static $tables = null;

    /** @var bool|null tests: whether a backup or a restore runs */
    public static $busy = null;

    /** @var int|null tests: the time */
    public static $now = null;

    /** @var array<string, string>|null tests: the disks to list as an object storage (group => disk) */
    public static $remoteDisks = null;

    /** @var int|null tests: in place of SCAN_ENTRIES */
    public static $scanEntries = null;

    /** @var float the deadline of the measure going on */
    protected static $deadline = 0.0;

    /** @var int the entries the measure going on may still read */
    protected static $left = 0;

    public static function reset(): void
    {
        static::$root = null;
        static::$temps = null;
        static::$tables = null;
        static::$busy = null;
        static::$now = null;
        static::$remoteDisks = null;
        static::$scanEntries = null;
    }

    public static function enabled(): bool
    {
        return Features::enabled(static::FEATURE);
    }

    public static function now(): int
    {
        return static::$now ?? time();
    }

    public static function root(): string
    {
        return static::normalize(static::$root ?? storage_path());
    }

    protected static function normalize(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    /**
     * Whether $path is $dir or inside it (both normalized).
     */
    protected static function within(string $path, string $dir): bool
    {
        return $path === $dir || str_starts_with($path, $dir . '/');
    }

    // ---------------------------------------------------------------- the places

    /**
     * The folder of a disk on this server, or null when the disk is elsewhere (an object storage)
     * or not set.
     *
     * @param string $disk the disk of config filesystems.disks
     * @param string|null $driverKey the key of config exment.driver that says where the disk is
     */
    protected static function localRoot(string $disk, ?string $driverKey = null): ?string
    {
        if (isset($driverKey) && strval(config("exment.driver.$driverKey", 'local')) !== 'local') {
            return null;
        }
        $config = config("filesystems.disks.$disk");
        if (!is_array($config) || ($config['driver'] ?? null) !== 'local' || empty($config['root'])) {
            return null;
        }
        return static::normalize(strval($config['root']));
    }

    /**
     * The disks of Exment by group: [the disk of the files on this server, the key of
     * exment.driver, the disk to list when it is elsewhere].
     *
     * @return array<string, array<int, array{0: string, 1: string, 2: string}>>
     */
    protected static function disks(): array
    {
        return [
            'files' => [['exment', 'exment', Define::DISKNAME_ADMIN]],
            'backup' => [['backup', 'backup', Define::DISKNAME_BACKUP_SYNC]],
            'plugins' => [['plugin', 'plugin', Define::DISKNAME_PLUGIN_SYNC], ['template', 'template', Define::DISKNAME_TEMPLATE_SYNC]],
        ];
    }

    /**
     * The disks of the groups that are on an object storage: group => disk.
     *
     * @return array<int, array{0: string, 1: string}> [group, disk]
     */
    public static function remoteDisks(): array
    {
        if (isset(static::$remoteDisks)) {
            $list = [];
            foreach (static::$remoteDisks as $group => $disk) {
                $list[] = [strval($group), strval($disk)];
            }
            return $list;
        }
        $list = [];
        foreach (static::disks() as $group => $disks) {
            foreach ($disks as [$disk, $driverKey, $listed]) {
                if (strval(config("exment.driver.$driverKey", 'local')) !== 'local') {
                    $list[] = [$group, $listed];
                }
            }
        }
        return $list;
    }

    /**
     * The known temporary folders on this server: key => path. Nothing else is ever deleted.
     *
     * @return array<string, string>
     */
    public static function temps(): array
    {
        if (isset(static::$temps)) {
            return array_map(function ($path) {
                return static::normalize(strval($path));
            }, static::$temps);
        }
        $list = [];
        foreach (['admin_tmp' => Define::DISKNAME_ADMIN_TMP, 'tmpupload' => Define::DISKNAME_TEMP_UPLOAD, 'public_form_tmp' => Define::DISKNAME_PUBLIC_FORM_TMP] as $key => $disk) {
            $root = static::localRoot($disk);
            if (isset($root)) {
                $list[$key] = $root;
            }
        }
        // the files of an AI-OCR not saved yet (when the attachments are on this server)
        $upload = static::localRoot('exment', 'exment');
        if (isset($upload) && is_dir($upload . '/ai_ocr_temp')) {
            $list['ai_ocr_temp'] = $upload . '/ai_ocr_temp';
        }
        return $list;
    }

    /**
     * The prefixes of the paths and their group (and their temporary folder), the longest first.
     *
     * @return array<int, array{0: string, 1: string, 2: string|null}> [path, group, temp key]
     */
    protected static function prefixes(): array
    {
        $root = static::root();
        $prefixes = [];
        foreach (static::LOG_FOLDERS as $folder) {
            $prefixes[] = [$root . '/' . $folder, 'logs', null];
        }
        foreach (static::disks() as $group => $disks) {
            foreach ($disks as [$disk, $driverKey]) {
                $local = static::localRoot($disk, $driverKey);
                if (isset($local)) {
                    $prefixes[] = [$local, $group, null];
                }
            }
        }
        foreach (static::temps() as $key => $path) {
            $prefixes[] = [$path, 'temp', $key];
        }
        usort($prefixes, function ($a, $b) {
            return strlen($b[0]) <=> strlen($a[0]);
        });
        return $prefixes;
    }

    /**
     * The folders to read: storage/, and the folders of the disks on this server outside it.
     *
     * @return array<int, string>
     */
    protected static function areas(): array
    {
        $areas = [static::root()];
        $more = [];
        foreach (static::disks() as $disks) {
            foreach ($disks as [$disk, $driverKey]) {
                $local = static::localRoot($disk, $driverKey);
                if (isset($local)) {
                    $more[] = $local;
                }
            }
        }
        foreach (array_merge($more, array_values(static::temps())) as $path) {
            foreach ($areas as $area) {
                if (static::within($path, $area)) {
                    continue 2;
                }
            }
            $areas[] = $path;
        }
        return $areas;
    }

    // ---------------------------------------------------------------- the breakdown

    public static function cacheKey(): string
    {
        // the sites of a server may share a cache store: the key is of this site only
        return 'exment.storage_usage.' . md5(static::root());
    }

    public static function forget(): void
    {
        try {
            Cache::forget(static::cacheKey());
        } catch (\Throwable $e) {
            // no cache: measured again next time
        }
    }

    /**
     * The breakdown, measured at most once in CACHE_SECONDS (or now when $fresh).
     *
     * @return array<string, mixed>
     */
    public static function breakdown(bool $fresh = false): array
    {
        $key = static::cacheKey();
        if (!$fresh) {
            try {
                $kept = Cache::get($key);
                if (is_array($kept) && isset($kept['measured_at'], $kept['groups'])) {
                    return $kept;
                }
            } catch (\Throwable $e) {
                // no cache: measured now
            }
        }
        $result = static::measure();
        try {
            Cache::put($key, $result, static::CACHE_SECONDS);
        } catch (\Throwable $e) {
            // no cache: measured again next time
        }
        return $result;
    }

    /**
     * Measure now.
     *
     * @return array<string, mixed>
     */
    public static function measure(): array
    {
        static::$deadline = microtime(true) + static::SCAN_SECONDS;
        static::$left = static::$scanEntries ?? static::SCAN_ENTRIES;

        $groups = array_fill_keys(static::GROUPS, 0);
        $folders = [];
        $partial = false;
        $now = static::now();
        $limit = $now - static::minAgeMinutes() * 60;
        $busy = static::busy();
        $prefixes = static::prefixes();
        /** @var array<string, array<string, mixed>> $temps */
        $temps = [];
        foreach (static::temps() as $key => $path) {
            $temps[$key] = static::emptyTemp($key, $path, $busy);
        }
        $root = static::root();

        foreach (static::areas() as $area) {
            if (!is_dir($area)) {
                continue;
            }
            $complete = static::walk($area, function (string $path, int $size, int $changed) use (&$groups, &$folders, &$temps, $prefixes, $root, $area, $limit) {
                [$group, $tempKey, $base] = static::classify($path, $prefixes);
                $groups[$group] += $size;
                // the folder (to FOLDER_DEPTH under its area)
                $from = static::within($path, $root) ? $root : $area;
                $parts = explode('/', substr($path, strlen($from) + 1));
                array_pop($parts);
                $folder = (static::within($path, $root) ? '' : $from . '/') . implode('/', array_slice($parts, 0, static::FOLDER_DEPTH));
                $folders[$folder === '' ? '.' : $folder] = ($folders[$folder === '' ? '.' : $folder] ?? 0) + $size;

                if (isset($tempKey, $base)) {
                    $temp = &$temps[$tempKey];
                    $temp['bytes'] += $size;
                    $temp['files']++;
                    $temp['oldest'] = min($temp['oldest'] ?? $changed, $changed);
                    $temp['newest'] = max($temp['newest'] ?? $changed, $changed);
                    $name = explode('/', substr($path, strlen($base) + 1), 2)[0];
                    $entry = $temp['entries'][$name] ?? ['name' => $name, 'bytes' => 0, 'files' => 0, 'changed' => 0, 'deletable_bytes' => 0];
                    $entry['bytes'] += $size;
                    $entry['files']++;
                    $entry['changed'] = max($entry['changed'], $changed);
                    if ($changed < $limit && !$temp['busy'] && !isset($temp['in_use'][$name]) && !in_array($name, static::KEEP, true)) {
                        $temp['deletable_bytes'] += $size;
                        $temp['deletable_files']++;
                        $entry['deletable_bytes'] += $size;
                    }
                    $temp['entries'][$name] = $entry;
                    unset($temp);
                }
            });
            if (!$complete) {
                $partial = true;
                break;
            }
        }

        // the disks on an object storage
        $remote = [];
        foreach (static::remoteDisks() as [$group, $disk]) {
            [$bytes, $complete, $prefixBytes] = static::listDisk($disk);
            $groups[$group] += $bytes;
            $remote[$group] = true;
            foreach ($prefixBytes as $prefix => $size) {
                $folders[$disk . ':' . $prefix] = ($folders[$disk . ':' . $prefix] ?? 0) + $size;
            }
            if (!$complete) {
                $partial = true;
            }
        }

        [$tables, $db, $tablesError] = static::tables();
        $groups['db'] = $db;

        arsort($folders);
        $top = [];
        foreach (array_slice($folders, 0, static::TOP, true) as $path => $bytes) {
            $top[] = ['path' => strval($path), 'bytes' => intval($bytes)];
        }
        foreach ($temps as &$temp) {
            unset($temp['in_use']);
            $entries = array_values($temp['entries']);
            usort($entries, function ($a, $b) {
                return $b['bytes'] <=> $a['bytes'] ?: strcmp($a['name'], $b['name']);
            });
            $temp['entry_count'] = count($entries);
            $temp['entries'] = array_slice($entries, 0, static::TOP_ENTRIES);
        }
        unset($temp);

        return [
            'measured_at' => $now,
            'partial' => $partial,
            'groups' => $groups,
            'remote' => $remote,
            'tables' => $tables,
            'tables_error' => $tablesError,
            'folders' => $top,
            'temps' => $temps,
            'busy' => $busy,
        ];
    }

    /**
     * The counts of a temporary folder before it is read.
     *
     * @return array<string, mixed>
     */
    protected static function emptyTemp(string $key, string $path, bool $busy): array
    {
        return [
            'path' => $path, 'exists' => is_dir($path), 'bytes' => 0, 'files' => 0, 'oldest' => null, 'newest' => null,
            'deletable_bytes' => 0, 'deletable_files' => 0, 'entries' => [],
            'busy' => $key === 'admin_tmp' && $busy,
            'in_use' => $key === 'admin_tmp' ? static::workFoldersInUse($path) : [],
        ];
    }

    /**
     * The group of a file, its temporary folder and the path of that folder.
     *
     * @param array<int, array{0: string, 1: string, 2: string|null}> $prefixes
     * @return array{0: string, 1: string|null, 2: string|null}
     */
    protected static function classify(string $path, array $prefixes): array
    {
        foreach ($prefixes as [$prefix, $group, $tempKey]) {
            if (str_starts_with($path, $prefix . '/')) {
                return [$group, $tempKey, isset($tempKey) ? $prefix : null];
            }
        }
        return ['other', null, null];
    }

    /**
     * Read the files under a folder (the links are not followed) within the limits of the measure.
     *
     * @param \Closure(string, int, int): void $each the path, the bytes, the last change
     * @return bool false: stopped by the limits
     */
    protected static function walk(string $dir, \Closure $each): bool
    {
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            $count = 0;
            foreach ($iterator as $file) {
                if (--static::$left < 0 || (++$count % 500 === 0 && microtime(true) > static::$deadline)) {
                    return false;
                }
                /** @var \SplFileInfo $file */
                try {
                    if ($file->isLink() || !$file->isFile()) {
                        continue;
                    }
                    $size = intval($file->getSize());
                    $changed = intval($file->getMTime());
                } catch (\Throwable $e) {
                    // deleted meanwhile
                    continue;
                }
                $each(static::normalize($file->getPathname()), $size, $changed);
            }
        } catch (\Throwable $e) {
            // a folder that cannot be read: what was read until here
            return false;
        }
        return true;
    }

    /**
     * The bytes of a disk on an object storage, within the limits of the measure.
     *
     * @return array{0: int, 1: bool, 2: array<string, int>} the bytes, complete, the bytes by first folder
     */
    protected static function listDisk(string $disk): array
    {
        $bytes = 0;
        $prefixes = [];
        try {
            $count = 0;
            foreach (Storage::disk($disk)->getDriver()->listContents('', true) as $item) {
                if (--static::$left < 0 || (++$count % 200 === 0 && microtime(true) > static::$deadline)) {
                    return [$bytes, false, $prefixes];
                }
                if (!($item instanceof \League\Flysystem\FileAttributes)) {
                    continue;
                }
                $size = intval($item->fileSize() ?? 0);
                $bytes += $size;
                $parts = explode('/', ltrim($item->path(), '/'));
                $prefix = count($parts) > 1 ? $parts[0] : '.';
                $prefixes[$prefix] = ($prefixes[$prefix] ?? 0) + $size;
            }
        } catch (\Throwable $e) {
            return [$bytes, false, $prefixes];
        }
        return [$bytes, true, $prefixes];
    }

    /**
     * The largest tables of the database, the bytes of all of them (null: not known) and whether
     * they could not be read (a database without the statistics, or without the privilege).
     *
     * @return array{0: array<int, array{name: string, label: string|null, rows: int, bytes: int}>, 1: int|null, 2: bool}
     */
    protected static function tables(): array
    {
        try {
            if (static::$tables instanceof \Throwable) {
                throw static::$tables;
            }
            if (isset(static::$tables)) {
                $all = static::$tables;
            } else {
                if (!DbMaintenance::supported()) {
                    return [[], null, true];
                }
                $all = DbMaintenance::tables();
            }
        } catch (\Throwable $e) {
            return [[], null, true];
        }
        if (count($all) === 0) {
            return [[], null, true];
        }
        usort($all, function ($a, $b) {
            return intval($b['bytes']) <=> intval($a['bytes']);
        });
        $total = 0;
        $tables = [];
        foreach ($all as $index => $table) {
            $total += intval($table['bytes'] ?? 0);
            if ($index < static::TOP) {
                $tables[] = [
                    'name' => strval($table['name']),
                    'label' => isset($table['label']) ? strval($table['label']) : null,
                    'rows' => intval($table['rows'] ?? 0),
                    'bytes' => intval($table['bytes'] ?? 0),
                ];
            }
        }
        return [$tables, $total, false];
    }

    // ---------------------------------------------------------------- the temporary files

    /**
     * The temporary files are deleted only when not changed for this many minutes (at least an
     * hour): an import, an export or a form being filled keeps its files.
     */
    public static function minAgeMinutes(): int
    {
        $minutes = config('exment.storage_usage.tmp_min_age_minutes', static::DEFAULT_MIN_AGE_MINUTES);
        return is_numeric($minutes) ? max(60, intval($minutes)) : static::DEFAULT_MIN_AGE_MINUTES;
    }

    /**
     * Whether a backup or a restore is queued or runs (on this server or another): the working
     * folder (admin_tmp) is then left as it is.
     */
    public static function busy(): bool
    {
        if (isset(static::$busy)) {
            return static::$busy;
        }
        try {
            if (BackupRuns::processLocked() || BackupRuns::restoringStatus() !== null) {
                return true;
            }
            return BackupRun::query()->whereIn('status', BackupRun::ACTIVE)->exists();
        } catch (\Throwable $e) {
            // not known: nothing is deleted there
            return true;
        }
    }

    /**
     * The working folders of backups whose marker a process holds (the backup still runs).
     *
     * @return array<string, true> name => true
     */
    protected static function workFoldersInUse(string $dir): array
    {
        $names = [];
        if (!is_dir($dir)) {
            return $names;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_dir($path) && !is_link($path) && WorkFolders::inUse($path)) {
                $names[$name] = true;
            }
        }
        return $names;
    }

    /**
     * The real path of a known temporary folder, or null when it may not be cleaned: missing, a
     * link, or not where it is said to be (inside storage/ or the folder of the attachments, and
     * not that folder itself).
     */
    public static function safeRoot(string $path): ?string
    {
        $path = static::normalize($path);
        if ($path === '' || !is_dir($path) || is_link($path)) {
            return null;
        }
        $real = realpath($path);
        if ($real === false) {
            return null;
        }
        $real = static::normalize($real);
        $bases = [static::root()];
        $upload = static::localRoot('exment', 'exment');
        if (isset($upload)) {
            $bases[] = $upload;
        }
        foreach ($bases as $base) {
            $realBase = realpath($base);
            if ($realBase === false) {
                continue;
            }
            $realBase = static::normalize($realBase);
            if ($real !== $realBase && static::within($real, $realBase)) {
                return $real;
            }
        }
        return null;
    }

    /**
     * Delete the temporary files not changed for minAgeMinutes() in the known folders, and the
     * folders left empty there. The known folders themselves stay.
     *
     * @return array{bytes: int, files: int, kept: int, partial: bool, busy: bool, locations: array<string, array{bytes: int, files: int}>}
     */
    public static function clean(): array
    {
        $result = ['bytes' => 0, 'files' => 0, 'kept' => 0, 'partial' => false, 'busy' => false, 'locations' => []];
        $limit = static::now() - static::minAgeMinutes() * 60;
        $deadline = microtime(true) + static::CLEAN_SECONDS;
        $busy = null;

        foreach (static::temps() as $key => $path) {
            if ($key === 'admin_tmp' && ($busy ??= static::busy())) {
                $result['busy'] = true;
                continue;
            }
            $real = static::safeRoot($path);
            if (!isset($real)) {
                continue;
            }
            $location = ['bytes' => 0, 'files' => 0];
            $inUse = $key === 'admin_tmp' ? static::workFoldersInUse($real) : [];
            $emptied = [];
            try {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST,
                    \RecursiveIteratorIterator::CATCH_GET_CHILD
                );
                foreach ($iterator as $item) {
                    if (microtime(true) > $deadline) {
                        $result['partial'] = true;
                        break;
                    }
                    /** @var \SplFileInfo $item */
                    $itemPath = static::normalize($item->getPathname());
                    $name = explode('/', substr($itemPath, strlen($real) + 1), 2)[0];
                    if (isset($inUse[$name]) || in_array($name, static::KEEP, true)) {
                        $result['kept']++;
                        continue;
                    }
                    // a link is neither followed nor deleted; the folder of the item must be the real one
                    $parent = realpath(dirname($itemPath));
                    if ($item->isLink() || $parent === false || !static::within(static::normalize($parent), $real)) {
                        $result['kept']++;
                        continue;
                    }
                    clearstatcache(true, $itemPath);
                    if ($item->isDir()) {
                        // a folder left empty: by this cleaning, or not changed for the age
                        $empty = count(scandir($itemPath) ?: ['.', '..', 'x']) === 2;
                        if ($empty && (isset($emptied[$itemPath]) || intval(@filemtime($itemPath)) < $limit) && @rmdir($itemPath)) {
                            $emptied[static::normalize(dirname($itemPath))] = true;
                        }
                        continue;
                    }
                    if (!$item->isFile()) {
                        continue;
                    }
                    if (intval(@filemtime($itemPath)) >= $limit) {
                        $result['kept']++;
                        continue;
                    }
                    $size = intval(@filesize($itemPath));
                    if (@unlink($itemPath)) {
                        $location['bytes'] += $size;
                        $location['files']++;
                        $emptied[static::normalize(dirname($itemPath))] = true;
                    } else {
                        $result['kept']++;
                    }
                }
            } catch (\Throwable $e) {
                $result['partial'] = true;
            }
            $result['bytes'] += $location['bytes'];
            $result['files'] += $location['files'];
            $result['locations'][$key] = $location;
            if ($result['partial']) {
                break;
            }
        }
        static::forget();
        return $result;
    }
}
