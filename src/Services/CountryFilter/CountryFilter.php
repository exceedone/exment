<?php

namespace Exceedone\Exment\Services\CountryFilter;

use Carbon\Carbon;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\IpAddress;
use Illuminate\Support\Facades\Cache;

/**
 * The access by country (ISS00103, stage 1: in Laravel, wherever Exment runs). Off until it is
 * turned on in Feature management, and then until the system administrators turn it on and choose
 * the countries (System "country_filter").
 *
 * An address passes when: the filter is off, or EXMENT_COUNTRY_FILTER_DISABLED, or there is no
 * data of the countries (nobody is shut out by a missing file); it is in the addresses that always
 * pass (at first the networks of the inside, which the administrators may take away: they are not
 * let through on their own, since where every proxy is trusted anyone can write them in
 * X-Forwarded-For); its country is chosen; its country is not known and the unknown ones pass (the
 * default). The address is the request's (Laravel's TrustProxies: X-Forwarded-For only through the
 * proxies trusted, the ALB of the SaaS).
 *
 * Where: "all" (the pages, the login and the API), "web" (the pages and the login), "login" (the
 * login only), "api" (the API only).
 */
class CountryFilter
{
    public const FEATURE = 'country_filter';

    public const SCOPES = ['all', 'web', 'login', 'api'];

    /** Where it is applied: Laravel always; Apache's .htaccess too (stage 2, Htaccess). */
    public const TARGETS = ['laravel', 'htaccess'];

    /** The addresses that always pass at first: the networks of the inside (they may be taken away). */
    public const DEFAULT_IPS = "10.0.0.0/8\n172.16.0.0/12\n192.168.0.0/16\n127.0.0.0/8\n::1\nfc00::/7";

    /** The days of failing to take the data before the administrators are told. */
    public const FAILURES_TOLD = 3;

