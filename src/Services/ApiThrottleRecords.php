<?php

namespace Exceedone\Exment\Services;

use Illuminate\Support\Facades\Cache;

/**
 * The requests of the API refused with 429 (too many), counted by whom and by hour for a day
 * (ISS00441): shown on the page of the raises, so that a system administrator sees who reaches
 * the limit before raising it. Kept in the cache only (not in the database): a count, no request,
 * no IP address. A restart of the cache empties it.
 */
class ApiThrottleRecords
{
    /** Who reached a limit: a user (also through a user API key), nobody signed in, the whole site. */
    public const USER = 'user';
    public const ANONYMOUS = 'anonymous';
    public const SITE = 'site';

    /** The hours shown and kept. */
    public const HOURS = 24;

    /** The most "who" kept in an hour (more are counted under nobody in particular). */
    public const MAX_KEYS = 200;

    /**
     * Count one request refused: by a user, nobody signed in, or the limit of the whole site.
     * Never fails the answer (a cache that cannot be written is left as it is).
     */
    public static function record(string $type, ?int $userId = null, ?int $time = null): void
    {
        try {
            $key = static::cacheKey(static::hour($time ?? time()));
            $who = $type === static::USER && isset($userId) ? static::USER . ':' . $userId : $type;
            $counts = Cache::get($key);
            $counts = is_array($counts) ? $counts : [];
            if (!array_key_exists($who, $counts) && count($counts) >= static::MAX_KEYS) {
                $who = static::ANONYMOUS;
            }
            $counts[$who] = intval($counts[$who] ?? 0) + 1;
            Cache::put($key, $counts, (static::HOURS + 1) * 3600);
        } catch (\Throwable $e) {
            // the answer 429 matters more than its count
        }
    }

    /**
     * The counts of the last 24 hours, the most first: [type, user id or null, count, last hour].
     *
     * @return array<int, array{type: string, user_id: int|null, count: int, last: int}>
     */
    public static function summary(?int $time = null): array
    {
        $now = static::hour($time ?? time());
        $totals = [];
        for ($i = 0; $i < static::HOURS; $i++) {
            $hour = $now - $i * 3600;
            $counts = Cache::get(static::cacheKey($hour));
            if (!is_array($counts)) {
                continue;
            }
            foreach ($counts as $who => $count) {
                if (!isset($totals[$who])) {
                    $totals[$who] = ['count' => 0, 'last' => $hour];
                }
                $totals[$who]['count'] += intval($count);
                $totals[$who]['last'] = max($totals[$who]['last'], $hour);
            }
        }
        $rows = [];
        foreach ($totals as $who => $total) {
            $parts = explode(':', strval($who), 2);
            $rows[] = [
                'type' => $parts[0],
                'user_id' => $parts[0] === static::USER && isset($parts[1]) ? intval($parts[1]) : null,
                'count' => $total['count'],
                'last' => $total['last'],
            ];
        }
        usort($rows, function ($a, $b) {
            return [$b['count'], $b['last']] <=> [$a['count'], $a['last']];
        });
        return $rows;
    }

    /** Empty the counts (the tests). */
    public static function forget(?int $time = null): void
    {
        $now = static::hour($time ?? time());
        for ($i = 0; $i < static::HOURS + 1; $i++) {
            Cache::forget(static::cacheKey($now - $i * 3600));
        }
    }

    protected static function hour(int $time): int
    {
        return $time - ($time % 3600);
    }

    protected static function cacheKey(int $hour): string
    {
        return 'exment_api_429:' . UserApiKeys::siteHash() . ':' . $hour;
    }
}
