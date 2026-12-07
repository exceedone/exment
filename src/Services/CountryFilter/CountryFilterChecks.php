<?php

namespace Exceedone\Exment\Services\CountryFilter;

use Carbon\Carbon;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\IpAddress;
use Illuminate\Support\Facades\Cache;

/**
 * The daily checks of the access by country (ISS00103, stage 3):
 *
 * - each daily run is kept (when, the data taken again or not, the section of .htaccess put back
 *   or not), the last ones shown on the page;
 * - the addresses that always pass (written by the administrators: the networks of an office,
 *   a branch) are seen or not: when one has not been used for UNSEEN_DAYS days, the system
 *   administrators are asked once whether it is still theirs (an address given back to the
 *   provider would let its next owner through). The networks of the inside, there at first, are
 *   not asked about.
 */
class CountryFilterChecks
{
    /** The daily runs kept. */
    public const KEPT = 30;

    /** The days without a request from an address that always passes before it is asked about. */
    public const UNSEEN_DAYS = 60;

    /**
     * The daily runs, the last first.
     *
     * @return array<int, array{at: string, data: string, htaccess: ?string}>
     */
    public static function history(): array
    {
        $history = [];
        foreach (static::json(System::country_filter_checks()) as $row) {
            if (is_array($row) && isset($row['at'], $row['data'])) {
                $history[] = ['at' => strval($row['at']), 'data' => strval($row['data']), 'htaccess' => isset($row['htaccess']) ? strval($row['htaccess']) : null];
            }
        }
        return $history;
    }

    /**
     * A daily run kept.
     *
     * @param string $data "updated" (the data changed), "same", "failed", "skipped" (not taken here)
     * @param string|null $htaccess the message of the writing of .htaccess (null: not used)
     */
    public static function record(string $data, ?string $htaccess, ?Carbon $now = null): void
    {
        $now = $now ?? Carbon::now();
        $history = static::history();
        array_unshift($history, ['at' => $now->format('Y-m-d H:i'), 'data' => $data, 'htaccess' => $htaccess]);
        System::country_filter_checks(array_slice($history, 0, static::KEPT));
        System::clearCache();
    }

    /**
     * The addresses that always pass, written by the administrators (not the networks of the
     * inside that are there at first).
     *
     * @param array{ips: string} $settings
     * @return array<int, string>
     */
    public static function ownRules(array $settings): array
    {
        $inside = IpAddress::splitRules(CountryFilter::DEFAULT_IPS);
        return array_values(array_diff(IpAddress::splitRules($settings['ips']), $inside));
    }

    /**
     * When each address that always passes was first written and last used.
     *
     * @return array<string, array{first: string, last: ?string, told: ?string}>
     */
    public static function seenMap(): array
    {
        $map = [];
        foreach (static::json(System::country_filter_seen()) as $rule => $row) {
            if (is_array($row) && isset($row['first'])) {
                $map[strval($rule)] = ['first' => strval($row['first']), 'last' => isset($row['last']) ? strval($row['last']) : null, 'told' => isset($row['told']) ? strval($row['told']) : null];
            }
        }
        return $map;
    }

    /**
     * A request let through by the addresses that always pass: the rules it matched are used
     * today. Written once a day for each rule (not on every request).
     *
     * @param array<int, string> $rules
     */
    public static function seen(string $ip, array $rules, ?Carbon $now = null): void
    {
        $now = $now ?? Carbon::now();
        $today = $now->toDateString();
        // the networks of the inside, there at first, are not followed
        $rules = array_values(array_diff($rules, IpAddress::splitRules(CountryFilter::DEFAULT_IPS)));
        foreach ($rules as $rule) {
            if (!IpAddress::matches($ip, [$rule])) {
                continue;
            }
            if (!Cache::add('exment_country_filter_seen_' . md5($rule) . '_' . $today, 1, 2 * 86400)) {
                continue;
            }
            $map = static::seenMap();
            $map[$rule] = ['first' => $map[$rule]['first'] ?? $today, 'last' => $today, 'told' => $map[$rule]['told'] ?? null];
            System::country_filter_seen($map);
            System::clearCache();
        }
    }

    /**
     * The daily part: the rules written now get a first day, the rules taken away are forgotten,
     * and the system administrators are asked about the rules not used for UNSEEN_DAYS days
     * (once, then again after as many days).
     *
     * @param array{on: bool, ips: string} $settings
     * @return array<int, string> the rules asked about
     */
    public static function checkSeen(array $settings, ?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now();
        $today = $now->toDateString();
        $limit = $now->copy()->subDays(static::UNSEEN_DAYS)->toDateString();
        $old = static::seenMap();
        $map = [];
        $unseen = [];
        foreach (static::ownRules($settings) as $rule) {
            $row = $old[$rule] ?? ['first' => $today, 'last' => null, 'told' => null];
            $since = $row['last'] ?? $row['first'];
            if ($settings['on'] && $since <= $limit && (is_null($row['told']) || $row['told'] <= $limit)) {
                $unseen[] = $rule;
                $row['told'] = $today;
            }
            $map[$rule] = $row;
        }
        if ($map !== $old) {
            System::country_filter_seen($map);
            System::clearCache();
        }
        if (count($unseen) > 0) {
            static::tellUnseen($unseen);
        }
        return $unseen;
    }

    /**
     * @param array<int, string> $rules
     */
    protected static function tellUnseen(array $rules): void
    {
        foreach (array_map('intval', (array)(System::system_admin_users() ?? [])) as $adminId) {
            $navbar = new NotifyNavbar();
            $navbar->fill([
                'notify_id' => 0,
                'target_user_id' => $adminId,
                'notify_subject' => mb_substr(strval(exmtrans('country_filter.unseen_subject')), 0, 200),
                'notify_body' => strval(exmtrans('country_filter.unseen_body', ['days' => static::UNSEEN_DAYS, 'ips' => implode(', ', $rules)])),
                'trigger_user_id' => null,
            ]);
            $navbar->save();
        }
    }

    /**
     * @param mixed $value
     * @return array<int|string, mixed>
     */
    protected static function json($value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        return is_null($value) ? [] : (array)json_decode(strval(json_encode($value)), true);
    }
}