    /**
     * @return array{on: bool, countries: array<int, string>, unknown: bool, ips: string, scope: string, target: string}
     */
    public static function settings(): array
    {
        $value = System::country_filter();
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        $value = is_null($value) ? [] : (array)json_decode(strval(json_encode($value)), true);
        $countries = array_values(array_filter(array_map(fn ($c) => strtoupper(trim(strval($c))), (array)($value['countries'] ?? [])), fn ($c) => preg_match('/^[A-Z]{2}$/', $c) === 1));
        return [
            'on' => boolval($value['on'] ?? false),
            'countries' => array_values(array_unique($countries)),
            'unknown' => array_key_exists('unknown', $value) ? boolval($value['unknown']) : true,
            'ips' => array_key_exists('ips', $value) ? strval($value['ips']) : static::DEFAULT_IPS,
            'scope' => in_array($value['scope'] ?? null, static::SCOPES, true) ? strval($value['scope']) : 'all',
            'target' => in_array($value['target'] ?? null, static::TARGETS, true) ? strval($value['target']) : 'laravel',
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function save(array $values): void
    {
        System::country_filter(array_intersect_key($values + static::settings(), array_flip(['on', 'countries', 'unknown', 'ips', 'scope', 'target'])));
        System::clearCache();
    }

    /** Whether it stops anything now. */
    public static function active(): bool
    {
        if (boolval(config('exment.country_filter.disabled', false))) {
            return false;
        }
        try {
            if (!Features::enabled(static::FEATURE)) {
                return false;
            }
        } catch (\Throwable $e) {
            return false;
        }
        $settings = static::settings();
        return $settings['on'] && count($settings['countries']) > 0 && CountryData::exists();
    }

    /** Whether the filter is for this place ("web", "login", "api"). */
    public static function covers(string $where, ?string $scope = null): bool
    {
        $scope = $scope ?? static::settings()['scope'];
        switch ($scope) {
            case 'all':
                return true;
            case 'web':
                return in_array($where, ['web', 'login'], true);
            default:
                return $where === $scope;
        }
    }

    /**
     * Whether an address passes the settings given (the data is there).
     *
     * $remote is the address of the connection itself (REMOTE_ADDR). Where every proxy is trusted,
     * anyone can write any address in X-Forwarded-For: the addresses that always pass (the inside
     * networks at first) are then matched against the connection, not against what it says.
     *
     * @param array{on: bool, countries: array<int, string>, unknown: bool, ips: string, scope: string} $settings
     */
    public static function passes(?string $ip, array $settings, ?string $remote = null): bool
    {
        if (is_null($ip) || $ip === '') {
            return $settings['unknown'];
        }
        $rules = IpAddress::splitRules($settings['ips']);
        $listed = static::trustsEveryProxy() && !is_null($remote) ? $remote : $ip;
        if (count($rules) > 0 && IpAddress::matches($listed, $rules)) {
            try {
                CountryFilterChecks::seen(strval($listed), $rules);
            } catch (\Throwable $e) {
                // only a record: the request passes anyway
            }
            return true;
        }
        $country = static::country($ip);
        if (is_null($country)) {
            return $settings['unknown'];
        }
        return in_array($country, $settings['countries'], true);
    }

    /** The country of an address, kept a day for each address. */
    public static function country(?string $ip): ?string
    {
        if (is_null($ip) || $ip === '') {
            return null;
        }
        $made = strval(CountryData::meta()['made_at'] ?? '');
        $key = 'exment_country_' . md5($ip . '|' . $made);
        $value = Cache::remember($key, 86400, fn () => CountryData::country($ip) ?? '-');
        return $value === '-' ? null : strval($value);
    }

    /**
     * Whether every proxy is trusted (ADMIN_TRUST_PROXY_IPS=*): anyone can then write the address
     * in X-Forwarded-For, and the access by country cannot be relied on.
     */
    public static function trustsEveryProxy(): bool
    {
        $ips = config('exment.trust_proxy_ips');
        return is_string($ips) && in_array(trim($ips), ['*', '**'], true);
    }

    /**
     * Whether an address is of the inside (private, loopback): seen for everyone when the site is
     * behind a proxy it does not trust, and then nothing is stopped by country.
     */
    public static function isInside(?string $ip): bool
    {
        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** A request stopped: counted a day (the addresses are not kept). */
    public static function count(): void
    {
        $key = 'exment_country_filter_blocked_' . Carbon::now()->format('Ymd');
        Cache::add($key, 0, 2 * 86400);
        Cache::increment($key);
    }

    public static function countToday(): int
    {
        return intval(Cache::get('exment_country_filter_blocked_' . Carbon::now()->format('Ymd'), 0));
    }

    /**
     * The name of a country in the language of the page: from intl, else from the names kept in
     * resources/lang/{locale}/countries.php (when PHP has no intl), else its code.
     */
    public static function name(string $code, bool $intl = true): string
    {
        $code = strtoupper($code);
        if ($intl && class_exists(\Locale::class)) {
            $name = \Locale::getDisplayRegion('-' . $code, str_replace('_', '-', \App::getLocale()));
            if (is_string($name) && $name !== '' && $name !== $code) {
                return $name;
            }
        }
        $key = 'exment::countries.' . $code;
        $name = trans($key);
        if (is_string($name) && $name !== '' && $name !== $key) {
            return $name;
        }
        return $code;
    }

    /**
     * The codes of the countries whose names are kept (resources/lang/en/countries.php).
     *
     * @return array<int, string>
     */
    public static function knownCodes(): array
    {
        $names = trans('exment::countries', [], 'en');
        return is_array($names) ? array_map('strval', array_keys($names)) : [];
    }

    /**
     * The name of a country and its code, as "日本（JP）" ("Japan (JP)"); the code alone when it has
     * no name.
     */
    public static function label(string $code, bool $intl = true): string
    {
        $code = strtoupper($code);
        $name = static::name($code, $intl);
        if ($name === $code) {
            return $code;
        }
        return exmtrans('country_filter.country_label', ['name' => $name, 'code' => $code]);
    }

    /**
     * The countries to choose from: code => label, in the order of the names in the language of
     * the page.
     *
     * @param array<int, string> $codes
     * @return array<string, string>
     */
    public static function labels(array $codes, bool $intl = true): array
    {
        $names = [];
        foreach (array_unique(array_map('strtoupper', array_map('strval', $codes))) as $code) {
            $names[$code] = static::name($code, $intl);
        }
        if (class_exists(\Collator::class)) {
            $collator = new \Collator(str_replace('-', '_', \App::getLocale()));
            uasort($names, function ($a, $b) use ($collator) {
                return intval($collator->compare($a, $b));
            });
        } else {
            uasort($names, 'strnatcasecmp');
        }
        $labels = [];
        foreach ($names as $code => $name) {
            $labels[strval($code)] = $name === strval($code) ? strval($code) : exmtrans('country_filter.country_label', ['name' => $name, 'code' => $code]);
        }
        return $labels;
    }

    /**
     * The daily job: the data taken again, and the section of .htaccess written again when it is
     * used (also when the data did not change: a section changed by hand or lost is put back).
     */
    public static function daily(): bool
    {
        $madeAt = CountryData::meta()['made_at'];
        $ok = static::update();
        if (!static::takesData()) {
            $data = 'skipped';
        } elseif (CountryData::meta()['made_at'] !== $madeAt) {
            $data = 'updated';
        } elseif (intval(System::country_filter_failures()) > 0) {
            $data = 'failed';
        } else {
            $data = 'same';
        }
        // written again (or, turned off on the server or the feature not used, taken away; never written then)
        $htaccess = null;
        if (static::settings()['target'] === 'htaccess' || !is_null(Htaccess::current())) {
            $htaccess = strval(Htaccess::write(static::settings(), !Htaccess::filterTurnedOff())['message']);
        }
        // the run kept, and the addresses that always pass and are not used any more asked about
        CountryFilterChecks::record($data, $htaccess);
        CountryFilterChecks::checkSeen(static::settings());
        return $ok;
    }

    /**
     * Whether the data is taken here: not when a SaaS takes it on the host, or the server may not go out (System
     * "outside_api").
     */
    public static function takesData(): bool
    {
        return boolval(config('exment.country_filter.auto_update', true)) && boolval(System::outside_api());
    }

    /**
     * The data taken again when the server lets Exment go out; the system
     * administrators told after FAILURES_TOLD failures in a row.
     */
    public static function update(): bool
    {
        if (!static::takesData()) {
            return false;
        }
        // counted before it is tried: a run stopped by PHP itself (the memory, the time) is a failure too
        $before = intval(System::country_filter_failures());
        if ($before >= static::FAILURES_TOLD && !boolval(System::country_filter_told())) {
            // the failures of the runs that could not say it
            static::tell($before);
        }
        System::country_filter_failures($before + 1);
        $ok = CountryData::update();
        $failures = $ok ? 0 : $before + 1;
        System::country_filter_failures($failures);
        if ($ok) {
            System::country_filter_told(false);
        } elseif ($failures >= static::FAILURES_TOLD && !boolval(System::country_filter_told())) {
            static::tell($failures);
        }
        return $ok;
    }

    /** The system administrators told that the data could not be taken. */
    protected static function tell(int $failures): void
    {
        System::country_filter_told(true);
        foreach (array_map('intval', (array)(System::system_admin_users() ?? [])) as $adminId) {
            $navbar = new NotifyNavbar();
            $navbar->fill([
                'notify_id' => 0,
                'target_user_id' => $adminId,
                'notify_subject' => mb_substr(strval(exmtrans('country_filter.failed_subject')), 0, 200),
                'notify_body' => strval(exmtrans('country_filter.failed_body', ['days' => $failures])),
                'trigger_user_id' => null,
            ]);
            $navbar->save();
        }
    }
}
