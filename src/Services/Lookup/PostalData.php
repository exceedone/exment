<?php

namespace Exceedone\Exment\Services\Lookup;

/**
 * The postal code data of Japan Post read: the zip as it is downloaded (one CSV in it), or the
 * CSV itself, row by row.
 *
 * - KEN_ALL.CSV (the areas, "kogaki"): 15 columns, Shift_JIS. A town too long for a row goes on
 *   in the next rows with the same postal code ("協和（８８－２、…" "３、４３１－１２…" "…番地）"):
 *   the rows are joined while the parenthesis is open. The UTF-8 file of one row a town
 *   (utf_ken_all.csv) is read the same.
 * - JIGYOSYO.CSV (the offices with a postal code of their own): 13 columns, Shift_JIS.
 *
 * The town is the one to write in an address: "以下に掲載がない場合" (none listed), "…の次に番地が
 * くる場合" (the number comes after the city), "…村一円" (the whole village) are an empty town; the
 * part in parentheses (the numbers, the floors, "次のビルを除く") is kept as a note, not in the town.
 * The kana are made full-width.
 *
 * A file that is not what is expected (another zip, more than one file, columns or postal codes
 * that are not the data's) is refused with a LookupException ("invalid_data"): nothing is
 * imported from it.
 */
class PostalData
{
    public const KIND_AREA = 1;
    public const KIND_OFFICE = 2;

    /** The names of the CSV in the zip of each kind (upper case). */
    public const ENTRY_NAMES = [
        self::KIND_AREA => ['KEN_ALL.CSV', 'UTF_KEN_ALL.CSV'],
        self::KIND_OFFICE => ['JIGYOSYO.CSV'],
    ];

    protected const COLUMNS = [
        self::KIND_AREA => 15,
        self::KIND_OFFICE => 13,
    ];

