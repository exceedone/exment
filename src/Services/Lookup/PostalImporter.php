<?php

namespace Exceedone\Exment\Services\Lookup;

use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The postal code data of Japan Post imported into the table postal_codes (php artisan
 * exment:postal-import, and every month from the schedule while the feature is used).
 *
 * - downloaded from the official addresses (config exment.lookup.postal_*_url, https only), or
 *   read from files given (a server without the internet: the zip downloaded elsewhere)
 * - checked before anything is changed: a zip with the one CSV expected (PostalData), and as
 *   many rows as the whole data has (config exment.lookup.postal_min_rows)
 * - written with an import id of its own; the lookups go on reading the import before until
 *   the new one is complete, then the rows of the one before are deleted. A failed import is
 *   deleted and leaves the data as it was (the error is kept for the page of the settings).
 * - the same download as the last import is not imported again (--if-changed, the schedule)
 */
class PostalImporter
{
    public const TABLE = 'postal_codes';

    /** One import at a time (the schedule, the command, the button of the settings). */
    public const LOCK = 'exment_lookup_postal_import';

    /** While an import runs: when it began (the page of the settings shows it). */
    public const RUNNING = 'exment_lookup_postal_import_running';

    protected const LOCK_SECONDS = 3600;

    protected const CHUNK = 500;

    /**
     * Download the data and import it.
     *
     * @return array{imported: bool, rows: int, offices: int, sha256: string}
     * @throws LookupException
     */
    public function importDownloaded(bool $office, bool $ifChanged = false): array
    {
        $files = [];
        try {
            $files[] = [$this->download(strval(config('exment.lookup.postal_ken_all_url'))), PostalData::KIND_AREA];
            if ($office) {
                $files[] = [$this->download(strval(config('exment.lookup.postal_office_url'))), PostalData::KIND_OFFICE];
            }
            $sha = $this->sha256(array_column($files, 0));
            if ($ifChanged && $sha === strval(System::lookup_postal_sha256()) && intval(System::lookup_postal_import_id()) > 0) {
                return ['imported' => false, 'rows' => intval(System::lookup_postal_rows()), 'offices' => 0, 'sha256' => $sha];
            }
            return $this->import($files, $sha, true);
        } finally {
            foreach ($files as [$path]) {
                @unlink($path);
            }
        }
    }

    /**
     * Import files given (a zip of Japan Post, or its CSV). The kind is the one of the CSV in the
     * zip, or of the name of the file (JIGYOSYO: the offices).
     *
     * @param string[] $paths
     * @return array{imported: bool, rows: int, offices: int, sha256: string}
     * @throws LookupException
     */
    public function importFiles(array $paths, bool $checkRows = true): array
    {
        $files = [];
        foreach ($paths as $path) {
            $files[] = [$path, static::kindOf($path)];
        }
        if (!in_array(PostalData::KIND_AREA, array_column($files, 1), true)) {
            throw new LookupException('invalid_data', 'the file of the areas (KEN_ALL) is needed');
        }
        return $this->import($files, $this->sha256(array_column($files, 0)), $checkRows);
    }

