<?php

namespace Exceedone\Exment\Services\CountryFilter;

use Carbon\Carbon;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\IpAddress;
use Illuminate\Support\Facades\Http;

/**
 * The access by country written for Apache (ISS00103, stage 2): the addresses allowed as
 * "Require ip" in public/.htaccess, between "# BEGIN Exment Country Filter" and "# END Exment
 * Country Filter" (nothing else of the file is touched), so that Apache stops the other countries
 * before PHP runs. Laravel still checks too.
 *
 * Only for a setting Apache can say: every place ("all") and the addresses whose country is not
 * known not let through (an Apache list cannot say "any address of no country"). Otherwise the
 * section is taken away and Laravel alone decides.
 *
 * Before it is written, the file is kept (storage, not public). After it is written, the site is
 * asked once (its login page): an answer 500 (a server that does not allow "Require" in .htaccess)
 * or none puts the file back. Written again every day after the data is taken, and when the
 * section is not as the settings say (changed by hand, lost in an update).
 */
class Htaccess
{
    public const BEGIN = '# BEGIN Exment Country Filter';
    public const END = '# END Exment Country Filter';

    /** The addresses on one "Require ip" line. */
    public const PER_LINE = 40;

    /**
     * The blocks written at most (config exment.country_filter.htaccess_max): Apache reads
     * .htaccess at every request. Measured on the data of 2026-12: Japan alone 3,882 blocks
     * (61 KB), Japan, Vietnam and the US 46,733 (746 KB). More: Laravel alone stops.
     */
    public const MAX_BLOCKS = 5000;

    public static function maxBlocks(): int
    {
        return max(1, intval(config('exment.country_filter.htaccess_max') ?: static::MAX_BLOCKS));
    }

    public static function path(): string
    {
        return strval(config('exment.country_filter.htaccess_path') ?: public_path('.htaccess'));
    }

    /**
     * Whether Apache can say the settings (else: Laravel only).
     *
     * @param array{on: bool, countries: array<int, string>, unknown: bool, ips: string, scope: string} $settings
     */
    public static function canSay(array $settings): bool
    {
        return $settings['scope'] === 'all' && !$settings['unknown'];
    }

    /**
     * The section for the settings (null: no section).
     *
     * @param array{on: bool, countries: array<int, string>, unknown: bool, ips: string, scope: string} $settings
     */
    public static function section(array $settings): ?string
    {
        if (!$settings['on'] || count($settings['countries']) === 0 || !static::canSay($settings) || !CountryData::exists()) {
            return null;
        }
        $cidrs = [];
        foreach (CountryData::ranges($settings['countries']) as [$from, $to]) {
            foreach (static::cidrs($from, $to) as $cidr) {
                $cidrs[] = $cidr;
            }
        }
        foreach (IpAddress::splitRules($settings['ips']) as $rule) {
            foreach (static::ruleCidrs($rule) as $cidr) {
                $cidrs[] = $cidr;
            }
        }
        if (count($cidrs) > static::maxBlocks()) {
            throw new \LengthException(strval(count($cidrs)));
        }
        $lines = [
            static::BEGIN,
            '# Made by Exment (the access by country: ' . implode(',', $settings['countries']) . '). Written again every day: not to be changed by hand.',
            '# To take it away: php artisan exment:country-filter --disable (or delete these lines).',
            '<IfModule mod_authz_core.c>',
            '<RequireAny>',
        ];
        foreach (array_chunk($cidrs, static::PER_LINE) as $chunk) {
            $lines[] = 'Require ip ' . implode(' ', $chunk);
        }
        $lines[] = '</RequireAny>';
        $lines[] = '</IfModule>';
        $lines[] = static::END;
        return implode("\n", $lines) . "\n";
    }

