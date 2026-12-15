<?php

namespace Exceedone\Exment\Services;

use Illuminate\Support\Facades\Cache;

/**
 * The cache of a value of arrays and scalars only (ISS00349).
 *
 * Laravel 13's config/cache.php does not let the cache make objects again
 * (serializable_classes => false): an object kept comes back as __PHP_Incomplete_Class. A value
 * with an object is therefore not kept (it is read each time), and one read back with an object
 * (kept before, or by another version) is read again.
 */
class PlainCache
{
    /**
     * As Cache::remember(), keeping only a value without an object.
     *
     * @param string $key
     * @param \DateTimeInterface|\DateInterval|int|null $ttl
     * @param \Closure $read
     * @return mixed
     */
    public static function remember(string $key, $ttl, \Closure $read)
    {
        try {
            $kept = Cache::get($key);
        } catch (\Throwable $e) {
            $kept = null;
        }
        if (!is_null($kept) && !static::hasObject($kept)) {
            return $kept;
        }

        $value = $read();
        if (!is_null($value) && !static::hasObject($value)) {
            static::put($key, $value, $ttl);
        }
        return $value;
    }

    /**
     * Write a value to the cache, without ever failing the request: a cache is only a copy.
     *
     * With the file store a write can meet a cache folder that another process emptied just then
     * (cache:clear, or the cache of Exment cleared) between the check of the folder and the write:
     * "file_put_contents(...): Failed to open stream: No such file or directory". The write is
     * tried once more (the store makes the folder again); when that fails too, it is left out and
     * the value is worked out again by the next request.
     *
     * Not for a write whose answer decides something (a lock, add() as a mutex, a rate limiter).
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

    /**
     * Whether a value has an object in it.
     *
     * @param mixed $value
     */
    public static function hasObject($value): bool
    {
        if (is_object($value)) {
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (static::hasObject($item)) {
                    return true;
                }
            }
        }
        return false;
    }
}
