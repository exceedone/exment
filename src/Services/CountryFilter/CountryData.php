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
     * Take the tables again and make the file (only when all were taken and look whole).
     *
     * @return bool false: the data was not changed
     */
    public static function update(): bool
    {
        $texts = [];
        foreach (static::SOURCES as $name => $url) {
            try {
                $response = Http::timeout(120)->withHeaders(['User-Agent' => 'Exment'])->get($url);
                if (!$response->successful()) {
                    return false;
                }
                // the sum the registry publishes beside its table: a table cut or changed on the way is not used
                $sum = Http::timeout(30)->withHeaders(['User-Agent' => 'Exment'])->get($url . '.md5');
                if (!$sum->successful() || preg_match('/\b([0-9a-f]{32})\b/i', $sum->body(), $m) !== 1
                    || !hash_equals(strtolower($m[1]), md5($response->body()))) {
                    \Log::warning('[CountryData] ' . $name . ': the md5 does not match');
                    return false;
                }
                $texts[] = $response->body();
            } catch (\Throwable $e) {
                \Log::warning('[CountryData] ' . $name . ': ' . get_class($e));
                return false;
            }
        }
        return static::build($texts);
    }

    /**
     * Make the file from the texts of the tables.
     *
     * @param iterable<string> $texts
     */
    public static function build(iterable $texts): bool
    {
        $v4 = [];
        $v6 = [];
        foreach ($texts as $text) {
            foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
                // registry|cc|type|start|value|date|status[|...]
                if ($line === '' || $line[0] === '#') {
                    continue;
                }
                $f = explode('|', $line);
                if (count($f) < 7 || !in_array($f[6], ['allocated', 'assigned'], true) || preg_match('/^[A-Z]{2}$/', $f[1]) !== 1) {
                    continue;
                }
                if ($f[2] === 'ipv4') {
                    $start = ip2long($f[3]);
                    $count = intval($f[4]);
                    if ($start === false || $count <= 0) {
                        continue;
                    }
                    $v4[] = [$start, $start + $count - 1, $f[1]];
                } elseif ($f[2] === 'ipv6') {
                    $packed = @inet_pton($f[3]);
                    $prefix = intval($f[4]);
                    if ($packed === false || strlen($packed) !== 16 || $prefix < 1 || $prefix > 128) {
                        continue;
                    }
                    [$first, $last] = static::v6Range($packed, $prefix);
                    $v6[] = [$first, $last, $f[1]];
                }
            }
        }
        if (count($v4) < static::MIN_V4_RANGES && !app()->runningUnitTests()) {
            return false;
        }
        $v4 = static::join($v4, fn ($a, $b) => $a <=> $b, fn ($a, $b) => $b === $a + 1);
        $v6 = static::join($v6, fn ($a, $b) => strcmp($a, $b), fn ($a, $b) => static::v6Next($a) === $b);

        $body = static::MAGIC . pack('NN', count($v4), count($v6));
        foreach ($v4 as [$from, $to, $cc]) {
            $body .= pack('NN', $from, $to) . $cc;
        }
        foreach ($v6 as [$from, $to, $cc]) {
            $body .= $from . $to . $cc;
        }
        $dir = static::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        // written beside, then put in place: a reader never sees half a file
        $tmp = static::file() . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $body) === false || !@rename($tmp, static::file())) {
            @unlink($tmp);
            return false;
        }
        $countries = array_values(array_unique(array_merge(array_column($v4, 2), array_column($v6, 2))));
        sort($countries);
        @file_put_contents($dir . DIRECTORY_SEPARATOR . 'countries.json', json_encode([
            'made_at' => Carbon::now()->format('Y-m-d H:i:s'), 'v4' => count($v4), 'v6' => count($v6), 'countries' => $countries,
        ]));
        return true;
    }

    /**
     * The ranges in order, those next to each other of one country joined.
     *
     * @param array<int, array{0: mixed, 1: mixed, 2: string}> $ranges
     * @param \Closure $compare of two addresses (<0, 0, >0): ints for IPv4, bytes for IPv6
     * @return array<int, array{0: mixed, 1: mixed, 2: string}>
     */
    protected static function join(array $ranges, \Closure $compare, \Closure $follows): array
    {
        usort($ranges, fn ($a, $b) => $compare($a[0], $b[0]));
        $out = [];
        foreach ($ranges as $range) {
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last][2] === $range[2] && ($follows($out[$last][1], $range[0]) || $compare($range[0], $out[$last][1]) <= 0)) {
                if ($compare($range[1], $out[$last][1]) > 0) {
                    $out[$last][1] = $range[1];
                }
                continue;
            }
            $out[] = $range;
        }
        return $out;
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

    /** The address after one (16 bytes). */
    protected static function v6Next(string $packed): string
    {
        $bytes = array_values(unpack('C*', $packed) ?: []);
        for ($i = 15; $i >= 0; $i--) {
            if ($bytes[$i] < 255) {
                $bytes[$i]++;
                break;
            }
            $bytes[$i] = 0;
        }
        return pack('C*', ...$bytes);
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