    /**
     * The smallest list of blocks (CIDR) for a range: two addresses packed (4 or 16 bytes).
     *
     * @return array<int, string>
     */
    public static function cidrs(string $from, string $to): array
    {
        $out = [];
        $bits = strlen($from) * 8;
        $start = $from;
        $guard = 0;
        while (strcmp($start, $to) <= 0 && $guard++ < 10000) {
            // the biggest block that starts here and does not pass the end
            $size = 0;
            for ($host = static::trailingZeros($start); $host >= 0; $host--) {
                $last = static::withHostBits($start, $host);
                if (strcmp($last, $to) <= 0) {
                    $size = $host;
                    break;
                }
            }
            $out[] = inet_ntop($start) . '/' . ($bits - $size);
            $last = static::withHostBits($start, $size);
            if ($last === str_repeat("\xff", strlen($last))) {
                break;
            }
            $start = static::next($last);
        }
        return $out;
    }

    /**
     * A rule of the addresses that always pass (an address, a block, "a-b") as blocks.
     *
     * @return array<int, string>
     */
    protected static function ruleCidrs(string $rule): array
    {
        $rule = trim($rule);
        if (str_contains($rule, '-')) {
            [$a, $b] = array_map('trim', explode('-', $rule, 2));
            $from = @inet_pton($a);
            $to = @inet_pton($b);
            return $from !== false && $to !== false && strlen($from) === strlen($to) ? static::cidrs($from, $to) : [];
        }
        $address = explode('/', $rule)[0];
        return @inet_pton($address) !== false ? [$rule] : [];
    }

    protected static function trailingZeros(string $packed): int
    {
        $zeros = 0;
        for ($i = strlen($packed) - 1; $i >= 0; $i--) {
            $byte = ord($packed[$i]);
            if ($byte === 0) {
                $zeros += 8;
                continue;
            }
            for ($b = 0; $b < 8 && (($byte >> $b) & 1) === 0; $b++) {
                $zeros++;
            }
            break;
        }
        return $zeros;
    }

    /** The address with its last $host bits set. */
    protected static function withHostBits(string $packed, int $host): string
    {
        $out = $packed;
        for ($i = strlen($packed) - 1; $i >= 0 && $host > 0; $i--) {
            $n = min(8, $host);
            $out[$i] = chr(ord($out[$i]) | ((1 << $n) - 1));
            $host -= $n;
        }
        return $out;
    }

    protected static function next(string $packed): string
    {
        $out = $packed;
        for ($i = strlen($packed) - 1; $i >= 0; $i--) {
            if (ord($out[$i]) < 255) {
                $out[$i] = chr(ord($out[$i]) + 1);
                return $out;
            }
            $out[$i] = "\0";
        }
        return $out;
    }

    /** The text of the file with the section put in (at the top) or taken away. */
    public static function apply(string $text, ?string $section): string
    {
        $pattern = '/' . preg_quote(static::BEGIN, '/') . '.*?' . preg_quote(static::END, '/') . "\\r?\\n?/s";
        $text = preg_replace($pattern, '', $text) ?? $text;
        return isset($section) ? $section . $text : $text;
    }

    /** The section in the file now (null: none). */
    public static function current(): ?string
    {
        $text = is_file(static::path()) ? strval(@file_get_contents(static::path())) : '';
        $begin = strpos($text, static::BEGIN);
        $end = strpos($text, static::END);
        if ($begin === false || $end === false || $end < $begin) {
            return null;
        }
        return substr($text, $begin, $end - $begin + strlen(static::END)) . "\n";
    }

