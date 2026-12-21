<?php

namespace Exceedone\Exment\Services\DataArchive;

use Exceedone\Exment\Model\CustomTable;

/**
 * What belongs to the rows of a custom table in an archive (ISS02970, part 2):
 * - related/<system table>.ndjson.gz: the rows of the documents and the comments of the rows
 * - files.ndjson.gz: the rows of "files" of the rows (their columns and their documents)
 * - blobs/<uuid>: the files themselves
 * The manifest has the sha256 of each, and of each file.
 */
class ArchiveBelonging
{
    /** @var string */
    protected $work;

    /** @var array<string, int> the rows of each related table */
    protected $related = [];

    /** @var int */
    protected $files = 0;

    /** @var array<string, array{size: int, sha256: string|null, missing: bool}> uuid => the file */
    protected $blobs = [];

    public function __construct(string $work)
    {
        $this->work = $work;
    }

    /**
     * Keep what belongs to the rows $ids of $table.
     *
     * @param array<int, int|string> $ids
     */
    public function add(CustomTable $table, array $ids): void
    {
        $found = TableRows::belonging($table, $ids);
        foreach ($found['related'] as $name => $rows) {
            $this->related[$name] = ($this->related[$name] ?? 0) + count($rows);
            $this->append('related_' . $name . '.ndjson', $rows);
        }
        $this->append('files.ndjson', $found['files']);
        $this->files += count($found['files']);
        $disk = TableRows::disk();
        if (!is_dir($this->work . '/blobs')) {
            mkdir($this->work . '/blobs', 0700, true);
        }
        foreach ($found['files'] as $file) {
            $uuid = strval($file['uuid']);
            $local = $this->work . '/blobs/' . preg_replace('/[^A-Za-z0-9-]/', '_', $uuid);
            $path = TableRows::pathOf($file);
            $ok = false;
            try {
                if ($disk->exists($path)) {
                    $in = $disk->readStream($path);
                    $out = fopen($local, 'wb');
                    if (is_resource($in) && $out !== false) {
                        stream_copy_to_stream($in, $out);
                        fclose($out);
                        fclose($in);
                        $ok = true;
                    }
                }
            } catch (\Throwable $e) {
                $ok = false;
            }
            // a file that is not there any more: its row is kept, without the file
            $this->blobs[$uuid] = $ok
                ? ['size' => intval(filesize($local)), 'sha256' => strval(hash_file('sha256', $local)), 'missing' => false]
                : ['size' => 0, 'sha256' => null, 'missing' => true];
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    protected function append(string $name, array $rows): void
    {
        if (count($rows) === 0) {
            return;
        }
        $lines = '';
        foreach ($rows as $row) {
            $lines .= json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        }
        file_put_contents($this->work . '/' . $name, $lines, FILE_APPEND);
    }

    /**
     * Put what was kept in the zip, and give its part of the manifest.
     *
     * @return array<string, mixed>
     */
    public function close(\ZipArchive $zip): array
    {
        if (count($this->related) === 0 && $this->files === 0) {
            return [];
        }
        $related = [];
        foreach ($this->related as $name => $rows) {
            $entry = $this->gz('related_' . $name . '.ndjson', 'related/' . $name . '.ndjson.gz', $zip);
            $related[$name] = ['name' => 'related/' . $name . '.ndjson.gz', 'rows' => $rows, 'sha256' => $entry];
        }
        $files = null;
        if ($this->files > 0) {
            $files = ['name' => 'files.ndjson.gz', 'rows' => $this->files, 'sha256' => $this->gz('files.ndjson', 'files.ndjson.gz', $zip)];
        }
        $blobs = [];
        foreach ($this->blobs as $uuid => $blob) {
            if (!$blob['missing']) {
                $zip->addFile($this->work . '/blobs/' . preg_replace('/[^A-Za-z0-9-]/', '_', $uuid), 'blobs/' . $uuid);
            }
            $blobs[$uuid] = $blob;
        }
        return ['related' => $related, 'files' => $files, 'blobs' => $blobs];
    }

    /** gzip a file of the work into the zip; its sha256 (of the gzip). */
    protected function gz(string $from, string $to, \ZipArchive $zip): ?string
    {
        $source = $this->work . '/' . $from;
        if (!is_file($source)) {
            $zip->addFromString($to, strval(gzencode('', 6)));
            return hash('sha256', strval(gzencode('', 6)));
        }
        $gz = $this->work . '/' . $from . '.gz';
        file_put_contents($gz, strval(gzencode(strval(file_get_contents($source)), 6)));
        $zip->addFile($gz, $to);
        return strval(hash_file('sha256', $gz));
    }

    /**
     * The uuids of the files kept (their rows are deleted with the rows).
     *
     * @return array<string, true>
     */
    public function fileUuids(): array
    {
        return array_fill_keys(array_keys($this->blobs), true);
    }

    // ============================================================ reading

    /**
     * Each part and each file is in the zip as it was written.
     *
     * @param array<string, mixed> $manifest
     */
    public static function verify(\ZipArchive $zip, array $manifest): void
    {
        foreach (static::entries($manifest) as $entry) {
            $data = $zip->getFromName(strval($entry['name']));
            if (!is_string($data) || !hash_equals(strval($entry['sha256']), hash('sha256', $data))) {
                throw new ArchiveException('broken');
            }
        }
        foreach ((array)($manifest['blobs'] ?? []) as $uuid => $blob) {
            if (boolval($blob['missing'] ?? false)) {
                continue;
            }
            $data = $zip->getFromName('blobs/' . $uuid);
            if (!is_string($data) || !hash_equals(strval($blob['sha256']), hash('sha256', $data))) {
                throw new ArchiveException('broken');
            }
        }
    }

    /**
     * The parts with rows: related and files.
     *
     * @param array<string, mixed> $manifest
     * @return array<int, array<string, mixed>>
     */
    protected static function entries(array $manifest): array
    {
        $entries = array_values((array)($manifest['related'] ?? []));
        if (is_array($manifest['files'] ?? null)) {
            $entries[] = $manifest['files'];
        }
        return $entries;
    }

    /**
     * The rows of a part.
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function rows(\ZipArchive $zip, string $name): array
    {
        $gz = $zip->getFromName($name);
        $lines = is_string($gz) ? gzdecode($gz) : false;
        if ($lines === false) {
            throw new ArchiveException('broken');
        }
        $rows = [];
        foreach (explode("\n", $lines) as $line) {
            if ($line !== '') {
                $row = json_decode($line, true);
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
        }
        return $rows;
    }

    /**
     * Put back what belonged to the rows put back ($parents: id => index): the rows not there,
     * and the files not on their disk.
     *
     * @param array<string, mixed> $manifest
     * @param array<string, int> $parents
     * @return array{related: int, files: int}
     */
    public static function restore(\ZipArchive $zip, array $manifest, CustomTable $table, array $parents): array
    {
        static::verify($zip, $manifest);
        $done = ['related' => 0, 'files' => 0];
        foreach ((array)($manifest['related'] ?? []) as $name => $entry) {
            $system = CustomTable::getEloquent(strval($name));
            if (!isset($system)) {
                continue;
            }
            $dbTable = getDBTableName($system);
            $rows = array_values(array_filter(static::rows($zip, strval($entry['name'])), function ($row) use ($parents) {
                return isset($parents[strval($row['parent_id'] ?? '')]);
            }));
            foreach (array_chunk($rows, 200) as $chunk) {
                $there = array_flip(array_map('strval', \DB::table($dbTable)->whereIn('id', array_column($chunk, 'id'))->pluck('id')->all()));
                $new = array_values(array_filter($chunk, function ($row) use ($there) {
                    return !isset($there[strval($row['id'])]);
                }));
                if (count($new) > 0) {
                    // the comments and documents stored in typed columns (a new 8.0 site, ISS00064): the archive holds
                    // the columns of custom_values only, so their typed columns are made from the JSON put back
                    \Exceedone\Exment\Services\Storage\StorageBulkWrite::run($dbTable, function () use ($dbTable, $new) {
                        return \DB::table($dbTable)->insert($new);
                    }, null, function ($storageTable) use ($dbTable, $new) {
                        foreach ($new as $row) {
                            \Exceedone\Exment\Services\Storage\StorageBulkWrite::projectRow($storageTable, $dbTable, $row['id']);
                        }
                    }, function ($storageTable) use ($dbTable, $new) {
                        // no JSON copy (CLEANED): the values go to the typed columns as they are put back
                        return \Exceedone\Exment\Services\Storage\StorageBulkWrite::insertRows($storageTable, $dbTable, $new);
                    });
                    $done['related'] += count($new);
                }
            }
        }
        if (is_array($manifest['files'] ?? null)) {
            $disk = TableRows::disk();
            $blobs = (array)($manifest['blobs'] ?? []);
            foreach (static::rows($zip, strval($manifest['files']['name'])) as $file) {
                if (!isset($parents[strval($file['parent_id'] ?? '')])) {
                    continue;
                }
                $uuid = strval($file['uuid']);
                if (!\DB::table('files')->where('uuid', $uuid)->exists()) {
                    \DB::table('files')->insert($file);
                    $done['files']++;
                }
                $path = TableRows::pathOf($file);
                if (!boolval($blobs[$uuid]['missing'] ?? true) && !$disk->exists($path)) {
                    $data = $zip->getFromName('blobs/' . $uuid);
                    if (is_string($data)) {
                        $disk->put($path, $data);
                    }
                }
            }
        }
        return $done;
    }
}
