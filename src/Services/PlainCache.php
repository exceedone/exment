<?php

namespace Exceedone\Exment\Services;

use Illuminate\Support\Facades\Cache;

/**
 * A write to the cache that never fails the request: a cache is only a copy.
 *
 * With the file store a write can meet a cache folder that another process emptied just then
 * (cache:clear, or the cache of Exment cleared) between the check of the folder and the write:
 * "file_put_contents(...): Failed to open stream: No such file or directory". The write is
 * tried once more (the store makes the folder again); when that fails too, it is left out and
 * the value is worked out again by the next request.
 *
 * Not for a write whose answer decides something (a lock, add() as a mutex, a rate limiter,
 * a token, a signal to another process).
 */
class PlainCache
{
    /**
     * As Cache::remember(), with the write of put() below.
     *
     * @param string $key
     * @param \DateTimeInterface|\DateInterval|int|null $ttl
     * @param \Closure $read
     * @return mixed
     */
    public static function remember(string $key, $ttl, \Closure $read)
    {
        $kept = Cache::get($key);
        if (!is_null($kept)) {
            return $kept;
        }

        $value = $read();
        static::put($key, $value, $ttl);
        return $value;
    }

    /**
     * Write a value to the cache, without ever failing the request.
     *
     * @param string $key
     * @param mixed $value
     * @param \DateTimeInterface|\DateInterval|int|null $ttl null: kept forever
     * @param \Illuminate\Contracts\Cache\Repository|null $store default: the cache store of the site
     * @return bool whether the value was written
     */
    public static function put(string $key, $value, $ttl = null, $store = null): bool
    {
        $write = function () use ($key, $value, $ttl, $store): bool {
            if (is_null($store)) {
                return boolval(is_null($ttl) ? Cache::forever($key, $value) : Cache::put($key, $value, $ttl));
            }
            return boolval(is_null($ttl) ? $store->forever($key, $value) : $store->put($key, $value, $ttl));
        };

        try {
            return $write();
        } catch (\Throwable $e) {
            // once more, below
        }
        try {
            return $write();
        } catch (\Throwable $e) {
            try {
                \Log::debug('[Exment] the cache was not written: ' . $e->getMessage());
            } catch (\Throwable $ignored) {
            }
            return false;
        }
    }
}