    /**
     * Write the section the settings say (or take it away), checked by asking the site.
     *
     * @param array{on: bool, countries: array<int, string>, unknown: bool, ips: string, scope: string, target?: string} $settings
     * @return array{ok: bool, lines: int, message: string}
     */
    public static function write(array $settings, bool $check = true): array
    {
        try {
            // turned off on the server (EXMENT_COUNTRY_FILTER_DISABLED): the section goes
            $section = ($settings['target'] ?? 'laravel') === 'htaccess' && !static::filterTurnedOff()
                ? static::section($settings) : null;
        } catch (\LengthException $e) {
            // too many blocks: the section taken away, Laravel stops alone
            $result = static::write(['target' => 'laravel'] + $settings, false);
            return static::keep(['ok' => false, 'lines' => 0, 'message' => 'too_many', 'blocks' => intval($e->getMessage())] + ['previous' => $result['message']]);
        }
        $path = static::path();
        $text = is_file($path) ? strval(@file_get_contents($path)) : '';
        $new = static::apply($text, $section);
        $lines = isset($section) ? substr_count($section, "\n") : 0;
        if ($new === $text) {
            return static::keep(['ok' => true, 'lines' => $lines, 'message' => 'same']);
        }
        if ((is_file($path) && !is_writable($path)) || (!is_file($path) && !is_writable(dirname($path)))) {
            return static::keep(['ok' => false, 'lines' => 0, 'message' => 'not_writable']);
        }
        // the file kept before it is changed: in the site's own storage (not public, and not the
        // folder of the data, which the sites of a SaaS share)
        $backup = static::backupFile();
        if (is_dir(dirname($backup)) || @mkdir(dirname($backup), 0755, true)) {
            @file_put_contents($backup, $text);
        }
        $tmp = $path . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $new) === false || !@rename($tmp, $path)) {
            @unlink($tmp);
            return static::keep(['ok' => false, 'lines' => 0, 'message' => 'not_writable']);
        }
        if ($check && isset($section) && !static::answers()) {
            // the server does not take it: put back
            @file_put_contents($path, $text);
            return static::keep(['ok' => false, 'lines' => 0, 'message' => 'not_taken']);
        }
        return static::keep(['ok' => true, 'lines' => $lines, 'message' => isset($section) ? 'written' : 'removed']);
    }

    /** @var bool the removal when off is looked at once a process */
    protected static $removalChecked = false;

    /** Look at the removal again (tests, and after a change of the settings in the same process). */
    public static function forgetRemovalCheck(): void
    {
        static::$removalChecked = false;
    }

    /** Off on the server, or the feature not used (an error reading it: not taken as off). */
    public static function filterTurnedOff(): bool
    {
        if (boolval(config('exment.country_filter.disabled', false))) {
            return true;
        }
        try {
            return !\Exceedone\Exment\Services\Features::enabled(CountryFilter::FEATURE);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The file of .htaccess as it was before the last change. */
    public static function backupFile(): string
    {
        return storage_path('app/exment/country_filter/htaccess.backup');
    }

    /**
     * Take the section away when the filter is off: turned off on the server
     * (EXMENT_COUNTRY_FILTER_DISABLED), or the feature not used any more (feature management).
     * Looked at once a process, on the requests PHP gets.
     */
    public static function removeWhenDisabled(): void
    {
        if (static::$removalChecked || !static::filterTurnedOff()) {
            return;
        }
        static::$removalChecked = true;
        if (!is_null(static::current())) {
            static::write(CountryFilter::settings(), false);
        }
    }

    /** The address of the login page from APP_URL (not the Host of the request, which anyone writes). */
    public static function checkUrl(): string
    {
        $path = strval(parse_url(admin_url('auth/login'), PHP_URL_PATH));
        $base = rtrim(strval(config('app.url')), '/');
        $basePath = strval(parse_url($base, PHP_URL_PATH));
        if ($basePath !== '' && str_starts_with($path, $basePath)) {
            $path = substr($path, strlen($basePath));
        }
        return $base . '/' . ltrim($path, '/');
    }

    /** Whether the site still answers (anything but an error of the server). */
    protected static function answers(): bool
    {
        try {
            $response = Http::timeout(10)->withoutRedirecting()->withOptions(['verify' => false])->get(static::checkUrl());
            return $response->status() < 500;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $result
     * @return array{ok: bool, lines: int, message: string}
     */
    protected static function keep(array $result): array
    {
        System::country_filter_htaccess($result + ['at' => Carbon::now()->format('Y-m-d H:i:s')]);
        return ['ok' => boolval($result['ok'] ?? false), 'lines' => intval($result['lines'] ?? 0), 'message' => strval($result['message'] ?? '')];
    }

    /**
     * The last writing (for the page).
     *
     * @return array<string, mixed>
     */
    public static function last(): array
    {
        $value = System::country_filter_htaccess();
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        return is_null($value) ? [] : (array)json_decode(strval(json_encode($value)), true);
    }

    /** Whether the server of a request is Apache. */
    public static function isApache(?string $software): bool
    {
        return is_string($software) && stripos($software, 'apache') !== false;
    }
}
