<?php

namespace Exceedone\Exment\Services\CountryFilter;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * The countries of the IP addresses (ISS00103), from the tables of allocation the five regional
 * registries publish every day (APNIC, ARIN, RIPE NCC, LACNIC, AFRINIC: delegated-*-extended-latest).
 * No key, no account, no licence to accept. It is the country an address was given to (not where
 * it is used): enough to keep out the countries not chosen.
 *
 * One file on the server (config exment.country_filter.data_path, shared by the sites of a SaaS):
 * the ranges of IPv4 and IPv6 with their country, the ranges next to each other of one country
 * joined, in records of a fixed size; an address is found by halving the file (it is not read
 * whole). Taken again every day (exment:geoip-update): what cannot be taken leaves the last data
 * as it is.
 */
class CountryData
{
    public const SOURCES = [
        'apnic' => 'https://ftp.apnic.net/stats/apnic/delegated-apnic-extended-latest',
        'arin' => 'https://ftp.arin.net/pub/stats/arin/delegated-arin-extended-latest',
        'ripencc' => 'https://ftp.ripe.net/pub/stats/ripencc/delegated-ripencc-extended-latest',
        'lacnic' => 'https://ftp.lacnic.net/pub/stats/lacnic/delegated-lacnic-extended-latest',
        'afrinic' => 'https://ftp.afrinic.net/pub/stats/afrinic/delegated-afrinic-extended-latest',
    ];

    /** A table taken with fewer IPv4 ranges is not used (a broken download). */
    public const MIN_V4_RANGES = 10000;

    protected const MAGIC = 'EXGEO1';
    protected const V4_SIZE = 10;
    protected const V6_SIZE = 34;

    public static function dir(): string
    {
        return rtrim(strval(config('exment.country_filter.data_path') ?: storage_path('app/exment/geoip')), '/\\');
    }

    public static function file(): string
    {
        return static::dir() . DIRECTORY_SEPARATOR . 'countries.bin';
    }

    public static function exists(): bool
    {
        return is_file(static::file()) && filesize(static::file()) > strlen(static::MAGIC) + 8;
    }

    /**
     * When the data was made, in the time zone of the site (Y-m-d H:i:s). It is kept with its
     * offset (the job and the page may run in other time zones); a time kept without one (before)
     * is read in the time zone of the site.
     */
    public static function madeAtText(?string $madeAt): ?string
    {
        if (is_null($madeAt) || $madeAt === '') {
            return null;
        }
        $timezone = strval(config('app.timezone') ?: date_default_timezone_get());
        try {
            return Carbon::parse($madeAt, $timezone)->setTimezone($timezone)->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return $madeAt;
        }
    }

    /**
     * What is known of the data: when it was made, the ranges, the countries.
     *
     * @return array{made_at: ?string, v4: int, v6: int, countries: array<int, string>}
     */
    public static function meta(): array
    {
        $file = static::dir() . DIRECTORY_SEPARATOR . 'countries.json';
        $meta = is_file($file) ? json_decode(strval(@file_get_contents($file)), true) : null;
        return [
            'made_at' => is_array($meta) && isset($meta['made_at']) ? strval($meta['made_at']) : null,
            'v4' => is_array($meta) ? intval($meta['v4'] ?? 0) : 0,
            'v6' => is_array($meta) ? intval($meta['v6'] ?? 0) : 0,
            'countries' => is_array($meta) ? array_values(array_map('strval', (array)($meta['countries'] ?? []))) : [],
        ];
    }

    /**
     * Take the tables again and make the file (only when all were taken, match the sums the
     * registries publish, and look whole). Each table goes to a file of its own and is read from
     * there line by line: the tables (about 40 MB together) are never in memory at once.
     *
     * @return bool false: the data was not changed
     */
    public static function update(): bool
    {
        $files = [];
        try {
            foreach (static::SOURCES as $name => $url) {
                $file = static::tempFile('rir-' . $name);
                $files[] = $file;
                try {
                    $response = Http::timeout(300)->withHeaders(['User-Agent' => 'Exment'])->withOptions(['sink' => $file])->get($url);
                    if (!$response->successful()) {
                        return false;
                    }
                    // a client that did not write the body to the file (a fake one): written here
                    clearstatcache(true, $file);
                    if (!is_file($file) || filesize($file) === 0) {
                        file_put_contents($file, $response->body());
                    }
                    // the sum the registry publishes beside its table: a table cut or changed on the way is not used
                    $sum = Http::timeout(30)->withHeaders(['User-Agent' => 'Exment'])->get($url . '.md5');
                    if (!$sum->successful() || preg_match('/\b([0-9a-f]{32})\b/i', $sum->body(), $m) !== 1
                        || !hash_equals(strtolower($m[1]), strval(md5_file($file)))) {
                        \Log::warning('[CountryData] ' . $name . ': the md5 does not match');
                        return false;
                    }
                } catch (\Throwable $e) {
                    \Log::warning('[CountryData] ' . $name . ': ' . get_class($e));
                    return false;
                }
            }
            return static::buildFromLines(static::linesOfFiles($files));
        } finally {
            foreach ($files as $file) {
                @unlink($file);
            }
        }
    }