    /**
     * The kind of a file: of the CSV in a zip, or of its name.
     */
    public static function kindOf(string $path): int
    {
        $name = strtoupper(basename($path));
        if (PostalData::isZip($path) && class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::RDONLY) === true) {
                $stat = $zip->statIndex(0);
                $name = is_array($stat) ? strtoupper(strval($stat['name'])) : $name;
                $zip->close();
            }
        }
        return str_contains($name, 'JIGYOSYO') ? PostalData::KIND_OFFICE : PostalData::KIND_AREA;
    }

    /**
     * @param array<int, array{0: string, 1: int}> $files
     * @return array{imported: bool, rows: int, offices: int, sha256: string}
     * @throws LookupException
     */
    public function import(array $files, string $sha, bool $checkRows): array
    {
        $lock = Cache::lock(static::LOCK, static::LOCK_SECONDS);
        if (!$lock->get()) {
            throw new LookupException('running');
        }
        Cache::put(static::RUNNING, now()->toDateTimeString(), static::LOCK_SECONDS);
        try {
            return $this->importLocked($files, $sha, $checkRows);
        } finally {
            Cache::forget(static::RUNNING);
            $lock->release();
        }
    }

    /**
     * When the import that runs now began, null: none runs.
     */
    public static function runningSince(): ?string
    {
        $since = Cache::get(static::RUNNING);
        return is_string($since) && $since !== '' ? $since : null;
    }

    /**
     * After a restore: the data of the postal codes is not in a backup (Backup::backsUpData), only
     * the table. The import kept in the settings is forgotten when its rows are not there, so that
     * the page tells to import again (php artisan exment:postal-import).
     */
    public static function afterRestore(): void
    {
        if (!hasTable(static::TABLE)) {
            return;
        }
        $importId = intval(System::lookup_postal_import_id());
        if ($importId > 0 && DB::table(static::TABLE)->where('import_id', $importId)->exists()) {
            return;
        }
        System::lookup_postal_import_id(null);
        System::lookup_postal_rows(null);
        System::lookup_postal_imported_at(null);
        System::lookup_postal_sha256(null);
        System::clearCache();
    }

    /**
     * @param array<int, array{0: string, 1: int}> $files
     * @return array{imported: bool, rows: int, offices: int, sha256: string}
     * @throws LookupException
     */
    protected function importLocked(array $files, string $sha, bool $checkRows): array
    {
        $current = intval(System::lookup_postal_import_id());
        $importId = max($current, intval(DB::table(static::TABLE)->max('import_id'))) + 1;
        $counts = [PostalData::KIND_AREA => 0, PostalData::KIND_OFFICE => 0];
        try {
            foreach ($files as [$path, $kind]) {
                $chunk = [];
                foreach (PostalData::read($path, $kind) as $row) {
                    $row['import_id'] = $importId;
                    $chunk[] = $row;
                    $counts[$kind]++;
                    if (count($chunk) >= static::CHUNK) {
                        DB::table(static::TABLE)->insert($chunk);
                        $chunk = [];
                    }
                }
                if (count($chunk) > 0) {
                    DB::table(static::TABLE)->insert($chunk);
                }
            }
            $min = max(1, intval(config('exment.lookup.postal_min_rows', 100000)));
            if ($checkRows && $counts[PostalData::KIND_AREA] < $min) {
                throw new LookupException('invalid_data', 'only ' . $counts[PostalData::KIND_AREA] . " rows of areas, fewer than $min");
            }
        } catch (\Throwable $ex) {
            DB::table(static::TABLE)->where('import_id', $importId)->delete();
            $reason = $ex instanceof LookupException ? $ex : new LookupException('failed', $ex->getMessage(), $ex);
            System::lookup_postal_last_error(mb_substr(now()->toDateTimeString() . ' ' . $reason->getMessage(), 0, 1000));
            System::clearCache();
            throw $reason;
        }

        // the new data in use, then the rows of the data before deleted
        System::lookup_postal_import_id($importId);
        System::lookup_postal_rows($counts[PostalData::KIND_AREA] + $counts[PostalData::KIND_OFFICE]);
        System::lookup_postal_imported_at(now()->toDateTimeString());
        System::lookup_postal_sha256($sha);
        System::lookup_postal_last_error(null);
        System::clearCache();
        DB::table(static::TABLE)->where('import_id', '<>', $importId)->delete();

        Log::info('[Exment] postal codes imported: ' . $counts[PostalData::KIND_AREA] . ' areas, ' . $counts[PostalData::KIND_OFFICE] . ' offices');
        return ['imported' => true, 'rows' => $counts[PostalData::KIND_AREA], 'offices' => $counts[PostalData::KIND_OFFICE], 'sha256' => $sha];
    }

    /**
     * Download a zip into a temporary file.
     *
     * @throws LookupException
     */
    public function download(string $url): string
    {
        if (preg_match('#\Ahttps://[^\s"\'<>]+\z#i', $url) !== 1) {
            throw new LookupException('invalid_data', 'the address of the download is not https');
        }
        $max = intval(config('exment.lookup.postal_max_download_bytes', 30 * 1024 * 1024));
        try {
            $response = Http::timeout(max(10, intval(config('exment.lookup.download_timeout', 120))))
                ->withOptions(['allow_redirects' => false])
                ->withHeaders(['User-Agent' => 'Exment'])
                ->get($url);
        } catch (\Throwable $ex) {
            throw new LookupException('unreachable', parse_url($url, PHP_URL_HOST) . ': ' . $ex->getMessage(), $ex);
        }
        if (!$response->successful()) {
            throw new LookupException('failed', parse_url($url, PHP_URL_HOST) . ' answered ' . $response->status());
        }
        $body = $response->body();
        if (strlen($body) === 0 || strlen($body) > $max) {
            throw new LookupException('invalid_data', 'the download is empty or too large');
        }
        if (!str_starts_with($body, "PK\x03\x04")) {
            throw new LookupException('invalid_data', 'the download is not a zip');
        }
        $path = tempnam(sys_get_temp_dir(), 'exment_postal_');
        if ($path === false || file_put_contents($path, $body) === false) {
            throw new LookupException('failed', 'the download cannot be written to a temporary file');
        }
        return $path;
    }

    /**
     * @param string[] $paths
     */
    protected function sha256(array $paths): string
    {
        $hashes = array_map(function ($path) {
            return strval(hash_file('sha256', $path));
        }, $paths);
        return hash('sha256', implode("\n", $hashes));
    }
}
