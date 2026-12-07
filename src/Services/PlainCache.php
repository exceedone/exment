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
            Cache::put($key, $value, $ttl);
        }
        return $value;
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