    protected static function tempFile(string $name): string
    {
        $file = @tempnam(sys_get_temp_dir(), 'exment-' . $name . '-');
        return is_string($file) ? $file : path_join(sys_get_temp_dir(), 'exment-' . $name . '-' . bin2hex(random_bytes(6)));
    }

    /**
     * @param array<int, string> $files
     * @return \Generator<int, string>
     */
    protected static function linesOfFiles(array $files): \Generator
    {
        foreach ($files as $file) {
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                continue;
            }
            try {
                while (($line = fgets($handle)) !== false) {
                    yield rtrim($line, "\r\n");
                }
            } finally {
                fclose($handle);
            }
        }
    }

    /**
     * Make the file from the texts of the tables (the tests).
     *
     * @param iterable<string> $texts
     */
    public static function build(iterable $texts): bool
    {
        $lines = function () use ($texts): \Generator {
            foreach ($texts as $text) {
                foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
                    yield $line;
                }
            }
        };
        return static::buildFromLines($lines());
    }

    /**
     * Make the file from the lines of the tables. Each range is kept as a short string (the first
     * and the last address packed, then the country): sorted as strings, they are in the order of
     * the addresses. About 25 MB for all the registries (an array of arrays took 250 MB).
     *
     * @param iterable<string> $lines
     */
    public static function buildFromLines(iterable $lines): bool
    {
        $v4 = [];
        $v6 = [];
        foreach ($lines as $line) {
            // registry|cc|type|start|value|date|status[|...]
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $f = explode('|', $line, 8);
            if (count($f) < 7 || ($f[6] !== 'allocated' && $f[6] !== 'assigned') || strlen($f[1]) !== 2 || preg_match('/^[A-Z]{2}$/', $f[1]) !== 1) {
                continue;
            }
            if ($f[2] === 'ipv4') {
                $start = ip2long($f[3]);
                $count = intval($f[4]);
                if ($start === false || $count <= 0 || $start + $count - 1 > 0xFFFFFFFF) {
                    continue;
                }
                $v4[] = pack('NN', $start, $start + $count - 1) . $f[1];
            } elseif ($f[2] === 'ipv6') {
                $packed = @inet_pton($f[3]);
                $prefix = intval($f[4]);
                if ($packed === false || strlen($packed) !== 16 || $prefix < 1 || $prefix > 128) {
                    continue;
                }
                [$first, $last] = static::v6Range($packed, $prefix);
                $v6[] = $first . $last . $f[1];
            }
        }
        if (count($v4) < static::MIN_V4_RANGES && !app()->runningUnitTests()) {
            return false;
        }
        sort($v4, SORT_STRING);
        sort($v6, SORT_STRING);

        $dir = static::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        // written beside, then put in place: a reader never sees half a file
        $tmp = static::file() . '.' . getmypid() . '.tmp';
        $handle = @fopen($tmp, 'wb');
        if ($handle === false) {
            return false;
        }
        $countries = [];
        try {
            fwrite($handle, static::MAGIC . pack('NN', 0, 0));
            $n4 = static::writeJoined($handle, $v4, 4, $countries);
            $v4 = [];
            $n6 = static::writeJoined($handle, $v6, 16, $countries);
            $v6 = [];
            fseek($handle, strlen(static::MAGIC));
            fwrite($handle, pack('NN', $n4, $n6));
        } finally {
            fclose($handle);
        }
        if (!@rename($tmp, static::file())) {
            @unlink($tmp);
            return false;
        }
        $countries = array_keys($countries);
        sort($countries);
        @file_put_contents($dir . DIRECTORY_SEPARATOR . 'countries.json', json_encode([
            'made_at' => Carbon::now()->toIso8601String(), 'v4' => $n4, 'v6' => $n6, 'countries' => $countries,
        ]));
        return true;
    }

    /**
     * Write the ranges in order, those next to each other (or over each other) of one country joined.
     *
     * @param resource $handle
     * @param array<int, string> $ranges first . last . country, sorted
     * @param array<string, bool> $countries the countries met
     * @return int the records written
     */
    protected static function writeJoined($handle, array $ranges, int $width, array &$countries): int
    {
        $written = 0;
        $from = null;
        $to = '';
        $cc = '';
        foreach ($ranges as $range) {
            $f = substr($range, 0, $width);
            $t = substr($range, $width, $width);
            $c = substr($range, $width * 2, 2);
            if (isset($from) && $c === $cc && (strcmp($f, $to) <= 0 || static::next($to) === $f)) {
                if (strcmp($t, $to) > 0) {
                    $to = $t;
                }
                continue;
            }
            if (isset($from)) {
                fwrite($handle, $from . $to . $cc);
                $written++;
            }
            [$from, $to, $cc] = [$f, $t, $c];
            $countries[$c] = true;
        }
        if (isset($from)) {
            fwrite($handle, $from . $to . $cc);
            $written++;
        }
        return $written;
    }

    /**
     * @return array{0: string, 1: string} the first and the last address of a prefix (16 bytes each)
     */
    protected static function v6Range(string $packed, int $prefix): array
    {
        $first = '';
        $last = '';
        for ($i = 0; $i < 16; $i++) {
            $bits = max(0, min(8, $prefix - $i * 8));
            $mask = $bits === 0 ? 0 : (0xFF << (8 - $bits)) & 0xFF;
            $byte = ord($packed[$i]);
            $first .= chr($byte & $mask);
            $last .= chr(($byte & $mask) | (~$mask & 0xFF));
        }
        return [$first, $last];
    }

    /** The address after one (packed, any width). */
    protected static function next(string $packed): string
    {
        for ($i = strlen($packed) - 1; $i >= 0; $i--) {
            if (ord($packed[$i]) < 255) {
                $packed[$i] = chr(ord($packed[$i]) + 1);
                return $packed;
            }
            $packed[$i] = "\0";
        }
        return $packed;
    }

    /**
     * The ranges of the countries given, as two addresses packed (4 bytes for IPv4, 16 for IPv6),
     * in order (the IPv4 ones first).
     *
     * @param array<int, string> $countries
     * @return \Generator<int, array{0: string, 1: string}>
     */
    public static function ranges(array $countries): \Generator
    {
        if (!static::exists()) {
            return;
        }
        $handle = @fopen(static::file(), 'rb');
        if ($handle === false) {
            return;
        }
        try {
            $head = strval(fread($handle, strlen(static::MAGIC) + 8));
            $counts = unpack('Nv4/Nv6', substr($head, strlen(static::MAGIC)));
            if (!is_array($counts) || substr($head, 0, strlen(static::MAGIC)) !== static::MAGIC) {
                return;
            }
            foreach ([[intval($counts['v4']), 4, static::V4_SIZE], [intval($counts['v6']), 16, static::V6_SIZE]] as [$count, $width, $size]) {
                for ($i = 0; $i < $count; $i++) {
                    $record = strval(fread($handle, $size));
                    if (in_array(substr($record, $width * 2, 2), $countries, true)) {
                        yield [substr($record, 0, $width), substr($record, $width, $width)];
                    }
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * The country of an address (ISO 3166, two letters), null when it is not known.
     */
    public static function country(?string $ip): ?string
    {
        if (is_null($ip) || !static::exists()) {
            return null;
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        // an IPv4 address written as IPv6 (::ffff:192.0.2.1)
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $packed = substr($packed, 12);
        }
        $handle = @fopen(static::file(), 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $head = fread($handle, strlen(static::MAGIC) + 8);
            if (!is_string($head) || substr($head, 0, strlen(static::MAGIC)) !== static::MAGIC) {
                return null;
            }
            $counts = unpack('Nv4/Nv6', substr($head, strlen(static::MAGIC)));
            if (!is_array($counts)) {
                return null;
            }
            $base = strlen(static::MAGIC) + 8;
            if (strlen($packed) === 4) {
                $key = $packed;
                $size = static::V4_SIZE;
                $count = intval($counts['v4']);
                $width = 4;
            } else {
                $key = $packed;
                $size = static::V6_SIZE;
                $count = intval($counts['v6']);
                $width = 16;
                $base += intval($counts['v4']) * static::V4_SIZE;
            }
            // the last range that starts at or before the address
            $low = 0;
            $high = $count - 1;
            $found = null;
            while ($low <= $high) {
                $mid = intdiv($low + $high, 2);
                fseek($handle, $base + $mid * $size);
                $record = strval(fread($handle, $size));
                if (strcmp(substr($record, 0, $width), $key) <= 0) {
                    $found = $record;
                    $low = $mid + 1;
                } else {
                    $high = $mid - 1;
                }
            }
            if (is_null($found) || strcmp($key, substr($found, $width, $width)) > 0) {
                return null;
            }
            return substr($found, $width * 2, 2);
        } finally {
            fclose($handle);
        }
    }
}
