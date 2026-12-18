<?php

namespace Exceedone\Exment\Services\Login;

use Exceedone\Exment\Model\System;

/**
 * The limit of the failed sign-ins (ISS00441): how many failures in a row before a user name and
 * an address are stopped, and for how many minutes. The page of the login settings may set them,
 * within bounds (not so few that one mistake locks a person out for long, not so many that the
 * passwords can be guessed); empty, .env decides as before (EXMENT_MAX_ATTEMPTS,
 * EXMENT_DECAY_MINUTES). A SaaS that keeps them on the server sets
 * config exment.login_throttle_setting to false: then only .env counts, and the page hides them.
 * Used by the login page, SSO, 2-step verification and the password grant of the API.
 */
class LoginThrottle
{
    public const MIN_ATTEMPTS = 3;
    public const MAX_ATTEMPTS = 20;
    public const MIN_MINUTES = 5;
    public const MAX_MINUTES = 1440;

    /** Whether the page of the login settings may change them. */
    public static function settingEnabled(): bool
    {
        return boolval(config('exment.login_throttle_setting', true));
    }

    /**
     * The failures in a row before the stop.
     *
     * @phpstan-impure
     */
    public static function maxAttempts(): int
    {
        $value = static::setting('login_max_attempts', static::MIN_ATTEMPTS, static::MAX_ATTEMPTS);
        return $value ?? intval(config('exment.max_attempts', 5));
    }

    /**
     * The minutes of the stop.
     *
     * @phpstan-impure
     */
    public static function decayMinutes(): int
    {
        $value = static::setting('login_decay_minutes', static::MIN_MINUTES, static::MAX_MINUTES);
        return $value ?? intval(config('exment.decay_minutes', 60));
    }

    /**
     * Count a failure. The stop lasts the minutes of the setting from the failure that reaches the
     * limit, as the message then tells ("try again after N minutes"): the counts start again at
     * that failure. Without this, the minutes were counted from the first failure of the series.
     *
     * @return int the failures counted
     */
    public static function hit(\Illuminate\Cache\RateLimiter $limiter, string $key, int $maxAttempts, int $decaySeconds): int
    {
        $hits = intval($limiter->hit($key, $decaySeconds));
        if ($hits === $maxAttempts) {
            $limiter->clear($key);
            $hits = intval($limiter->increment($key, $decaySeconds, $hits));
        }
        return $hits;
    }

    /** A value of the page within its bounds; null when it is not set (or may not be). */
    protected static function setting(string $key, int $min, int $max): ?int
    {
        if (!static::settingEnabled()) {
            return null;
        }
        // no database yet (the installer): as not set
        $value = rescue(fn () => System::{$key}(), null, false);
        if (is_null($value) || $value === '' || intval($value) <= 0) {
            return null;
        }
        return max($min, min($max, intval($value)));
    }
}
