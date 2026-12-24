<?php

namespace Exceedone\Exment\Services;

use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Tells in the log that something keeps an object in the cache. Laravel 13's config/cache.php does not let the cache make
 * objects again (serializable_classes => false): a plugin that keeps a model or a collection works at the first read, which
 * makes the value, and gets a __PHP_Incomplete_Class from the second on. Exment itself keeps arrays and scalars (PlainCache).
 *
 * Laravel calls the handler for a value that is such an object itself, not for an array with one in it.
 *
 * One line a day for a class and a key (kept in the cache: where that fails, nothing is told), and MAX in a process. A key often
 * has an id, or something secret (a token), in it, so only its fixed words are written and compared.
 */
final class CachedObjectWarning
{
    /** The most lines of one process. */
    private const MAX = 20;

    /** @var array<string, bool> what this process told */
    private static $told = [];

    /** @var bool the question whether it was told reads the cache too */
    private static $asking = false;

    /** Before the providers of the application, which may set a handler of their own: Laravel keeps the last one. */
    public static function register(): void
    {
        try {
            if (method_exists(Repository::class, 'handleUnserializableClassUsing')
                && (new \ReflectionProperty(Repository::class, 'unserializableClassHandler'))->getValue() === null) {
                Repository::handleUnserializableClassUsing([static::class, 'tell']);
            }
        } catch (\ReflectionException $ex) {
            // another Laravel: nothing is told
        }
    }

    /**
     * @param mixed $key
     * @param mixed $class
     */
    public static function tell($key, $class): void
    {
        if (self::$asking || count(self::$told) >= self::MAX) {
            return;
        }
        self::$asking = true;
        try {
            $place = static::place();
            // these two do not use such a value and read it again (kept by an older version)
            if (preg_match('#/src/(?:Services/PlainCache|Model/System)\.php:#', $place) === 1) {
                return;
            }
            $class = preg_replace('/[^A-Za-z0-9_\\\\]/', '', is_string($class) ? $class : '') ?: 'unknown';
            $words = static::wordsOf(is_string($key) ? $key : '');
            $id = md5($class . ' ' . $words);
            if (isset(self::$told[$id])) {
                return;
            }
            self::$told[$id] = true;
            if (!Cache::add('exment_cached_object_' . $id, 1, 86400)) {
                return;
            }
            \Log::warning("[Exment] an object ($class) is kept in the cache under the key \"$words\"" . $place
                . '. The cache gives back only arrays, numbers and text (serializable_classes in config/cache.php): what reads it gets an unusable object. Keep an array instead, for example with toArray().');
        } catch (\Throwable $ex) {
            // reading the cache never fails because of the warning
        } finally {
            self::$asking = false;
        }
    }

    /** A key without what may be an id, a person or a secret: "list_42_ab12cd34" is "list_*_*". */
    public static function wordsOf(string $key): string
    {
        $words = strval(preg_replace(['/[^ :|\/]+@[^ :|\/]+/', '/[A-Za-z0-9]*[0-9][A-Za-z0-9]*/', '/[A-Za-z0-9]{25,}/', '/[^\x20-\x7e]+/'], '*', $key));
        return strlen($words) > 80 ? substr($words, 0, 80) . '...' : $words;
    }

    /** Where it is read: the nearest file that is neither Laravel's nor this one. */
    private static function place(): string
    {
        $base = str_replace('\\', '/', base_path()) . '/';
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $frame) {
            $file = str_replace('\\', '/', strval($frame['file'] ?? ''));
            if ($file === '' || $file === str_replace('\\', '/', __FILE__) || str_contains($file, '/vendor/laravel/')) {
                continue;
            }
            return ' (read at ' . (str_starts_with($file, $base) ? substr($file, strlen($base)) : basename($file)) . ':' . intval($frame['line'] ?? 0) . ')';
        }
        return '';
    }

    /** For the tests. */
    public static function forget(): void
    {
        self::$told = [];
    }
}
