<?php

namespace Exceedone\Exment\Services\Tuning;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * How the pages are used, for the performance advice (ISS03041): for each route, table and view,
 * how many times it was opened, its time and its queries, counted by day in the cache for
 * KEEP_DAYS. Only the pattern of the route ("data/{tableKey}"), the name of the table and the id
 * (suuid) of the view are kept, with the numbers: no URL, no query string, no content. The key of
 * the cache has the site in it (a cache shared by the sites of a SaaS).
 */
class UsageMeter
{
    /** the feature of the advice and of this meter (Features, off at first) */
    public const FEATURE = 'tuning_advice';

    /** how many days are kept */
    public const KEEP_DAYS = 14;

    /** at most so many routes, tables and views a day: the others are counted together */
    public const MAX_KEYS = 300;

    /** the key of the others, past MAX_KEYS */
    public const OTHERS = "*\t\t";

    /** the times counted (ms): under each of them, and over the last */
    public const BUCKETS = [100, 250, 500, 1000, 2000, 5000];

    /** @var Carbon|null now, for the tests */
    public static $now = null;

    protected static function now(): Carbon
    {
        return isset(static::$now) ? static::$now->copy() : Carbon::now();
    }

    /** The site in the keys: a hash of its APP_KEY. */
    public static function site(): string
    {
        return substr(hash('sha256', strval(config('app.key'))), 0, 16);
    }

    public static function dayKey(Carbon $day): string
    {
        return 'exment_tuning_usage:' . static::site() . ':' . $day->format('Ymd');
    }

    /**
     * What is kept of a request: the pattern of its route, the table and the view. Null for a
     * request without a route.
     */
    public static function keyOf(Request $request): ?string
    {
        $route = $request->route();
        if (!$route instanceof Route) {
            return null;
        }
        $uri = strval($route->uri());
        $table = $route->parameter('tableKey');
        $table = is_string($table) && preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $table) ? $table : '';
        $view = $request->query('view');
        $view = is_string($view) && preg_match('/^[0-9a-f]{20}$/', $view) ? $view : '';
        return $uri . "\t" . $table . "\t" . $view;
    }

    /**
     * Count one request.
     */
    public static function record(string $key, float $ms, int $queries): void
    {
        $cacheKey = static::dayKey(static::now());
        $data = \Cache::get($cacheKey);
        if (!is_array($data)) {
            $data = [];
        }
        if (!isset($data[$key]) && count($data) >= static::MAX_KEYS) {
            $key = static::OTHERS;
        }
        $row = $data[$key] ?? ['n' => 0, 'ms' => 0.0, 'q' => 0, 'b' => array_fill(0, count(static::BUCKETS) + 1, 0)];
        $row['n']++;
        $row['ms'] += $ms;
        $row['q'] += $queries;
        $row['b'][static::bucketOf($ms)]++;
        $data[$key] = $row;
        \Cache::put($cacheKey, $data, static::now()->addDays(static::KEEP_DAYS + 1));
    }

    protected static function bucketOf(float $ms): int
    {
        foreach (static::BUCKETS as $i => $limit) {
            if ($ms < $limit) {
                return $i;
            }
        }
        return count(static::BUCKETS);
    }

    /**
     * The last KEEP_DAYS days, summed, the most time in all first.
     *
     * @return array<int, array{route: string, table: string, view: string, count: int, avg_ms: int, avg_queries: float, p95_ms: int|null, total_ms: int}>
     *   p95_ms: the limit of the bucket of the 95th percent, null over the last bucket
     */
    public static function summary(): array
    {
        $sum = [];
        $day = static::now()->startOfDay();
        for ($i = 0; $i < static::KEEP_DAYS; $i++) {
            $data = \Cache::get(static::dayKey($day->copy()->subDays($i)));
            if (!is_array($data)) {
                continue;
            }
            foreach ($data as $key => $row) {
                if (!is_array($row) || !isset($row['n'], $row['ms'], $row['q'], $row['b'])) {
                    continue;
                }
                if (!isset($sum[$key])) {
                    $sum[$key] = ['n' => 0, 'ms' => 0.0, 'q' => 0, 'b' => array_fill(0, count(static::BUCKETS) + 1, 0)];
                }
                $sum[$key]['n'] += intval($row['n']);
                $sum[$key]['ms'] += floatval($row['ms']);
                $sum[$key]['q'] += intval($row['q']);
                foreach ((array) $row['b'] as $b => $n) {
                    if (isset($sum[$key]['b'][$b])) {
                        $sum[$key]['b'][$b] += intval($n);
                    }
                }
            }
        }
        $result = [];
        foreach ($sum as $key => $row) {
            if ($row['n'] <= 0) {
                continue;
            }
            [$route, $table, $view] = array_pad(explode("\t", strval($key)), 3, '');
            $result[] = [
                'route' => $route,
                'table' => $table,
                'view' => $view,
                'count' => $row['n'],
                'avg_ms' => intval(round($row['ms'] / $row['n'])),
                'avg_queries' => round($row['q'] / $row['n'], 1),
                'p95_ms' => static::p95($row['b'], $row['n']),
                'total_ms' => intval(round($row['ms'])),
            ];
        }
        usort($result, function ($a, $b) {
            return $b['total_ms'] <=> $a['total_ms'];
        });
        return $result;
    }

    /**
     * @param array<int, int> $buckets
     */
    protected static function p95(array $buckets, int $count): ?int
    {
        $seen = 0;
        foreach ($buckets as $i => $n) {
            $seen += $n;
            if ($seen >= $count * 0.95) {
                return static::BUCKETS[$i] ?? null;
            }
        }
        return null;
    }

    /** Forget what was counted (the days kept). */
    public static function clear(): void
    {
        $day = static::now()->startOfDay();
        for ($i = 0; $i <= static::KEEP_DAYS; $i++) {
            \Cache::forget(static::dayKey($day->copy()->subDays($i)));
        }
    }
}