    /**
     * The rows of a file: a zip of Japan Post, or a CSV.
     *
     * @return \Generator<int, array<string, mixed>>
     * @throws LookupException
     */
    public static function read(string $path, int $kind, ?int $maxCsvBytes = null): \Generator
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new LookupException('invalid_data', 'the file cannot be read');
        }
        $handle = static::isZip($path) ? static::openZipEntry($path, $kind, $maxCsvBytes) : fopen($path, 'rb');
        if ($handle === false) {
            throw new LookupException('invalid_data', 'the file cannot be read');
        }
        try {
            yield from static::parse(static::lines($handle), $kind);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    public static function isZip(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $magic = fread($handle, 4);
        fclose($handle);
        return $magic === "PK\x03\x04";
    }

    /**
     * The stream of the CSV in a zip of Japan Post: the zip has the CSV of the kind and nothing
     * else, not larger than the limit.
     *
     * @return resource
     * @throws LookupException
     */
    public static function openZipEntry(string $path, int $kind, ?int $maxCsvBytes = null)
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new LookupException('invalid_data', 'the zip extension of PHP is not installed');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new LookupException('invalid_data', 'not a zip');
        }
        $count = $zip->numFiles;
        if ($count !== 1) {
            $zip->close();
            throw new LookupException('invalid_data', 'the zip has ' . $count . ' files, not one');
        }
        $stat = $zip->statIndex(0);
        $name = is_array($stat) ? strval($stat['name']) : '';
        $expected = static::ENTRY_NAMES[$kind] ?? [];
        if (!in_array(strtoupper($name), $expected, true)) {
            $zip->close();
            throw new LookupException('invalid_data', 'the zip has "' . mb_strimwidth($name, 0, 60, '...') . '", not ' . implode(' or ', $expected));
        }
        $max = $maxCsvBytes ?? intval(config('exment.lookup.postal_max_csv_bytes', 80 * 1024 * 1024));
        if (!is_array($stat) || intval($stat['size']) <= 0 || intval($stat['size']) > $max) {
            $zip->close();
            throw new LookupException('invalid_data', 'the CSV in the zip is empty or too large');
        }
        // read into a temporary stream: the zip is closed, the size is what the zip said
        $entry = $zip->getStream($name);
        if ($entry === false) {
            $zip->close();
            throw new LookupException('invalid_data', 'the CSV in the zip cannot be read');
        }
        $copy = fopen('php://temp/maxmemory:' . (8 * 1024 * 1024), 'w+b');
        if ($copy === false) {
            fclose($entry);
            $zip->close();
            throw new LookupException('invalid_data', 'no temporary stream');
        }
        $copied = stream_copy_to_stream($entry, $copy, $max + 1);
        fclose($entry);
        $zip->close();
        if ($copied === false || $copied > $max) {
            fclose($copy);
            throw new LookupException('invalid_data', 'the CSV in the zip is too large');
        }
        rewind($copy);
        return $copy;
    }

    /**
     * @param resource $handle
     * @return \Generator<int, string>
     */
    public static function lines($handle): \Generator
    {
        while (($line = fgets($handle)) !== false) {
            yield $line;
        }
    }

    /**
     * The rows of the lines of a CSV (Shift_JIS or UTF-8, found from the first line that is not
     * ASCII).
     *
     * @param iterable<string> $lines
     * @return \Generator<int, array<string, mixed>>
     * @throws LookupException
     */
    public static function parse(iterable $lines, int $kind): \Generator
    {
        $columns = static::COLUMNS[$kind] ?? null;
        if ($columns === null) {
            throw new LookupException('invalid_data', 'unknown kind');
        }
        $encoding = null;
        $pending = null;
        $number = 0;
        foreach ($lines as $line) {
            $number++;
            if ($number === 1 && str_starts_with($line, "\xEF\xBB\xBF")) {
                $line = substr($line, 3);
                $encoding = 'UTF-8';
            }
            $line = rtrim($line, "\r\n");
            if (trim($line) === '') {
                continue;
            }
            if ($encoding === null && preg_match('/[\x80-\xFF]/', $line) === 1) {
                $encoding = mb_check_encoding($line, 'UTF-8') ? 'UTF-8' : 'SJIS-win';
            }
            if ($encoding === 'SJIS-win') {
                $converted = mb_convert_encoding($line, 'UTF-8', 'SJIS-win');
                $line = is_string($converted) ? $converted : '';
            }
            if (!mb_check_encoding($line, 'UTF-8')) {
                throw new LookupException('invalid_data', "line $number is not Shift_JIS nor UTF-8");
            }
            $cells = str_getcsv($line, ',', '"', '');
            if (count($cells) !== $columns) {
                throw new LookupException('invalid_data', "line $number has " . count($cells) . " columns, not $columns");
            }
            $cells = array_map(function ($cell) {
                return trim(strval($cell));
            }, $cells);

            if ($kind === static::KIND_OFFICE) {
                yield static::officeRow($cells, $number);
                continue;
            }

            $row = static::areaCells($cells, $number);
            // the town goes on in this row: the same postal code, and the parenthesis still open
            if ($pending !== null && $pending['postal_code'] === $row['postal_code'] && static::isOpen($pending['town_raw'])) {
                $pending['town_raw'] .= $row['town_raw'];
                $pending['town_kana_raw'] .= $row['town_kana_raw'];
                continue;
            }
            if ($pending !== null) {
                yield static::areaRow($pending);
            }
            $pending = $row;
        }
        if ($pending !== null) {
            yield static::areaRow($pending);
        }
    }

    /**
     * @param array<int, string> $cells
     * @return array<string, string>
     */
    protected static function areaCells(array $cells, int $number): array
    {
        if (preg_match('/\A[0-9]{7}\z/', $cells[2]) !== 1 || preg_match('/\A[0-9]{5}\z/', $cells[0]) !== 1) {
            throw new LookupException('invalid_data', "line $number has no postal code of 7 digits");
        }
        return [
            'jis_code' => $cells[0],
            'postal_code' => $cells[2],
            'prefecture_kana' => $cells[3],
            'city_kana' => $cells[4],
            'town_kana_raw' => $cells[5],
            'prefecture' => $cells[6],
            'city' => $cells[7],
            'town_raw' => $cells[8],
        ];
    }

    /**
     * @param array<string, string> $row
     * @return array<string, mixed>
     */
    protected static function areaRow(array $row): array
    {
        [$town, $note] = static::cleanTown($row['town_raw'], $row['city']);
        $kana = $town === '' ? '' : static::cleanKana($row['town_kana_raw']);
        return static::row([
            'kind' => static::KIND_AREA,
            'jis_code' => $row['jis_code'],
            'postal_code' => $row['postal_code'],
            'prefecture' => $row['prefecture'],
            'city' => $row['city'],
            'town' => $town,
            'town_note' => $note,
            'prefecture_kana' => static::kana($row['prefecture_kana']),
            'city_kana' => static::kana($row['city_kana']),
            'town_kana' => $kana,
        ]);
    }

    /**
     * @param array<int, string> $cells
     * @return array<string, mixed>
     */
    protected static function officeRow(array $cells, int $number): array
    {
        if (preg_match('/\A[0-9]{7}\z/', $cells[7]) !== 1 || preg_match('/\A[0-9]{5}\z/', $cells[0]) !== 1) {
            throw new LookupException('invalid_data', "line $number has no postal code of 7 digits");
        }
        return static::row([
            'kind' => static::KIND_OFFICE,
            'jis_code' => $cells[0],
            'postal_code' => $cells[7],
            'prefecture' => $cells[3],
            'city' => $cells[4],
            'town' => $cells[5],
            'street' => $cells[6],
            'office_name' => $cells[2],
            'office_kana' => static::kana($cells[1]),
        ]);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    protected static function row(array $values): array
    {
        $row = array_merge([
            'kind' => static::KIND_AREA,
            'jis_code' => '',
            'postal_code' => '',
            'prefecture' => '',
            'city' => '',
            'town' => '',
            'town_note' => '',
            'street' => '',
            'office_name' => '',
            'prefecture_kana' => '',
            'city_kana' => '',
            'town_kana' => '',
            'office_kana' => '',
        ], $values);
        foreach (['town_note' => 255, 'street' => 255, 'office_name' => 255, 'office_kana' => 255, 'town' => 255, 'town_kana' => 255, 'city' => 100, 'city_kana' => 100] as $key => $length) {
            $row[$key] = mb_substr(strval($row[$key]), 0, $length);
        }
        $row['search_text'] = mb_substr(implode('', [$row['prefecture'], $row['city'], $row['town'], $row['street'], $row['office_name']]), 0, 500);
        return $row;
    }

    protected static function isOpen(string $town): bool
    {
        return mb_substr_count($town, '（') > mb_substr_count($town, '）');
    }

    /**
     * The town to write in an address, and the note in its parentheses.
     *
     * @return array{0: string, 1: string}
     */
    public static function cleanTown(string $town, string $city = ''): array
    {
        if ($town === '以下に掲載がない場合' || preg_match('/の次に番地がくる場合\z/u', $town) === 1) {
            return ['', ''];
        }
        // the whole of a town or a village ("利島村一円"); "一円" alone is the name of a place
        if ($town !== '一円' && preg_match('/一円\z/u', $town) === 1 && $city !== '' && str_starts_with($town, $city)) {
            return ['', ''];
        }
        $note = '';
        $open = mb_strpos($town, '（');
        if ($open !== false) {
            $note = mb_substr($town, $open + 1);
            $town = mb_substr($town, 0, $open);
            $close = mb_strrpos($note, '）');
            if ($close !== false) {
                $note = mb_substr($note, 0, $close);
            }
        }
        if ($note === '次のビルを除く') {
            $note = '';
        }
        return [trim($town), trim($note)];
    }

    protected static function cleanKana(string $kana): string
    {
        $kana = static::kana($kana);
        $open = mb_strpos($kana, '（');
        if ($open !== false) {
            $kana = mb_substr($kana, 0, $open);
        }
        return trim($kana);
    }

    /** Half-width kana (and their parentheses) made full-width. */
    protected static function kana(string $kana): string
    {
        return mb_convert_kana($kana, 'KVA', 'UTF-8');
    }
}
