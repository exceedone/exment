<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\System;

/**
 * The limit of the wrong logins (ISS00441): after max attempts, no login for some minutes. Set
 * on the login settings page; .env decides instead when it sets one of them (EXMENT_THROTTLE,
 * EXMENT_MAX_ATTEMPTS, EXMENT_DECAY_MINUTES), as before (sites set up before keep theirs).
 */
class LoginThrottle
{
    public const DEFAULT_MAX_ATTEMPTS = 5;
    public const DEFAULT_DECAY_MINUTES = 60;

    /** The values the page accepts. */
    public const MAX_ATTEMPTS_RANGE = [1, 100];
    public const DECAY_MINUTES_RANGE = [1, 1440];

    public const ENV_KEYS = ['EXMENT_THROTTLE', 'EXMENT_MAX_ATTEMPTS', 'EXMENT_DECAY_MINUTES'];

    /**
     * Whether .env decides: one of its keys is set, or (the config being cached, .env is not
     * read) the config is not the default.
     */
    public static function envDecides(): bool
    {
        foreach (static::ENV_KEYS as $key) {
            $value = env($key); // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
            if (!is_null($value) && $value !== '') {
                return true;
            }
        }
        return !boolval(config('exment.throttle', true))
            || intval(config('exment.max_attempts', static::DEFAULT_MAX_ATTEMPTS)) !== static::DEFAULT_MAX_ATTEMPTS
            || intval(config('exment.decay_minutes', static::DEFAULT_DECAY_MINUTES)) !== static::DEFAULT_DECAY_MINUTES;
    }

    public static function enabled(): bool
    {
        if (static::envDecides()) {
            return boolval(config('exment.throttle', true));
        }
        return boolval(System::login_throttle());
    }

    /**
     * @phpstan-impure (the settings now: read again at each call)
     */
    public static function maxAttempts(): int
    {
        if (static::envDecides()) {
            return max(1, intval(config('exment.max_attempts', static::DEFAULT_MAX_ATTEMPTS)));
        }
        return static::inRange(System::login_max_attempts(), static::MAX_ATTEMPTS_RANGE, static::DEFAULT_MAX_ATTEMPTS);
    }

    public static function decayMinutes(): int
    {
        if (static::envDecides()) {
            return max(1, intval(config('exment.decay_minutes', static::DEFAULT_DECAY_MINUTES)));
        }
        return static::inRange(System::login_decay_minutes(), static::DECAY_MINUTES_RANGE, static::DEFAULT_DECAY_MINUTES);
    }

    /**
     * A value of the page: a whole number in the range, else null.
     *
     * @param mixed $value
     * @param array{0: int, 1: int} $range
     */
    public static function check($value, array $range): ?int
    {
        $text = trim(strval($value));
        if (!ctype_digit($text) || intval($text) < $range[0] || intval($text) > $range[1]) {
            return null;
        }
        return intval($text);
    }

    /**
     * @param mixed $value
     * @param array{0: int, 1: int} $range
     */
    protected static function inRange($value, array $range, int $default): int
    {
        return static::check($value, $range) ?? $default;
    }
}
